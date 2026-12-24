<?php
/**
 * Counts the items of a JSON document without decoding it.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether a JSON document is too large to hand to json_decode(), which
 * has a depth limit but none on the number of items: a `[` takes one byte in
 * the file and about 200 in PHP (#182).
 *
 * The counting rule, which every Detector must follow (ADR 0009): the items
 * are the bytes `[`, `{` and `,` outside strings, in the document as it is in
 * the file. So each list or map counts as one, and so does each value or
 * member after the first in it: `[]` is 1 item, `[1]` is 1, `[1,2]` is 2 and
 * `{"a":[],"b":0}` is 3. A string runs from a `"` to the next `"` that no
 * backslash escapes, a backslash escaping the one byte after it.
 *
 * Nothing is checked beyond that: malformed JSON gets some count, and is left
 * for json_decode() to refuse.
 */
final class JsonItems {

	/**
	 * Whether $json holds more than $max items. Reads each byte once at most
	 * and stops at the first item over $max.
	 *
	 * @param string $json JSON bytes (untrusted).
	 * @param int    $max  Most items allowed.
	 */
	public static function exceed( string $json, int $max ): bool {
		$length = strlen( $json );
		$items  = 0;

		for ( $i = strcspn( $json, '"[{,' ); $i < $length; $i += strcspn( $json, '"[{,', $i ) ) {
			if ( '"' === $json[ $i ] ) {
				$i = self::after_string( $json, $i + 1, $length );
				continue;
			}

			if ( ++$items > $max ) {
				return true;
			}
			++$i;
		}

		return false;
	}

	/**
	 * The offset after the quote that closes a string, or $length or more when
	 * none does.
	 *
	 * @param string $json   JSON bytes.
	 * @param int    $offset First byte of the string's content.
	 * @param int    $length Length of $json.
	 */
	private static function after_string( string $json, int $offset, int $length ): int {
		while ( $offset < $length ) {
			$offset += strcspn( $json, '"\\', $offset );
			if ( $offset >= $length || '"' === $json[ $offset ] ) {
				return $offset + 1;
			}
			$offset += 2; // The backslash and the byte it escapes.
		}

		return $length;
	}
}
