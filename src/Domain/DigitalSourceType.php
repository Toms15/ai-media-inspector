<?php
/**
 * IPTC / C2PA Digital Source Type vocabulary mapping.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a Digital Source Type value to the AI status it indicates (decision 9 in
 * #1; evidence in docs/research/iptc-digital-source-type.md). Values that are
 * not an AI Marker map to null, never to anything meaning "not AI".
 */
final class DigitalSourceType {

	/**
	 * Longest raw value worth matching; the longest known URI is under 100 bytes.
	 */
	public const MAX_VALUE_LENGTH = 512;

	private const IPTC_NAMESPACE = 'cv.iptc.org/newscodes/digitalsourcetype/';
	private const C2PA_NAMESPACE = 'c2pa.org/digitalsourcetype/';
	private const IPTC_QCODE     = 'digsrctype:';

	/**
	 * IPTC codes that are an AI Marker. Every other IPTC code (digitalCapture,
	 * algorithmicMedia, the retired softwareImage...) is not.
	 */
	private const IPTC_AI_CODES = array(
		'trainedalgorithmicmedia'              => Status::Generated,
		'compositewithtrainedalgorithmicmedia' => Status::Edited,
		'compositesynthetic'                   => Status::Edited,
		'composite'                            => Status::Review,
		'virtualrecording'                     => Status::Review,
	);

	/**
	 * C2PA-specific codes that are an AI Marker (`empty` is not).
	 */
	private const C2PA_AI_CODES = array(
		'trainedalgorithmicdata' => Status::Generated,
	);

	/**
	 * Deprecated bare C2PA form, replaced by the c2pa.org URI in C2PA 2.2.
	 */
	private const C2PA_DEPRECATED = 'c2pa.trainedalgorithmicdata';

	/**
	 * The AI status a value indicates: Generated, Edited or Review, or null when
	 * the value is not an AI Marker (unknown, malformed or non-AI).
	 *
	 * Accepts the full URI (http or https, optional trailing slash), the QCode
	 * `digsrctype:<code>`, the bare code and the deprecated C2PA form. Codes
	 * match case-insensitively: no two codes differ only by case.
	 *
	 * @param string $value Raw value read from the file (untrusted).
	 */
	public static function classify( string $value ): ?Status {
		if ( strlen( $value ) > self::MAX_VALUE_LENGTH ) {
			return null;
		}

		$value = strtolower( trim( $value ) );

		if ( self::C2PA_DEPRECATED === $value ) {
			return Status::Generated;
		}

		if ( str_starts_with( $value, self::IPTC_QCODE ) ) {
			return self::IPTC_AI_CODES[ substr( $value, strlen( self::IPTC_QCODE ) ) ] ?? null;
		}

		$path = self::strip_scheme( $value );

		if ( null === $path ) {
			return self::IPTC_AI_CODES[ $value ] ?? null;
		}

		$code = str_ends_with( $path, '/' ) ? substr( $path, 0, -1 ) : $path;

		if ( str_starts_with( $code, self::IPTC_NAMESPACE ) ) {
			return self::IPTC_AI_CODES[ substr( $code, strlen( self::IPTC_NAMESPACE ) ) ] ?? null;
		}

		if ( str_starts_with( $code, self::C2PA_NAMESPACE ) ) {
			return self::C2PA_AI_CODES[ substr( $code, strlen( self::C2PA_NAMESPACE ) ) ] ?? null;
		}

		return null;
	}

	/**
	 * The value without its http:// or https:// scheme, or null if it has none.
	 *
	 * @param string $value Lower-cased value.
	 */
	private static function strip_scheme( string $value ): ?string {
		foreach ( array( 'http://', 'https://' ) as $scheme ) {
			if ( str_starts_with( $value, $scheme ) ) {
				return substr( $value, strlen( $scheme ) );
			}
		}

		return null;
	}
}
