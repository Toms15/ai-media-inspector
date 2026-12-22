<?php
/**
 * EXIF (TIFF) parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\AigcLabel;
use AiMediaInspector\Domain\Container;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Software (IFD0) and DateTimeOriginal (Exif IFD) from a TIFF block,
 * and tells which fields hold generation parameters: `UserComment` (Exif
 * IFD) and the IFD0 tags ComfyUI writes its JSON into. `UserComment` may hold
 * an AIGC label instead. Only those two IFDs
 * are visited, so a looping IFD chain cannot trap it. Text is read up to
 * GenerationParameters::MAX_TEXT_LENGTH and never returned: the one that
 * holds neither generation parameters nor a label is searched for AI mentions (ADR 0016).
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
	 * Free-text tags of IFD0: name, and whether the value is UTF-16LE, as
	 * Windows writes its own (XP) tags.
	 */
	private const FREE_TEXT_TAGS = array(
		0x010E => array( 'ImageDescription', false ),
		0x010D => array( 'DocumentName', false ),
		0x9C9B => array( 'XPTitle', true ),
		0x9C9C => array( 'XPComment', true ),
		0x9C9F => array( 'XPSubject', true ),
	);

	/**
	 * Types whose values are read as text: BYTE, ASCII, UNDEFINED and the
	 * UTF-8 of EXIF 3.0.
	 */
	private const TEXT_TYPES = array( 1, 2, 7, 129 );

	/**
	 * Character codes of `UserComment`: its first 8 bytes.
	 */
	private const CODE_UNICODE = "UNICODE\x00";
	private const CODES        = array( self::CODE_UNICODE, "ASCII\x00\x00\x00", "JIS\x00\x00\x00\x00\x00", "\x00\x00\x00\x00\x00\x00\x00\x00" );
	private const CODE_LENGTH  = 8;

	/**
	 * Software and DateTimeOriginal, each null when absent, and the names of
	 * the fields holding generation parameters, and what an AIGC label in
	 * `UserComment` says, or null. The other free text goes to
	 * $search, last, so that a block given up as damaged leaves nothing there.
	 *
	 * @param string        $tiff   TIFF block, with or without the "Exif\0\0" prefix (untrusted).
	 * @param MentionSearch $search The file's search for AI mentions.
	 * @return array{software: ?string, date_time_original: ?string, generation_parameters: list<string>, aigc_label: ?AigcLabel}
	 *
	 * @throws UnreadableFile When a length or offset is false.
	 */
	public static function parse( string $tiff, MentionSearch $search ): array {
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
		$comment    = null;
		$candidates = array();
		$label      = null;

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

			$comment = $exif[ self::TAG_USER_COMMENT ] ?? null;
			if ( null !== $comment && self::is_text( $comment, $big_endian ) ) {
				[ $candidates, $cut ] = self::user_comment( $tiff, $comment, $big_endian );
				if ( array_filter( $candidates, static fn( string $text ): bool => GenerationParameters::user_comment( $text, $cut ) ) ) {
					$parameters[] = 'UserComment';
				}
				foreach ( $candidates as $text ) {
					$label ??= AigcParser::user_comment( $text, $cut );
				}
			}
		}

		$software = isset( $ifd0[ self::TAG_SOFTWARE ] ) ? self::ascii( $tiff, $ifd0[ self::TAG_SOFTWARE ], $big_endian ) : null;

		if ( null !== $comment && null === $label && ! in_array( 'UserComment', $parameters, true ) ) {
			if ( ! self::is_text( $comment, $big_endian ) ) {
				$search->skip( Container::Exif, 'UserComment' );
			} elseif ( $search->admit( Container::Exif, 'UserComment', min( Bytes::u32( $comment, 4, $big_endian ), GenerationParameters::MAX_TEXT_LENGTH ) ) ) {
				foreach ( $candidates as $text ) {
					$search->search( Container::Exif, 'UserComment', $text );
				}
			}
		}

		foreach ( self::FREE_TEXT_TAGS as $tag => [ $name, $utf16 ] ) {
			if ( ! isset( $ifd0[ $tag ] ) || in_array( $name, $parameters, true ) ) {
				continue;
			}

			try {
				$text = self::is_text( $ifd0[ $tag ], $big_endian ) ? self::head( $tiff, $ifd0[ $tag ], $big_endian )[0] : null;
			} catch ( UnreadableFile ) {
				// A false offset in a tag read only for the weakest Marker must not hide the stronger ones (ADR 0016).
				$text = null;
			}

			if ( null === $text ) {
				$search->skip( Container::Exif, $name );
			} elseif ( $search->admit( Container::Exif, $name, strlen( $text ) ) ) {
				$search->search( Container::Exif, $name, $utf16 ? self::utf16( $text, false ) : rtrim( $text, "\x00" ) );
			}
		}

		return array(
			'software'              => $software,
			'date_time_original'    => $date,
			'generation_parameters' => $parameters,
			'aigc_label'            => $label,
		);
	}

	/**
	 * Whether an entry is of a type read as text.
	 *
	 * @param string $entry      12-byte entry.
	 * @param bool   $big_endian Byte order of the file.
	 */
	private static function is_text( string $entry, bool $big_endian ): bool {
		return in_array( Bytes::u16( $entry, 2, $big_endian ), self::TEXT_TYPES, true );
	}

	/**
	 * The text of a `UserComment`, one per way of reading it, and whether it
	 * was cut at the cap. Its first 8 bytes name the character code:
	 * `UNICODE` is UTF-16, read by its byte order mark, or else in the file's
	 * byte order and in the other; `ASCII`, `JIS` and undefined (NULs) are
	 * read as they are, since what is looked for is mostly ASCII (research
	 * §4.3). Some tools leave the code out: any other start is text too.
	 *
	 * @param string $tiff       TIFF block.
	 * @param string $entry      12-byte entry.
	 * @param bool   $big_endian Byte order of the file.
	 * @return array{list<string>, bool}
	 *
	 * @throws UnreadableFile When the value lies outside the block.
	 */
	private static function user_comment( string $tiff, string $entry, bool $big_endian ): array {
		[ $value, $cut ] = self::head( $tiff, $entry, $big_endian, self::CODE_LENGTH );
		$code            = substr( $value, 0, self::CODE_LENGTH );
		$text            = (string) substr( $value, self::CODE_LENGTH );

		if ( self::CODE_UNICODE !== $code ) {
			$text = in_array( $code, self::CODES, true ) ? $text : $value;

			return array( array( rtrim( $text, "\x00" ) ), $cut );
		}

		$orders = array( $big_endian, ! $big_endian );
		$bom    = substr( $text, 0, 2 );
		if ( "\xFE\xFF" === $bom || "\xFF\xFE" === $bom ) {
			$orders = array( "\xFE\xFF" === $bom );
			$text   = (string) substr( $text, 2 );
		}

		return array( array_map( static fn( bool $order ): string => self::utf16( $text, $order ), $orders ), $cut );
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
