<?php
/**
 * ImageMagick raw profiles in PNG text.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Decodes the text ImageMagick keeps a metadata profile in when it writes a
 * PNG: a blank line, the profile's name, its length in decimal, then its bytes
 * in hex, with line breaks among the digits. The length declared bounds the
 * text, so the caller can refuse it before inflating the rest.
 */
final class RawProfile {

	/**
	 * Longest header, in bytes; ImageMagick's own take about 15.
	 */
	public const MAX_HEADER = 64;

	/**
	 * Whitespace accepted among the digits: one byte for every
	 * BYTES_PER_SPACE of data (ImageMagick breaks a line every 36), and
	 * SPARE_SPACES more.
	 */
	private const BYTES_PER_SPACE = 16;
	private const SPARE_SPACES    = 64;

	/**
	 * Bytes of text decoded per step, so no second copy of the text is held.
	 */
	private const STEP = 64 * 1024;

	private const DIGITS = '0123456789abcdefABCDEF';
	private const SPACES = array( "\n", "\r", "\t", ' ' );

	/**
	 * Builds a profile from its header.
	 *
	 * @param int $start  Where the hex starts in the text.
	 * @param int $length Bytes of data declared.
	 */
	private function __construct(
		private readonly int $start,
		public readonly int $length,
	) {}

	/**
	 * Reads the header.
	 *
	 * @param string $head Start of the text, at least MAX_HEADER bytes if it is that long (untrusted).
	 *
	 * @throws UnreadableFile When there is no valid header in the first MAX_HEADER bytes.
	 */
	public static function from_head( string $head ): self {
		if ( ! preg_match( '/\A\n[^\n]+\n[ \t]*([0-9]{1,10})\n/', substr( $head, 0, self::MAX_HEADER ), $match ) ) {
			throw self::malformed();
		}

		return new self( strlen( $match[0] ), (int) $match[1] );
	}

	/**
	 * Longest text a profile of $length bytes can take, header included.
	 *
	 * @param int $length Bytes of data.
	 */
	public static function max_text( int $length ): int {
		return self::MAX_HEADER + self::max_digits( $length );
	}

	/**
	 * Longest text of this profile, its header included.
	 */
	public function text_limit(): int {
		return $this->start + self::max_digits( $this->length );
	}

	/**
	 * The profile's data.
	 *
	 * @param string $text Whole text, header included (untrusted).
	 *
	 * @throws UnreadableFile When the text is not the hex of exactly the length declared, or has too much whitespace.
	 */
	public function decode( string $text ): string {
		$size = strlen( $text );
		if ( $size > $this->text_limit() ) {
			throw self::malformed();
		}

		// The digits present against the length declared, before any is decoded.
		$spaces = 0;
		foreach ( self::SPACES as $space ) {
			$spaces += substr_count( $text, $space, $this->start );
		}
		if ( 2 * $this->length !== $size - $this->start - $spaces ) {
			throw self::malformed();
		}

		$data  = '';
		$carry = '';
		for ( $offset = $this->start; $offset < $size; $offset += self::STEP ) {
			$digits = $carry . str_replace( self::SPACES, '', substr( $text, $offset, self::STEP ) );
			if ( strspn( $digits, self::DIGITS ) !== strlen( $digits ) ) {
				throw self::malformed();
			}

			$carry = strlen( $digits ) % 2 ? substr( $digits, -1 ) : '';
			$data .= (string) hex2bin( substr( $digits, 0, strlen( $digits ) - strlen( $carry ) ) );
		}

		return $data;
	}

	/**
	 * Most bytes the hex of $length bytes can take, whitespace included.
	 *
	 * @param int $length Bytes of data.
	 */
	private static function max_digits( int $length ): int {
		return 2 * $length + intdiv( $length, self::BYTES_PER_SPACE ) + self::SPARE_SPACES;
	}

	/**
	 * The one error for a profile that does not read as declared.
	 */
	private static function malformed(): UnreadableFile {
		return new UnreadableFile( 'A raw profile in the PNG is malformed or has a false length.' );
	}
}
