<?php
/**
 * Turns an Analysis into post meta values and back.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\SkippedText;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Pure mapping between an Analysis and its `_aimi_*` post meta, every value a
 * bounded string. No WordPress here, so the unit suite covers it. Reading is
 * lenient about unknown values and strict about the Detection result's
 * invariants: stored meta that breaks them is no Analysis at all.
 */
final class AnalysisCodec {

	public const STATUS              = '_aimi_status';
	public const SIGNALS             = '_aimi_signals';
	public const SKIPPED_TEXT        = '_aimi_skipped_text';
	public const TOOL                = '_aimi_tool';
	public const AI_TOOLS            = '_aimi_ai_tools';
	public const CREATION_DATE       = '_aimi_creation_date';
	public const IPTC_PRESENT        = '_aimi_iptc_present';
	public const C2PA_PRESENCE       = '_aimi_c2pa_presence';
	public const C2PA_READABLE       = '_aimi_c2pa_readable';
	public const REMOTE_MANIFEST_URI = '_aimi_remote_manifest_uri';
	public const SIGNATURE_STATE     = '_aimi_signature_state';
	public const INGREDIENT_FAILURE  = '_aimi_ingredient_failure';
	public const SIGNATURE_FAILURES  = '_aimi_signature_failures';
	public const VERIFIER_VERSION    = '_aimi_verifier_version';
	public const DETECTOR_VERSION    = '_aimi_detector_version';
	public const RULES_VERSION       = '_aimi_rules_version';
	public const ERROR               = '_aimi_error';
	public const FILE                = '_aimi_file';
	public const FILE_SIZE           = '_aimi_file_size';
	public const FILE_MTIME          = '_aimi_file_mtime';
	public const FILE_HASH           = '_aimi_file_hash';
	public const ANALYSED_AT         = '_aimi_analysed_at';
	public const PROCESSED_ONLY      = '_aimi_processed_only';
	public const REWRITTEN           = '_aimi_rewritten';
	public const EARLIER_STATUS      = '_aimi_earlier_status';
	public const FILE_CHANGED        = '_aimi_file_changed';
	public const HELD                = '_aimi_held';

	/**
	 * Every key an Analysis writes. A new Analysis replaces all of them.
	 */
	public const KEYS = array(
		self::STATUS,
		self::SIGNALS,
		self::SKIPPED_TEXT,
		self::TOOL,
		self::AI_TOOLS,
		self::CREATION_DATE,
		self::IPTC_PRESENT,
		self::C2PA_PRESENCE,
		self::C2PA_READABLE,
		self::REMOTE_MANIFEST_URI,
		self::SIGNATURE_STATE,
		self::INGREDIENT_FAILURE,
		self::SIGNATURE_FAILURES,
		self::VERIFIER_VERSION,
		self::DETECTOR_VERSION,
		self::RULES_VERSION,
		self::ERROR,
		self::FILE,
		self::FILE_SIZE,
		self::FILE_MTIME,
		self::FILE_HASH,
		self::ANALYSED_AT,
		self::PROCESSED_ONLY,
		self::REWRITTEN,
		self::EARLIER_STATUS,
		self::FILE_CHANGED,
		self::HELD,
	);

	/**
	 * Most Signals kept per Analysis; the weakest are dropped (see kept()).
	 */
	public const MAX_SIGNALS = 32;

	/**
	 * Hash algorithm of the stored file hash.
	 */
	public const HASH_ALGORITHM = 'sha256';

	/**
	 * Format of the stored dates.
	 */
	private const DATE_FORMAT = DATE_ATOM;

