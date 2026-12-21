<?php
/**
 * Finds images by the provenance metadata their Analysis recorded.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\ProvenanceFilter;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * One SQL condition per ProvenanceFilter, shared by the counts and the list
 * filter so that they always agree (ADR 0017). Each looks up single meta rows
 * by post ID: as a meta query, its many alternatives would join every meta
 * row of an image with every other.
 */
final class ProvenanceQuery {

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
		return self::build( $filter, $this->repository->current_rules() );
	}

	/**
	 * Images per ProvenanceFilter value, among those the Media Library list
	 * and the scan take.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;

		$rules  = $this->repository->current_rules();
		$counts = array();
		foreach ( ProvenanceFilter::cases() as $filter ) {
			$condition = self::build( $filter, $rules );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $condition is prepared in meta(); the counts must be the current ones.
			$counts[ $filter->value ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$wpdb->posts}.post_type = 'attachment' AND {$wpdb->posts}.post_mime_type LIKE 'image/%' AND {$wpdb->posts}.post_status IN ('inherit', 'private') AND {$condition}" );
		}

		return $counts;
	}

	/**
	 * The condition of $filter.
	 *
	 * @param ProvenanceFilter $filter What to keep.
	 * @param string[]         $rules  Stored Rules versions that are not earlier.
	 *
	 * @phpstan-param non-empty-list<string> $rules
	 */
	private static function build( ProvenanceFilter $filter, array $rules ): string {
		// As the scan scope for Earlier-rules analyses: a Rewritten file's kept result is not one (ADR 0011).
		$analysed = self::meta( AnalysisCodec::STATUS, "<> ''" );
		$current  = '(' . self::meta( AnalysisCodec::REWRITTEN, "= '1'" ) . ' OR ' . self::meta( AnalysisCodec::RULES_VERSION, 'IN (' . implode( ',', array_fill( 0, count( $rules ), '%s' ) ) . ')', ...$rules ) . ')';
		if ( ProvenanceFilter::EarlierRules === $filter ) {
			return "({$analysed} AND NOT {$current})";
		}

		// A kept result may predate the stored presence: its Signals still tell.
		$signal = '"kind":"' . SignalKind::DigitalSourceType->value . '","value":"([^"\\\\]|\\\\.)*","container":"' . Container::Xmp->value . '"';
		$iptc   = '(' . self::meta( AnalysisCodec::IPTC_PRESENT, "= '1'" )
			. ' OR (NOT ' . self::meta( AnalysisCodec::IPTC_PRESENT, "<> ''" ) . ' AND ' . self::meta( AnalysisCodec::SIGNALS, 'REGEXP %s', $signal ) . '))';
		$c2pa   = self::meta( AnalysisCodec::C2PA_PRESENCE, 'IN (%s, %s)', C2paPresence::Embedded->value, C2paPresence::RemoteReference->value );

		$test = match ( $filter ) {
			ProvenanceFilter::IptcAndC2pa => "{$iptc} AND {$c2pa}",
			ProvenanceFilter::IptcOnly    => "{$iptc} AND NOT {$c2pa}",
			ProvenanceFilter::C2paOnly    => "{$c2pa} AND NOT {$iptc}",
			ProvenanceFilter::C2paOnline  => self::meta( AnalysisCodec::C2PA_PRESENCE, '= %s', C2paPresence::RemoteReference->value ),
			// Only a file read in full can be said to carry neither: not an unsupported, damaged or partly read one, nor a processed version.
			ProvenanceFilter::Neither     => "NOT {$iptc} AND NOT {$c2pa}"
				. ' AND NOT ' . self::meta( AnalysisCodec::STATUS, 'IN (%s, %s)', Status::Unsupported->value, Status::Error->value )
				. ' AND NOT ' . self::meta( AnalysisCodec::ERROR, "<> ''" )
				. ' AND NOT ' . self::meta( AnalysisCodec::PROCESSED_ONLY, "= '1'" ),
		};

		return "({$analysed} AND {$current} AND {$test})";
	}

	/**
	 * The condition that an image has the meta $key with a value that passes
	 * $test.
	 *
	 * @param string $key       Meta key.
	 * @param string $test      SQL comparison written in this class, with a placeholder per value.
	 * @param string ...$values Values to compare with.
	 */
	private static function meta( string $key, string $test, string ...$values ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $test is a literal of this class; its values go through the placeholders.
		return (string) $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->postmeta} aimi_m WHERE aimi_m.post_id = {$wpdb->posts}.ID AND aimi_m.meta_key = %s AND aimi_m.meta_value {$test})", $key, ...$values );
	}
}
