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
 * Reads Software (IFD0) and DateTimeOriginal (Exif IFD) from a TIFF block.
 * Only those two IFDs are visited, so a looping IFD chain cannot trap it.
 */
final class ExifParser {

	/**
	 * Most entries read from one IFD.
	 */
	private const MAX_ENTRIES = 1024;

	private const TAG_SOFTWARE           = 0x0131;
	private const TAG_EXIF_IFD           = 0x8769;
	private const TAG_DATE_TIME_ORIGINAL = 0x9003;

	/**
	 * Software and DateTimeOriginal, each null when absent.
	 *
	 * @param string $tiff TIFF block, with or without the "Exif\0\0" prefix (untrusted).
	 * @return array{software: ?string, date_time_original: ?string}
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

		if ( isset( $ifd0[ self::TAG_EXIF_IFD ] ) ) {
			$exif = self::entries( $tiff, Bytes::u32( $ifd0[ self::TAG_EXIF_IFD ], 8, $big_endian ), $big_endian );
			$date = isset( $exif[ self::TAG_DATE_TIME_ORIGINAL ] ) ? self::ascii( $tiff, $exif[ self::TAG_DATE_TIME_ORIGINAL ], $big_endian ) : null;
		}

		return array(
			'software'           => isset( $ifd0[ self::TAG_SOFTWARE ] ) ? self::ascii( $tiff, $ifd0[ self::TAG_SOFTWARE ], $big_endian ) : null,
			'date_time_original' => $date,
		);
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
