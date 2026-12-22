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
	 * Most image resources walked.
	 */
	private const MAX_RESOURCES = 4096;

	/**
	 * Most datasets read in one file, whatever blocks they are in.
	 */
	private const MAX_DATASETS = 4096;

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

		for ( $i = 0; $offset + 12 <= $length && $i < self::MAX_RESOURCES; $i++ ) {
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
	 * Originating Program values (2:65), each once, from all the IIM blocks of
	 * a file. A false length spoils only its own block and is returned as the
	 * damage; past MAX_DATASETS the whole container is damage and nothing is
	 * kept (ADR 0008).
	 *
	 * @param string[] $blocks IIM blocks (untrusted).
	 * @return array{programs: list<string>, damage: UnreadableFile|null}
	 *
	 * @throws UnreadableFile When the file has more than MAX_DATASETS datasets.
	 */
	public static function programs( array $blocks ): array {
		$programs = array();
		$damage   = null;
		$count    = 0;

		foreach ( $blocks as $iim ) {
			try {
				$values = self::block_programs( $iim, $count );
			} catch ( UnreadableFile $e ) {
				$damage ??= $e;
				continue;
			}

			if ( $count > self::MAX_DATASETS ) {
				throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
			}

			foreach ( $values as $value ) {
				$programs[ $value ] ??= $value;
			}
		}

		return array(
			'programs' => array_values( $programs ),
			'damage'   => $damage,
		);
	}

	/**
	 * The Originating Programs of one block that are not blank. The walk stops
	 * as soon as $count is past MAX_DATASETS.
	 *
	 * @param string $iim   IIM datasets (untrusted).
	 * @param int    $count Datasets of the file met so far, of any kind; updated.
	 * @return list<string>
	 *
	 * @throws UnreadableFile When a length is false.
	 */
	private static function block_programs( string $iim, int &$count ): array {
		$programs = array();
		$offset   = 0;
		$length   = strlen( $iim );

		while ( $offset + 5 <= $length && 0x1C === Bytes::u8( $iim, $offset ) ) {
			$size = Bytes::u16( $iim, $offset + 3 );
			if ( $size & 0x8000 ) {
				// Extended datasets hold large binary data, never a program name.
				break;
			}

			if ( ++$count > self::MAX_DATASETS ) {
				break;
			}

			$value = trim( Bytes::slice( $iim, $offset + 5, $size ) );
			if ( '' !== $value && 2 === Bytes::u8( $iim, $offset + 1 ) && 65 === Bytes::u8( $iim, $offset + 2 ) ) {
				$programs[] = $value;
			}

			$offset += 5 + $size;
		}

		return $programs;
	}
}
