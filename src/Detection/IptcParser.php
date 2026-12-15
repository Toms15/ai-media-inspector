<?php
/**
 * IPTC IIM parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Reads IPTC IIM from Photoshop image resources (JPEG APP13). Only the
 * Originating Program (2:65) is used: IIM has no Digital Source Type, which
 * exists only in XMP (research §3).
 */
final class IptcParser {

	/**
	 * Photoshop resource ID of IPTC-NAA data.
	 */
	private const RESOURCE_IPTC = 0x0404;

	/**
	 * Most resources or datasets walked.
	 */
	private const MAX_RECORDS = 4096;

	/**
	 * The IIM blocks in Photoshop image resources.
	 *
	 * @param string $resources Resource blocks, after the "Photoshop 3.0\0" header (untrusted).
	 * @return list<string>
	 *
	 * @throws UnreadableFile When a length is false.
	 */
	public static function iim_blocks( string $resources ): array {
		$blocks = array();
		$offset = 0;
		$length = strlen( $resources );

		for ( $i = 0; $offset + 12 <= $length && $i < self::MAX_RECORDS; $i++ ) {
			if ( '8BIM' !== Bytes::slice( $resources, $offset, 4 ) ) {
				break;
			}

			$id          = Bytes::u16( $resources, $offset + 4 );
			$name_length = Bytes::u8( $resources, $offset + 6 );
			$offset     += 6 + ( ( $name_length + 2 ) & ~1 );
			$size        = Bytes::u32be( $resources, $offset );
			$data        = Bytes::slice( $resources, $offset + 4, $size );
			$offset     += 4 + $size + ( $size % 2 );

			if ( self::RESOURCE_IPTC === $id ) {
				$blocks[] = $data;
			}
		}

		return $blocks;
	}

	/**
	 * Originating Program values (2:65).
	 *
	 * @param string $iim IIM datasets (untrusted).
	 * @return list<string>
	 *
	 * @throws UnreadableFile When a length is false.
	 */
	public static function programs( string $iim ): array {
		$programs = array();
		$offset   = 0;
		$length   = strlen( $iim );

		for ( $i = 0; $offset + 5 <= $length && $i < self::MAX_RECORDS; $i++ ) {
			if ( 0x1C !== Bytes::u8( $iim, $offset ) ) {
				break;
			}

			$size = Bytes::u16( $iim, $offset + 3 );
			if ( $size & 0x8000 ) {
				// Extended datasets hold large binary data, never a program name.
				break;
			}

			$value = Bytes::slice( $iim, $offset + 5, $size );
			if ( 2 === Bytes::u8( $iim, $offset + 1 ) && 65 === Bytes::u8( $iim, $offset + 2 ) && '' !== trim( $value ) ) {
				$programs[] = trim( $value );
			}

			$offset += 5 + $size;
		}

		return $programs;
	}
}
