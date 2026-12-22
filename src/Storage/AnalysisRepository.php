<?php
/**
 * Stores Analyses and Manual choices in post meta.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\ManualChoiceRecord;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\WriteRecord;
use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * The attachment's `_aimi_*` post meta. An Analysis and the Manual choice
 * live under separate keys: saving an Analysis never touches the Manual
 * choice (ADR 0003). Every key starts with an underscore and is registered
 * with `show_in_rest` off, so none reaches the public REST API.
 */
final class AnalysisRepository {

	public const MANUAL_CHOICE    = '_aimi_manual_choice';
	public const MANUAL_CHOICE_BY = '_aimi_manual_choice_by';
	public const MANUAL_CHOICE_AT = '_aimi_manual_choice_at';

	/**
	 * The Write record of an attachment whose file was marked (ADR 0018).
	 */
	public const WRITE_RECORD = '_aimi_write_record';

	/**
	 * Set on a HEIC-derived queue upload whose provisional Analysis waits
	 * for `source_image`: `/finalize` alone does not make it final (ADR 0011).
	 */
	public const AWAITS_SOURCE_IMAGE = '_aimi_awaits_source_image';

	/**
	 * State of the Signature verifier pass (ADR 0006), kept by SignaturePass.
	 */
	public const SIGNATURE_PASS = '_aimi_signature_pass';

	/**
	 * Most attachments looked up on one file: far more than one per language.
	 */
	private const MAX_SHARING = 100;

	/**
	 * Every `_aimi_*` key the plugin writes on an attachment: registered here
	 * and removed on uninstall, so no key is left behind.
	 */
	public const META_KEYS = array(
		...AnalysisCodec::KEYS,
		self::MANUAL_CHOICE,
		self::MANUAL_CHOICE_BY,
		self::MANUAL_CHOICE_AT,
		self::WRITE_RECORD,
		self::AWAITS_SOURCE_IMAGE,
		self::SIGNATURE_PASS,
	);

	/**
	 * Declares every key on attachments, hidden from the REST API.
	 */
	public static function register_meta(): void {
		foreach ( self::META_KEYS as $key ) {
			register_post_meta(
				'attachment',
				$key,
				array(
					'type'          => 'string',
					'single'        => true,
					'show_in_rest'  => false,
					'auth_callback' => '__return_false',
				)
			);
		}
	}

	/**
	 * The stored Analysis of an attachment, or null when none is stored.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function find( int $attachment_id ): ?Analysis {
		$meta = array();
		foreach ( AnalysisCodec::KEYS as $key ) {
			$value        = get_post_meta( $attachment_id, $key, true );
			$meta[ $key ] = is_string( $value ) ? $value : '';
		}

		return AnalysisCodec::from_meta( $meta );
	}

	/**
	 * Stores an Analysis, replacing the previous one. The Manual choice stays.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param Analysis $analysis      Analysis to store.
	 */
	public function save( int $attachment_id, Analysis $analysis ): void {
		if ( $attachment_id < 1 ) {
			return;
		}

		foreach ( AnalysisCodec::to_meta( $analysis ) as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $attachment_id, $key );
				continue;
			}