	/**
	 * The post meta of $analysis: every key in KEYS, '' when a value is absent.
	 *
	 * @param Analysis $analysis Analysis to store.
	 * @return array<string, string>
	 */
	public static function to_meta( Analysis $analysis ): array {
		$fingerprint = $analysis->fingerprint;

		return array_merge(
			self::result_meta( $analysis->result ),
			array(
				self::FILE           => $analysis->file ?? '',
				self::FILE_SIZE      => null === $fingerprint ? '' : (string) $fingerprint->size,
				self::FILE_MTIME     => null === $fingerprint ? '' : (string) $fingerprint->mtime,
				self::FILE_HASH      => null === $fingerprint ? '' : $fingerprint->hash,
				self::ANALYSED_AT    => $analysis->analysed_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DATE_FORMAT ),
				self::PROCESSED_ONLY => $analysis->processed_only ? '1' : '0',
				self::REWRITTEN      => $analysis->rewritten ? '1' : '',
				self::EARLIER_STATUS => $analysis->earlier_status->value ?? '',
				self::FILE_CHANGED   => $analysis->file_changed ? '1' : '',
				self::HELD           => null === $analysis->held ? '' : trim( $analysis->held->status->value . ' ' . $analysis->held->error ),
			)
		);
	}

	/**
	 * The post meta of a Detection result alone: every key in KEYS but the
	 * file, fingerprint, date and marks of its Analysis.
	 *
	 * @param DetectionResult $result Detection result to store.
	 * @return array<string, string>
	 */
	public static function result_meta( DetectionResult $result ): array {
		$signals = array();
		foreach ( self::kept( $result->signals ) as $signal ) {
			$signals[] = array(
				'kind'       => $signal->kind->value,
				'value'      => $signal->value,
				'container'  => $signal->container->value,
				'confidence' => $signal->confidence->value,
				'scope'      => $signal->scope->value,
			) + ( null === $signal->field ? array() : array( 'field' => $signal->field ) );
		}

		$skipped = array();
		foreach ( array_slice( $result->skipped_text, 0, self::MAX_SIGNALS ) as $text ) {
			$skipped[] = array(
				'container' => $text->container->value,
				'field'     => $text->field,
			);
		}

		return array(
			self::STATUS              => $result->status->value,
			self::SIGNALS             => (string) json_encode( $signals, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure class without WordPress; values are bounded strings.
			self::SKIPPED_TEXT        => array() === $skipped ? '' : (string) json_encode( $skipped, JSON_UNESCAPED_SLASHES ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure class without WordPress; the detector's own field names.
			self::TOOL                => $result->tool ?? '',
			self::AI_TOOLS            => array() === $result->ai_tools ? '' : (string) json_encode( $result->ai_tools, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure class without WordPress; names of the plugin's lists, valid UTF-8.
			self::CREATION_DATE       => $result->creation_date?->format( self::DATE_FORMAT ) ?? '',
			self::IPTC_PRESENT        => $result->iptc_present ? '1' : '0',
			self::C2PA_PRESENCE       => $result->c2pa_presence->value,
			self::C2PA_READABLE       => $result->c2pa_readable ? '1' : '0',
			self::REMOTE_MANIFEST_URI => $result->remote_manifest_uri ?? '',
			self::SIGNATURE_STATE     => $result->signature_state->value,
			self::INGREDIENT_FAILURE  => $result->ingredient_failure ? '1' : '',
			self::SIGNATURE_FAILURES  => array() === $result->signature_failures ? '' : (string) json_encode( $result->signature_failures, JSON_UNESCAPED_SLASHES ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure class without WordPress; codes are filtered ASCII.
			self::VERIFIER_VERSION    => $result->verifier_version ?? '',
			self::DETECTOR_VERSION    => $result->detector_version,
			self::RULES_VERSION       => $result->rules_version ?? '',
			self::ERROR               => $result->error ?? '',
		);
	}

	/**
	 * The Signals to store, at most MAX_SIGNALS, in precedence order. What is
	 * drawn again from the stored ones (the status after a signature check,
	 * the Verdict, the IPTC and C2PA rows, whether the other AI traces are
	 * Confirmations, the line on a Declared watermark) must be what the full
	 * list gives, so the first of each group those read has its place
	 * reserved. Which traces are listed is not covered: the weakest of the
	 * others are dropped (ADR 0007).
	 *
	 * @param Signal[] $signals Every Signal found.
	 * @return list<Signal>
	 */
	private static function kept( array $signals ): array {
		$ranked = StatusDerivation::by_precedence( $signals );
		$type   = static fn( Signal $s ): bool => SignalKind::DigitalSourceType === $s->kind;
		$groups = array(
			static fn(): bool => true,
			static fn( Signal $s ): bool => Container::C2pa !== $s->container,
			static fn( Signal $s ): bool => $type( $s ) && in_array( $s->container, Container::IPTC_SOURCES, true ),
			static fn( Signal $s ): bool => $type( $s ) && Container::C2pa === $s->container,
			static fn( Signal $s ): bool => SignalKind::AiDisclosure === $s->kind,
			static fn( Signal $s ): bool => SignalKind::DeclaredWatermark === $s->kind,
		);

		$places = array();
		foreach ( $groups as $group ) {
			$first = array_key_first( array_filter( $ranked, $group ) );
			if ( null !== $first ) {
				$places[ $first ] = true;
			}
		}

		// The reserved places first, then the others in order.
		$places = array_slice( $places + array_fill_keys( array_keys( $ranked ), true ), 0, self::MAX_SIGNALS, true );

		return array_values( array_intersect_key( $ranked, $places ) );
	}

	/**
	 * The Analysis stored in $meta, or null when there is none or it is not
	 * a valid one (unknown status, broken C2PA invariants, no date).
	 *
	 * @param array<string, string> $meta Post meta values by key; missing keys count as ''.
	 */
	public static function from_meta( array $meta ): ?Analysis {
		$get    = static fn( string $key ): string => $meta[ $key ] ?? '';
		$status = Status::tryFrom( $get( self::STATUS ) );
		$at     = self::date( $get( self::ANALYSED_AT ) );
		if ( null === $status || Status::NotScanned === $status || null === $at ) {
			return null;
		}

		$presence  = C2paPresence::tryFrom( $get( self::C2PA_PRESENCE ) ) ?? C2paPresence::None;
		$signature = SignatureState::tryFrom( $get( self::SIGNATURE_STATE ) ) ?? SignatureState::Unsigned;

		try {
			$result = new DetectionResult(
				$status,
				self::signals( $get( self::SIGNALS ) ),
				self::optional( $get( self::TOOL ) ),
				self::date( $get( self::CREATION_DATE ) ),
				$presence,
				$signature,
				$get( self::DETECTOR_VERSION ),
				self::optional( $get( self::ERROR ) ),
				'0' !== $get( self::C2PA_READABLE ),
				self::optional( $get( self::REMOTE_MANIFEST_URI ) ),
				self::optional( $get( self::RULES_VERSION ) ),
				'1' === $get( self::INGREDIENT_FAILURE ),
				self::failures( $get( self::SIGNATURE_FAILURES ) ),
				self::optional( $get( self::VERIFIER_VERSION ) ),
				self::skipped_text( $get( self::SKIPPED_TEXT ) ),
				'' === $get( self::IPTC_PRESENT ) ? null : '1' === $get( self::IPTC_PRESENT ), // Absent before 1.1.0.
				self::ai_tools( $get( self::AI_TOOLS ) ),
			);
		} catch ( Throwable ) {
			return null;
		}

		// The status an `error` holds back, then its own error, if any: the rest of that result is stored as usual.
		[ $held, $held_error ] = explode( ' ', $get( self::HELD ), 2 ) + array( '', null );
		$held                  = Status::Error === $status ? Status::tryFrom( $held ) : null;

		return new Analysis(
			$result,
			self::optional( $get( self::FILE ) ),
			self::fingerprint( $get( self::FILE_SIZE ), $get( self::FILE_MTIME ), $get( self::FILE_HASH ) ),
			$at,
			'1' === $get( self::PROCESSED_ONLY ),
			'1' === $get( self::REWRITTEN ),
			Status::tryFrom( $get( self::EARLIER_STATUS ) ),
			'1' === $get( self::FILE_CHANGED ),
			null === $held ? null : $result->with_status( $held, $held_error ),
		);
	}

	/**
	 * The AI tools in a stored JSON list, skipping any entry that is not a
	 * name; an empty list when absent: none was found, or the Analysis is
	 * from before 1.1.0.
	 *
	 * @param string $json Stored value.
	 * @return list<string>
	 */
	public static function ai_tools( string $json ): array {
		$list = '' === $json ? null : json_decode( $json, true, 2 );

		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	/**
	 * The Signals in a stored JSON list, skipping any entry that is not one.
	 *
	 * @param string $json Stored value.
	 * @return Signal[]
	 */
	public static function signals( string $json ): array {
		$list = json_decode( $json, true, 3 );
		if ( ! is_array( $list ) ) {
			return array();
		}

		$signals = array();
		foreach ( array_slice( $list, 0, self::MAX_SIGNALS ) as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['value'] ?? null ) ) {
				continue;
			}

			$kind       = SignalKind::tryFrom( (string) ( $entry['kind'] ?? '' ) );
			$container  = Container::tryFrom( (string) ( $entry['container'] ?? '' ) );
			$confidence = Confidence::tryFrom( (string) ( $entry['confidence'] ?? '' ) );
			$scope      = Scope::tryFrom( (string) ( $entry['scope'] ?? '' ) );
			if ( null === $kind || null === $container || null === $confidence || null === $scope ) {
				continue;
			}

			$field     = $entry['field'] ?? null;
			$signals[] = new Signal( $kind, $entry['value'], $container, $confidence, $scope, is_string( $field ) ? $field : null );
		}

		return $signals;
	}

	/**
	 * The free-text fields in a stored JSON list, skipping any entry that is
	 * not one; an empty list when absent, as in an older Analysis.
	 *
	 * @param string $json Stored value.
	 * @return SkippedText[]
	 */
	private static function skipped_text( string $json ): array {
		$list    = '' === $json ? null : json_decode( $json, true, 3 );
		$skipped = array();
		foreach ( is_array( $list ) ? array_slice( $list, 0, self::MAX_SIGNALS ) : array() as $entry ) {
			$container = is_array( $entry ) ? Container::tryFrom( (string) ( $entry['container'] ?? '' ) ) : null;
			if ( null !== $container && is_string( $entry['field'] ?? null ) ) {
				$skipped[] = new SkippedText( $container, $entry['field'] );
			}
		}

		return $skipped;
	}

	/**
	 * The stored failure codes; an empty list when absent or not a list.
	 *
	 * @param string $json Stored value.
	 * @return array<mixed>
	 */
	private static function failures( string $json ): array {
		$list = '' === $json ? null : json_decode( $json, true, 2 );

		return is_array( $list ) ? $list : array();
	}

	/**
	 * The stored fingerprint, or null unless all three values are valid.
	 *
	 * @param string $size  Stored size.
	 * @param string $mtime Stored mtime.
	 * @param string $hash  Stored hash.
	 */
	private static function fingerprint( string $size, string $mtime, string $hash ): ?FileFingerprint {
		$digits = '/^[0-9]{1,19}$/D';
		if ( ! preg_match( $digits, $size ) || ! preg_match( $digits, $mtime ) || ! preg_match( '/^[0-9a-f]{64}$/D', $hash ) ) {
			return null;
		}

		return new FileFingerprint( (int) $size, (int) $mtime, $hash );
	}

	/**
	 * A stored date, or null when absent or not one.
	 *
	 * @param string $value Stored value.
	 */
	private static function date( string $value ): ?DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( self::DATE_FORMAT, $value );

		return false === $date ? null : $date;
	}

	/**
	 * Null for an absent ('') value.
	 *
	 * @param string $value Stored value.
	 */
	private static function optional( string $value ): ?string {
		return '' === $value ? null : $value;
	}
}
