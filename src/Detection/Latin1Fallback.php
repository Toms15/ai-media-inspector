<?php
/**
 * UTF-8 from text that may be Latin-1.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\BoundedText;

defined( 'ABSPATH' ) || exit;

/**
 * Reads text whose encoding the file does not reliably state: free text, and
 * PNG `Software` and property chunks (ADR 0016).
 */
final class Latin1Fallback {

	/**
	 * Untrusted text as UTF-8. Valid UTF-8 is kept as it is; otherwise each
	 * byte that is not UTF-8 is read as Latin-1, the encoding of PNG `tEXt`
	 * and the usual one of old IPTC, with the Windows-1252 apostrophe.
	 *
	 * @param string $text Whole text: a character cut at its end is read as Latin-1 too.
	 */
	public static function decode( string $text ): string {
		if ( 1 === preg_match( '//u', $text ) ) {
			return $text;
		}

		return (string) preg_replace_callback(
			BoundedText::SEQUENCE,
			static fn( array $m ): string => match ( true ) {
				'' !== ( $m[1] ?? '' ) => $m[1],
				"\x92" === $m[0]       => '’',
				default                => chr( 0xC0 | ord( $m[0] ) >> 6 ) . chr( 0x80 | ord( $m[0] ) & 0x3F ),
			},
			$text
		);
	}

	/**
	 * Untrusted text of which only the first $length bytes, once decoded, are
	 * used: the rest is left as it is, since decoding megabytes of text that is
	 * not UTF-8 would take seconds.
	 *
	 * @param string $text   Whole text.
	 * @param int    $length Bytes used.
	 */
	public static function decode_start( string $text, int $length ): string {
		// Decoding never shortens text. A character of 4 bytes with 2 of them within the length used ends 2 bytes
		// past it, and must not be split: its first byte would be read as a letter, joined to a name before it.
		// With 1 byte within, that letter takes 2 bytes and falls outside too.
		$start = $length + 2;

		return self::decode( substr( $text, 0, $start ) ) . substr( $text, $start );
	}
}
