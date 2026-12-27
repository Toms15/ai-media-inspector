<?php
/**
 * Finds images by the provenance metadata their Analysis recorded.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Storage;

use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\Container;
use Imprinta\Domain\ProvenanceFilter;
use Imprinta\Domain\SignalKind;
use Imprinta\Domain\SkippedText;
use Imprinta\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * One rule per ProvenanceFilter over facts of the stored Analysis, shared by
 * the list filter and the counts (ADR 0017). The list looks each fact up by
 * post ID: as a meta query, its many alternatives would join every meta row
 * of an image with every other. The counts read all the facts in one pass.
 */
final class ProvenanceQuery {

	/**
	 * The meta keys the facts read.
	 */
	private const KEYS = array(
		AnalysisCodec::STATUS,
		AnalysisCodec::REWRITTEN,
		AnalysisCodec::RULES_VERSION,
		AnalysisCodec::IPTC_PRESENT,
		AnalysisCodec::SIGNALS,
		AnalysisCodec::SKIPPED_TEXT,
		AnalysisCodec::C2PA_PRESENCE,
		AnalysisCodec::ERROR,
		AnalysisCodec::PROCESSED_ONLY,
	);

	/**
	 * Builds the query.
	 *
	 * @param AnalysisRepository $repository Stored Analyses.
	 */
	public function __construct( private readonly AnalysisRepository $repository ) {}

