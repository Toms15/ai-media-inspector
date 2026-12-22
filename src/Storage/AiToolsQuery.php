<?php
/**
 * Counts images by the AI tools their metadata names.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

use AiMediaInspector\Detection\AiTools;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;

defined( 'ABSPATH' ) || exit;

/**
 * The AI tools found in most images (ADR 0017). It starts from the rows that
 * name a tool, which only images that name one have, and lets the database
 * group equal values: PHP reads one row per distinct set of tools, not one
 * per image. An Earlier-rules analysis is not counted, as in ProvenanceQuery.
 */
final class AiToolsQuery {

	/**
	 * Builds the query.
	 *
	 * @param KnownGenerators $generators Names looked for in the Signals of a kept result without stored tools.
	 */
	public function __construct( private readonly KnownGenerators $generators ) {}

	/**
	 * Images per AI tool, the most frequent first, then by name.
	 *
	 * @param int $limit Most tools returned.
	 * @return array<array-key, int>
	 */
	public function top( int $limit ): array {
		$counts = array();
		foreach ( array( ...$this->stored(), ...$this->kept() ) as [ $tools, $images ] ) {
			foreach ( $tools as $tool ) {
				$counts[ $tool ] = ( $counts[ $tool ] ?? 0 ) + $images;
			}
		}

		ksort( $counts, SORT_NATURAL | SORT_FLAG_CASE );
		arsort( $counts ); // Stable: equal counts stay sorted by name.

		return array_slice( $counts, 0, $limit, true );
	}

	/**
	 * The AI tools one image counts for, unless its Analysis is an
	 * Earlier-rules one: those stored, or for a Rewritten file's kept result
	 * without any, those its Signals name.
	 *
	 * @param Analysis $analysis Stored Analysis.
	 * @return list<string>
	 */
	public function of( Analysis $analysis ): array {
		$stored = $analysis->result->ai_tools;

		return array() === $stored && $analysis->rewritten ? $this->from_signals( $analysis->result->signals ) : $stored;
	}

	/**
	 * The stored sets of tools with their images, without Earlier-rules
	 * analyses; a Rewritten file's kept result is not one (ADR 0011).
	 *
	 * @return list<array{list<string>, int}>
	 */
	private function stored(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No core query groups meta values; the counts must be the current ones.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT aimi_t.meta_value AS tools, aimi_v.meta_value AS rules, aimi_r.meta_value AS rewritten, COUNT(*) AS images
				FROM {$wpdb->postmeta} aimi_t
				INNER JOIN {$wpdb->posts} aimi_p ON aimi_p.ID = aimi_t.post_id AND aimi_p.post_type = 'attachment' AND aimi_p.post_mime_type LIKE %s AND aimi_p.post_status IN ('inherit', 'private')
				LEFT JOIN {$wpdb->postmeta} aimi_v ON aimi_v.post_id = aimi_t.post_id AND aimi_v.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} aimi_r ON aimi_r.post_id = aimi_t.post_id AND aimi_r.meta_key = %s
				WHERE aimi_t.meta_key = %s
				GROUP BY aimi_t.meta_value, aimi_v.meta_value, aimi_r.meta_value",
				'image/%',
				AnalysisCodec::RULES_VERSION,
				AnalysisCodec::REWRITTEN,
				AnalysisCodec::AI_TOOLS
			),
			ARRAY_A
		);
		// phpcs:enable

		$sets = array();
		foreach ( (array) $rows as $row ) {
			if ( '1' === $row['rewritten'] || AnalysisRepository::is_current_rules( (string) $row['rules'] ) ) {
				$sets[] = array( AnalysisCodec::ai_tools( (string) $row['tools'] ), (int) $row['images'] );
			}
		}

		return $sets;
	}

	/**
	 * The tools of Rewritten files whose kept result is from before the tools
	 * were stored: it cannot be redone, so its known generator Signals tell.
	 *
	 * @return list<array{list<string>, int}>
	 */
	private function kept(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No core query groups meta values; the counts must be the current ones.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT aimi_s.meta_value AS signals, COUNT(*) AS images
				FROM {$wpdb->postmeta} aimi_t
				INNER JOIN {$wpdb->posts} aimi_p ON aimi_p.ID = aimi_t.post_id AND aimi_p.post_type = 'attachment' AND aimi_p.post_mime_type LIKE %s AND aimi_p.post_status IN ('inherit', 'private')
				INNER JOIN {$wpdb->postmeta} aimi_s ON aimi_s.post_id = aimi_t.post_id AND aimi_s.meta_key = %s AND aimi_s.meta_value LIKE %s
				LEFT JOIN {$wpdb->postmeta} aimi_n ON aimi_n.post_id = aimi_t.post_id AND aimi_n.meta_key = %s
				WHERE aimi_t.meta_key = %s AND aimi_t.meta_value = '1' AND aimi_n.meta_id IS NULL
				GROUP BY aimi_s.meta_value",
				'image/%',
				AnalysisCodec::SIGNALS,
				'%' . $wpdb->esc_like( '"kind":"' . SignalKind::KnownGenerator->value . '"' ) . '%',
				AnalysisCodec::AI_TOOLS,
				AnalysisCodec::REWRITTEN
			),
			ARRAY_A
		);
		// phpcs:enable

		$sets = array();
		foreach ( (array) $rows as $row ) {
			$sets[] = array( $this->from_signals( AnalysisCodec::signals( (string) $row['signals'] ) ), (int) $row['images'] );
		}

		return $sets;
	}

	/**
	 * The tools the known generator Signals name, one per Signal (ADR 0016).
	 *
	 * @param Signal[] $signals Signals.
	 * @return list<string>
	 */
	private function from_signals( array $signals ): array {
		$names = array();
		foreach ( $signals as $signal ) {
			if ( SignalKind::KnownGenerator === $signal->kind ) {
				$name = $this->generators->most_specific( $signal->value );
				if ( null !== $name ) {
					$names[] = $name;
				}
			}
		}

		return AiTools::named( $names );
	}
}