			// update_post_meta() unslashes; keep backslashes in stored values.
			update_post_meta( $attachment_id, $key, wp_slash( $value ) );
		}
	}

	/**
	 * Attachments of this site whose attached file is $file, or whose metadata
	 * names it as an Original file in the same directory. One query, for the
	 * rare case of a replaced file, with at most MAX_SHARING results. Names
	 * are compared as the database does: the caller checks each path.
	 *
	 * @param string $file Path as `_wp_attached_file` holds it.
	 * @return int[] Attachment IDs, ascending.
	 */
	public function sharing( string $file ): array {
		global $wpdb;

		$name      = wp_basename( $file );
		$directory = substr( $file, 0, -strlen( $name ) );
		$named     = static fn( string $key ): string => '%' . $wpdb->esc_like( serialize( $key ) . serialize( $name ) ) . '%'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- As core stores it; only strings, only to search.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No core query finds a name inside the metadata; the answer must be the current one.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT f.post_id FROM {$wpdb->postmeta} f
				INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_type = 'attachment'
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = f.post_id AND m.meta_key = '_wp_attachment_metadata'
				WHERE f.meta_key = '_wp_attached_file'
				AND ( f.meta_value = %s OR ( f.meta_value LIKE %s AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s ) ) )
				ORDER BY f.post_id LIMIT %d",
				$file,
				$wpdb->esc_like( $directory ) . '%',
				$named( 'original_image' ),
				$named( 'source_image' ),
				self::MAX_SHARING
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * The stored Rules versions that are not lower than the current one,
	 * the current one always among them: an Analysis with any other value,
	 * or none, is an Earlier-rules analysis (ADR 0017). Versions compare as
	 * versions, so 1.10 is above 1.9.
	 *
	 * @return non-empty-list<string>
	 */
	public function current_rules(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Distinct values on an indexed key; the answer must be the current one.
		$stored = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", AnalysisCodec::RULES_VERSION ) );

		$current = array( PhpDetector::RULES_VERSION );
		foreach ( $stored as $version ) {
			if ( is_string( $version ) && PhpDetector::RULES_VERSION !== $version && self::is_current_rules( $version ) ) {
				$current[] = $version;
			}
		}

		return $current;
	}

	/**
	 * Whether a stored Rules version, '' when none, is not lower than the
	 * current one.
	 *
	 * @param string $version Stored Rules version.
	 */
	public static function is_current_rules( string $version ): bool {
		return '' !== $version && version_compare( $version, PhpDetector::RULES_VERSION, '>=' );
	}

	/**
	 * Whether $analysis is an Earlier-rules analysis; a Rewritten file's kept
	 * result is not one: it cannot be redone (ADR 0011).
	 *
	 * @param Analysis $analysis Stored Analysis.
	 */
	public static function is_earlier_rules( Analysis $analysis ): bool {
		return ! $analysis->rewritten && ! self::is_current_rules( $analysis->result->rules_version ?? '' );
	}

	/**
	 * Stores what a Signature verifier set on the stored Analysis: the
	 * Detected status drawn again, the Signature state and its details. The
	 * other keys, written by other steps (provisional marks), stay.
	 *
	 * @param int             $attachment_id Attachment ID.
	 * @param DetectionResult $result        The stored result with the verifier's check applied.
	 */
	public function save_signature( int $attachment_id, DetectionResult $result ): void {
		if ( $attachment_id < 1 ) {
			return;
		}

		$keys = array( AnalysisCodec::STATUS, AnalysisCodec::SIGNATURE_STATE, AnalysisCodec::INGREDIENT_FAILURE, AnalysisCodec::SIGNATURE_FAILURES, AnalysisCodec::VERIFIER_VERSION );
		$meta = AnalysisCodec::result_meta( $result );
		foreach ( $keys as $key ) {
			if ( '' === $meta[ $key ] ) {
				delete_post_meta( $attachment_id, $key );
				continue;
			}

			update_post_meta( $attachment_id, $key, wp_slash( $meta[ $key ] ) );
		}
	}

	/**
	 * Marks the stored Analysis as made from a processed version only. Does
	 * nothing when no Analysis is stored.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function mark_processed_only( int $attachment_id ): void {
		if ( null !== $this->find( $attachment_id ) ) {
			update_post_meta( $attachment_id, AnalysisCodec::PROCESSED_ONLY, '1' );
		}
	}

	/**
	 * Marks the stored Analysis final: it no longer counts as made from a
	 * processed version only. Does nothing when no Analysis is stored.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function mark_final( int $attachment_id ): void {
		if ( null !== $this->find( $attachment_id ) ) {
			update_post_meta( $attachment_id, AnalysisCodec::PROCESSED_ONLY, '0' );
		}
	}

	/**
	 * Records whether the attachment waits for the browser-made original
	 * (`source_image`) before its provisional Analysis may become final.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $awaits        Whether it waits.
	 */
	public function set_awaits_source_image( int $attachment_id, bool $awaits ): void {
		if ( $attachment_id < 1 ) {
			return;
		}

		if ( $awaits ) {
			update_post_meta( $attachment_id, self::AWAITS_SOURCE_IMAGE, '1' );
			return;
		}

		delete_post_meta( $attachment_id, self::AWAITS_SOURCE_IMAGE );
	}

	/**
	 * Whether the attachment waits for `source_image`.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function awaits_source_image( int $attachment_id ): bool {
		return '1' === get_post_meta( $attachment_id, self::AWAITS_SOURCE_IMAGE, true );
	}

	/**
	 * The Detected status: `not_scanned` when no Analysis is stored.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function detected_status( int $attachment_id ): Status {
		return $this->find( $attachment_id )?->result->status ?? Status::NotScanned;
	}

	/**
	 * The Manual choice with its author and date; `auto` when none was made.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function manual_choice( int $attachment_id ): ManualChoiceRecord {
		$choice = ManualChoice::tryFrom( (string) get_post_meta( $attachment_id, self::MANUAL_CHOICE, true ) );
		if ( null === $choice ) {
			return new ManualChoiceRecord( ManualChoice::Auto );
		}

		$by = (string) get_post_meta( $attachment_id, self::MANUAL_CHOICE_BY, true );
		$at = DateTimeImmutable::createFromFormat( DATE_ATOM, (string) get_post_meta( $attachment_id, self::MANUAL_CHOICE_AT, true ) );

		return new ManualChoiceRecord(
			$choice,
			ctype_digit( $by ) ? (int) $by : null,
			false === $at ? null : $at,
		);
	}

	/**
	 * Stores a Manual choice with who made it and when. No Analysis writes it.
	 *
	 * @param int                    $attachment_id Attachment ID.
	 * @param ManualChoice           $choice        What the person declared.
	 * @param int                    $user_id       Who declared it.
	 * @param DateTimeImmutable|null $made_at       When; now when null.
	 */
	public function save_manual_choice( int $attachment_id, ManualChoice $choice, int $user_id, ?DateTimeImmutable $made_at = null ): void {
		$made_at ??= new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		update_post_meta( $attachment_id, self::MANUAL_CHOICE, $choice->value );
		update_post_meta( $attachment_id, self::MANUAL_CHOICE_BY, (string) max( 0, $user_id ) );
		update_post_meta( $attachment_id, self::MANUAL_CHOICE_AT, $made_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( DATE_ATOM ) );
	}

	/**
	 * The Effective status: the Manual choice unless `auto`, else the
	 * Detected status, `provisional` for a Provisional analysis with no marker.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function effective_status( int $attachment_id ): EffectiveStatus {
		$analysis = $this->find( $attachment_id );

		return EffectiveStatus::of(
			$this->manual_choice( $attachment_id )->choice,
			$analysis?->result->status ?? Status::NotScanned,
			$analysis?->is_provisional() ?? false,
		);
	}

	/**
	 * Stores the Write record of a marked attachment, replacing an earlier one.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param WriteRecord $record        What was written.
	 */
	public function save_write_record( int $attachment_id, WriteRecord $record ): void {
		if ( $attachment_id < 1 ) {
			return;
		}

		update_post_meta( $attachment_id, self::WRITE_RECORD, wp_slash( (string) wp_json_encode( $record->to_array() ) ) );
	}

	/**
	 * The Write record of an attachment, or null when none is stored.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function write_record( int $attachment_id ): ?WriteRecord {
		$stored = get_post_meta( $attachment_id, self::WRITE_RECORD, true );

		return is_string( $stored ) && '' !== $stored ? WriteRecord::from_array( json_decode( $stored, true ) ) : null;
	}
}
