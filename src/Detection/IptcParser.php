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
 * Reads IPTC IIM from Photoshop image resources (JPEG APP13): the
 * Originating Program (2:65) and the free text that may hold an AI mention.
 * IIM has no Digital Source Type, which exists only in XMP (research §3).
 */
final class IptcParser {

	/**
	 * Photoshop resource ID of IPTC-NAA data.
	 */
	private const RESOURCE_IPTC = 0x0404;

	/**
	 * Dataset of the Originating Program, in record 2.
	 */
	private const PROGRAM = 65;

	/**
	 * Free-text datasets of record 2, by number (ADR 0016).
	 */
	private const FREE_TEXT = array(
		5   => 'ObjectName',
		40  => 'SpecialInstructions',
		105 => 'Headline',
		110 => 'Credit',
		120 => 'Caption',
	);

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
	 * Originating Program values, and the free text with its field names.
	 *
	 * @param string $iim IIM datasets (untrusted).
	 * @return array{programs: list<string>, free_text: list<array{string, string}>}
	 *
	 * @throws UnreadableFile When a length is false.
	 */
	public static function parse( string $iim ): array {
		$programs = array();
		$texts    = array();
		$offset   = 0;
		$length   = strlen( $iim );

		for ( $i = 0; $offset + 5 <= $length && $i < self::MAX_RECORDS; $i++ ) {
			if ( 0x1C !== Bytes::u8( $iim, $offset ) ) {
				break;
			}

			$size = Bytes::u16( $iim, $offset + 3 );
			if ( $size & 0x8000 ) {
				// Extended datasets hold large binary data, never a name or a caption.
				break;
			}

			$value   = trim( Bytes::slice( $iim, $offset + 5, $size ) );
			$dataset = 2 === Bytes::u8( $iim, $offset + 1 ) ? Bytes::u8( $iim, $offset + 2 ) : 0;
			if ( '' !== $value && self::PROGRAM === $dataset ) {
				$programs[] = $value;
			} elseif ( '' !== $value && isset( self::FREE_TEXT[ $dataset ] ) ) {
				$texts[] = array( self::FREE_TEXT[ $dataset ], $value );
			}

			$offset += 5 + $size;
		}

		return array(
			'programs'  => $programs,
			'free_text' => $texts,
		);
	}
}
