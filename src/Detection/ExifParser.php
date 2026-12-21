<?php
/**
 * EXIF (TIFF) parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Software (IFD0) and DateTimeOriginal (Exif IFD) from a TIFF block,
 * and tells which fields hold generation parameters: `UserComment` (Exif
 * IFD) and the IFD0 tags ComfyUI writes its JSON into. Only those two IFDs
 * are visited, so a looping IFD chain cannot trap it. Text is tested up to
 * GenerationParameters::MAX_TEXT_LENGTH and never returned.
 */
final class ExifParser {

	/**
	 * Most entries read from one IFD.
	 */
	private const MAX_ENTRIES = 1024;

	private const TAG_SOFTWARE           = 0x0131;
	private const TAG_EXIF_IFD           = 0x8769;
	private const TAG_DATE_TIME_ORIGINAL = 0x9003;
	private const TAG_USER_COMMENT       = 0x9286;

	/**
	 * IFD0 tags ComfyUI writes `prompt:` and `workflow:` JSON into: Model,
	 * then Make and downwards for each further key (research §4.2).
	 */
	private const COMFYUI_TAGS = array(
		0x0110 => 'Model',
		0x010F => 'Make',
		0x010E => 'ImageDescription',
		0x010D => 'DocumentName',
	);

	/**
	 * Character codes of `UserComment`: its first 8 bytes.
	 */
	private const CODE_UNICODE = "UNICODE\x00";
	private const CODE_LENGTH  = 8;

	/**
	 * Software and DateTimeOriginal, each null when absent, and the names of
	 * the fields holding generation parameters.
	 *
	 * @param string $tiff TIFF block, with or without the "Exif\0\0" prefix (untrusted).
	 * @return array{software: ?string, date_time_original: ?string, generation_parameters: list<string>}
	 *
	 * @throws UnreadableFile When a length or offset is false.
	 */
	public static function parse( string $tiff ): array {
		if ( str_starts_with( $tiff, "Exif\x00\x00" ) ) {
			$tiff = substr( $tiff, 6 );
		}

		$order = Bytes::slice( $tiff, 0, 4 );
		if ( "MM\x00\x2A" !== $order && "II\x2A\x00" !== $order ) {
			throw new UnreadableFile( 'The EXIF block has no valid TIFF header.' );
		}

		$big_endian = 'M' === $order[0];
		$ifd0       = self::entries( $tiff, Bytes::u32( $tiff, 4, $big_endian ), $big_endian );
		$date       = null;
		$parameters = array();

		foreach ( self::COMFYUI_TAGS as $tag => $name ) {
			if ( isset( $ifd0[ $tag ] ) && 2 === Bytes::u16( $ifd0[ $tag ], 2, $big_endian ) ) {
				[ $text, $cut ] = self::head( $tiff, $ifd0[ $tag ], $big_endian );
				if ( GenerationParameters::comfyui( rtrim( $text, "\x00" ), $cut ) ) {
					$parameters[] = $name;
				}
			}
		}

		if ( isset( $ifd0[ self::TAG_EXIF_IFD ] ) ) {
			$exif = self::entries( $tiff, Bytes::u32( $ifd0[ self::TAG_EXIF_IFD ], 8, $big_endian ), $big_endian );
			$date = isset( $exif[ self::TAG_DATE_TIME_ORIGINAL ] ) ? self::ascii( $tiff, $exif[ self::TAG_DATE_TIME_ORIGINAL ], $big_endian ) : null;

			if ( isset( $exif[ self::TAG_USER_COMMENT ] ) && self::user_comment( $tiff, $exif[ self::TAG_USER_COMMENT ], $big_endian ) ) {
				$parameters[] = 'UserComment';
			}
		}

		return array(
			'software'              => isset( $ifd0[ self::TAG_SOFTWARE ] ) ? self::ascii( $tiff, $ifd0[ self::TAG_SOFTWARE ], $big_endian ) : null,
			'date_time_original'    => $date,
			'generation_parameters' => $parameters,
		);
	}