	/**
	 * The SQL condition on the posts table that keeps the images of $filter,
	 * ready to be added to a WHERE clause.
	 *
	 * @param ProvenanceFilter $filter What to keep.
	 */
	public function condition( ProvenanceFilter $filter ): string {
		global $wpdb;

		$exists = array();
		foreach ( $this->facts() as $name => $test ) {
			$exists[ $name ] = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} imprinta_m WHERE imprinta_m.post_id = {$wpdb->posts}.ID AND {$test})";
		}

		return self::rule( $filter, $exists );
	}

	/**
	 * Images per ProvenanceFilter value, among those the Media Library list
	 * and the scan take, all from one pass over their meta rows.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;

		$facts   = array();
		$columns = array();
		foreach ( $this->facts() as $name => $test ) {
			$facts[]          = "MAX(CASE WHEN {$test} THEN 1 ELSE 0 END) AS {$name}";
			$columns[ $name ] = "imprinta_f.{$name}";
		}

		$sums = array();
		foreach ( ProvenanceFilter::cases() as $filter ) {
			$sums[] = 'SUM(' . self::rule( $filter, $columns ) . ") AS {$filter->value}";
		}

		$select = implode( ', ', $sums );
		$inner  = implode( ', ', $facts );
		$keys   = "'" . implode( "', '", self::KEYS ) . "'";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The values are prepared in fact(), the rest are literals and constants; the counts must be the current ones.
		$row = $wpdb->get_row( "SELECT {$select} FROM (SELECT {$inner} FROM {$wpdb->posts} imprinta_p INNER JOIN {$wpdb->postmeta} imprinta_m ON imprinta_m.post_id = imprinta_p.ID AND imprinta_m.meta_key IN ({$keys}) WHERE imprinta_p.post_type = 'attachment' AND imprinta_p.post_mime_type LIKE 'image/%' AND imprinta_p.post_status IN ('inherit', 'private') GROUP BY imprinta_p.ID) imprinta_f", ARRAY_A );

		$counts = array();
		foreach ( ProvenanceFilter::cases() as $filter ) {
			$counts[ $filter->value ] = (int) ( $row[ $filter->value ] ?? 0 );
		}

		return $counts;
	}

	/**
	 * The rule of $filter, as SQL over the facts.
	 *
	 * @param ProvenanceFilter      $filter What to keep.
	 * @param array<string, string> $facts  SQL that tells whether an image has each of facts().
	 */
	private static function rule( ProvenanceFilter $filter, array $facts ): string {
		// As the scan scope for Earlier-rules analyses: a Rewritten file's kept result is not one (ADR 0011).
		$current = "({$facts['rewritten']} OR {$facts['current_rules']})";
		if ( ProvenanceFilter::EarlierRules === $filter ) {
			return "({$facts['analysed']} AND NOT {$current})";
		}

		// A kept result may predate the stored presence: its Signals still tell.
		$iptc = "({$facts['iptc']} OR (NOT {$facts['iptc_stored']} AND {$facts['iptc_signal']}))";
		$c2pa = $facts['c2pa'];

		$test = match ( $filter ) {
			ProvenanceFilter::IptcAndC2pa => "{$iptc} AND {$c2pa}",
			ProvenanceFilter::IptcOnly    => "{$iptc} AND NOT {$c2pa}",
			ProvenanceFilter::C2paOnly    => "{$c2pa} AND NOT {$iptc}",
			ProvenanceFilter::C2paOnline  => $facts['c2pa_online'],
			// Only a file read in full can be said to carry neither: not an unsupported, damaged or partly read one, nor a processed version (Analysis::read_in_full()). Nor one whose Digital Source Type, or XMP packet, was skipped as unreadable (ProvenanceDeclaration::iptc()).
			ProvenanceFilter::Neither     => "NOT {$iptc} AND NOT {$c2pa} AND NOT {$facts['unread']} AND NOT {$facts['error']} AND NOT {$facts['processed_only']} AND NOT {$facts['iptc_skipped']}",
		};

		return "({$facts['analysed']} AND {$current} AND {$test})";
	}

	/**
	 * What the rules ask of an image: by name, the SQL test that one of its
	 * meta rows, aliased imprinta_m, passes when the fact is true. Every key read
	 * here is in KEYS.
	 *
	 * @return array<string, string>
	 */
	private function facts(): array {
		global $wpdb;

		$rules   = $this->repository->current_rules();
		$skipped = array_map(
			static fn( array $place ): string => self::fact( AnalysisCodec::SKIPPED_TEXT, 'LIKE %s', '%' . $wpdb->esc_like( '{"container":"' . $place[0]->value . '","field":"' . $place[1] . '"}' ) . '%' ), // As AnalysisCodec writes it.
			SkippedText::SOURCE_TYPE_PLACES
		);
		$signal  = '"kind":"' . SignalKind::DigitalSourceType->value . '","value":"([^"\\\\]|\\\\.)*","container":"' . Container::Xmp->value . '"';

		return array(
			'analysed'       => self::fact( AnalysisCodec::STATUS, "<> ''" ),
			'unread'         => self::fact( AnalysisCodec::STATUS, 'IN (%s, %s)', Status::Unsupported->value, Status::Error->value ),
			'rewritten'      => self::fact( AnalysisCodec::REWRITTEN, "= '1'" ),
			'current_rules'  => self::fact( AnalysisCodec::RULES_VERSION, 'IN (' . implode( ',', array_fill( 0, count( $rules ), '%s' ) ) . ')', ...$rules ),
			'iptc'           => self::fact( AnalysisCodec::IPTC_PRESENT, "= '1'" ),
			'iptc_stored'    => self::fact( AnalysisCodec::IPTC_PRESENT, "<> ''" ),
			'iptc_signal'    => self::fact( AnalysisCodec::SIGNALS, 'REGEXP %s', $signal ),
			'iptc_skipped'   => '(' . implode( ' OR ', $skipped ) . ')',
			'c2pa'           => self::fact( AnalysisCodec::C2PA_PRESENCE, 'IN (%s, %s)', C2paPresence::Embedded->value, C2paPresence::RemoteReference->value ),
			'c2pa_online'    => self::fact( AnalysisCodec::C2PA_PRESENCE, '= %s', C2paPresence::RemoteReference->value ),
			'error'          => self::fact( AnalysisCodec::ERROR, "<> ''" ),
			'processed_only' => self::fact( AnalysisCodec::PROCESSED_ONLY, "= '1'" ),
		);
	}

	/**
	 * The test that a meta row has $key and a value that passes $test.
	 *
	 * @param string $key       Meta key.
	 * @param string $test      SQL comparison written in this class, with a placeholder per value.
	 * @param string ...$values Values to compare with.
	 */
	private static function fact( string $key, string $test, string ...$values ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $test is a literal of this class; its values go through the placeholders.
		return (string) $wpdb->prepare( "imprinta_m.meta_key = %s AND imprinta_m.meta_value {$test}", $key, ...$values );
	}
}
