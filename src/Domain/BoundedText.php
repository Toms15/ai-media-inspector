<?php
/**
 * Length cap for text read from files.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Cuts untrusted text to a byte budget and makes it valid UTF-8, without
 * relying on mbstring (not guaranteed on WordPress hosts).
 */
final class BoundedText {

	/**
	 * One well-formed UTF-8 sequence (RFC 3629), captured, or any other single byte.
	 */
	public const SEQUENCE = '/([\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|./s';

	/**
	 * At most $max_bytes of $text, cut at a character boundary, with every
	 * byte that is not part of valid UTF-8 replaced by "?".
	 *
	 * @param string $text      Untrusted text.
	 * @param int    $max_bytes Byte budget, at least 1.
	 */
	public static function cut( string $text, int $max_bytes ): string {
		// A character starting before the budget ends at most 3 bytes past it.
		$text = substr( $text, 0, $max_bytes + 3 );

		if ( ! preg_match( '//u', $text ) ) {
			$text = (string) preg_replace_callback(
				self::SEQUENCE,
				static fn( array $m ): string => '' !== ( $m[1] ?? '' ) ? $m[1] : '?',
				$text
			);
		}

		if ( strlen( $text ) <= $max_bytes ) {
			return $text;
		}

		$text = substr( $text, 0, $max_bytes );

		// Drop the continuation bytes and lead byte of a character the cut split.
		$dropped = 0;
		while ( $dropped < 3 && ! preg_match( '//u', $text ) ) {
			$text = substr( $text, 0, -1 );
			++$dropped;
		}

		return $text;
	}
}