	/**
	 * Whether a `UserComment` holds generation parameters. Its first 8 bytes
	 * name the character code: `UNICODE` is UTF-16, tried by its byte order
	 * mark, then in the file's byte order, then in the other; `ASCII`, `JIS`
	 * and undefined (NULs) are tested as they are, since the shapes looked
	 * for are ASCII (research §4.3).
	 *
	 * @param string $tiff       TIFF block.
	 * @param string $entry      12-byte entry.
	 * @param bool   $big_endian Byte order of the file.
	 *
	 * @throws UnreadableFile When the value lies outside the block.
	 */
	private static function user_comment( string $tiff, string $entry, bool $big_endian ): bool {
		$type = Bytes::u16( $entry, 2, $big_endian );
		if ( 7 !== $type && 2 !== $type && 1 !== $type ) {
			return false;
		}

		[ $value, $cut ] = self::head( $tiff, $entry, $big_endian, self::CODE_LENGTH );
		$code            = substr( $value, 0, self::CODE_LENGTH );
		$text            = (string) substr( $value, self::CODE_LENGTH );

		if ( self::CODE_UNICODE !== $code ) {
			return GenerationParameters::user_comment( rtrim( $text, "\x00" ), $cut );
		}

		$orders = array( $big_endian, ! $big_endian );
		$bom    = substr( $text, 0, 2 );
		if ( "\xFE\xFF" === $bom || "\xFF\xFE" === $bom ) {
			$orders = array( "\xFE\xFF" === $bom );
			$text   = (string) substr( $text, 2 );
		}

		foreach ( $orders as $order ) {
			if ( GenerationParameters::user_comment( self::utf16( $text, $order ), $cut ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * At most $extra + GenerationParameters::MAX_TEXT_LENGTH bytes of a value,
	 * and whether it was longer. The whole value must lie inside the block.
	 *
	 * @param string $tiff       TIFF block.
	 * @param string $entry      12-byte entry of a byte-sized type.
	 * @param bool   $big_endian Byte order.
	 * @param int    $extra      Header bytes before the text.
	 * @return array{string, bool}
	 *
	 * @throws UnreadableFile When the value lies outside the block.
	 */
	private static function head( string $tiff, string $entry, bool $big_endian, int $extra = 0 ): array {
		$count = Bytes::u32( $entry, 4, $big_endian );
		$max   = $extra + GenerationParameters::MAX_TEXT_LENGTH;

		if ( $count <= 4 ) {
			return array( substr( $entry, 8, $count ), false );
		}

		$offset = Bytes::u32( $entry, 8, $big_endian );
		if ( $offset > strlen( $tiff ) || $count > strlen( $tiff ) - $offset ) {
			throw new UnreadableFile( 'A length or offset points outside the metadata.' );
		}

		return array( substr( $tiff, $offset, min( $count, $max ) ), $count > $max );
	}

	/**
	 * UTF-16 text as UTF-8: trailing NULs and a last odd byte dropped, an
	 * unpaired surrogate replaced by U+FFFD. Written here because mbstring and
	 * iconv are not guaranteed on WordPress hosts.
	 *
	 * @param string $bytes      UTF-16 code units.
	 * @param bool   $big_endian Byte order of the units.
	 */
	private static function utf16( string $bytes, bool $big_endian ): string {
		$units = unpack( ( $big_endian ? 'n' : 'v' ) . '*', substr( $bytes, 0, strlen( $bytes ) & ~1 ) );
		$units = false === $units ? array() : array_values( $units );

		while ( array() !== $units && 0 === end( $units ) ) {
			array_pop( $units );
		}

		$text = '';
		for ( $i = 0, $n = count( $units ); $i < $n; $i++ ) {
			$unit = (int) $units[ $i ];
			if ( $unit >= 0xD800 && $unit <= 0xDBFF && $i + 1 < $n && $units[ $i + 1 ] >= 0xDC00 && $units[ $i + 1 ] <= 0xDFFF ) {
				$unit = 0x10000 + ( ( $unit - 0xD800 ) << 10 ) + ( (int) $units[ ++$i ] - 0xDC00 );
			} elseif ( $unit >= 0xD800 && $unit <= 0xDFFF ) {
				$unit = 0xFFFD;
			}
			$text .= self::utf8( $unit );
		}

		return $text;
	}

	/**
	 * One code point in UTF-8.
	 *
	 * @param int $code_point Code point, at most U+10FFFF.
	 */
	private static function utf8( int $code_point ): string {
		return match ( true ) {
			$code_point < 0x80    => chr( $code_point ),
			$code_point < 0x800   => chr( 0xC0 | $code_point >> 6 ) . chr( 0x80 | $code_point & 0x3F ),
			$code_point < 0x10000 => chr( 0xE0 | $code_point >> 12 ) . chr( 0x80 | $code_point >> 6 & 0x3F ) . chr( 0x80 | $code_point & 0x3F ),
			default               => chr( 0xF0 | $code_point >> 18 ) . chr( 0x80 | $code_point >> 12 & 0x3F ) . chr( 0x80 | $code_point >> 6 & 0x3F ) . chr( 0x80 | $code_point & 0x3F ),
		};
	}

	/**
	 * The 12-byte entries of the IFD at $offset, by tag.
	 *
	 * @param string $tiff       TIFF block.
	 * @param int    $offset     IFD offset.
	 * @param bool   $big_endian Byte order.
	 * @return array<int, string>
	 *
	 * @throws UnreadableFile When the IFD lies outside the block or is too long.
	 */
	private static function entries( string $tiff, int $offset, bool $big_endian ): array {
		$count = Bytes::u16( $tiff, $offset, $big_endian );
		if ( $count > self::MAX_ENTRIES ) {
			throw new UnreadableFile( 'An EXIF directory has too many entries.' );
		}

		$block   = Bytes::slice( $tiff, $offset + 2, 12 * $count );
		$entries = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$entry = substr( $block, 12 * $i, 12 );
			$entries[ Bytes::u16( $entry, 0, $big_endian ) ] = $entry;
		}

		return $entries;
	}

	/**
	 * An ASCII (or undefined-bytes) value, without its trailing NULs; null
	 * for any other type.
	 *
	 * @param string $tiff       TIFF block.
	 * @param string $entry      12-byte entry.
	 * @param bool   $big_endian Byte order.
	 *
	 * @throws UnreadableFile When the value lies outside the block.
	 */
	private static function ascii( string $tiff, string $entry, bool $big_endian ): ?string {
		$type  = Bytes::u16( $entry, 2, $big_endian );
		$count = Bytes::u32( $entry, 4, $big_endian );

		if ( 2 !== $type && 7 !== $type && 1 !== $type ) {
			return null;
		}

		$value = $count <= 4 ? substr( $entry, 8, $count ) : Bytes::slice( $tiff, Bytes::u32( $entry, 8, $big_endian ), $count );
		$value = trim( rtrim( $value, "\x00" ) );

		return '' === $value ? null : $value;
	}
}
