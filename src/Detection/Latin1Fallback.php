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
 * PNG `Software` (ADR 0016).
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
}
