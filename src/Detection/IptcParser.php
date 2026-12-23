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
 * Reads IPTC IIM from Photoshop image resources (JPEG APP13, or ImageMagick's
 * raw profiles in a PNG) or on its own (the same profiles): the
 * Originating Program (2:65) and the free text that may hold an AI mention.
 * IIM has no Digital Source Type, which exists only in XMP (research §3).
 */
final class IptcParser {

	/**
	 * Signature of the resources that may hold IPTC.
	 */
	private const SIGNATURE = '8BIM';

	/**
	 * Every signature a resource is walked with (ADR 0008).
	 */
	private const SIGNATURES = array( self::SIGNATURE, 'PHUT', 'DCSR', 'AgHg', 'MeSa' );

	/**
	 * Photoshop resource ID of IPTC-NAA data, under SIGNATURE only.
	 */
	private const RESOURCE_IPTC = 0x0404;

	/**
	 * First byte of every IIM dataset.
	 */
	private const DATASET_MARKER = "\x1C";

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
	 * Most image resources walked in one file.
	 */
	private const MAX_RESOURCES = 4096;

	/**
	 * Most datasets read in one file, whatever blocks they are in.
	 */
	private const MAX_DATASETS = 4096;

	/**
	 * The IIM blocks in Photoshop image resources. A resource past
	 * MAX_RESOURCES is damage and no block is kept, and so are 12 or more bytes
	 * left that are neither a resource nor all zero; fewer, or only zeros, are
	 * ignored (ADR 0008).
	 *
	 * @param string $resources Resource blocks, after the "Photoshop 3.0\0" header (untrusted).
	 * @param int    $count     Resources of the file met so far; updated.
	 * @return list<string>
	 *
	 * @throws UnreadableFile When a length is false, a signature is unknown or there are more than MAX_RESOURCES resources.
	 */
	public static function iim_blocks( string $resources, int &$count = 0 ): array {
		$blocks = array();
		$offset = 0;
		$length = strlen( $resources );

		while ( $offset + 12 <= $length ) {
			$signature = Bytes::slice( $resources, $offset, 4 );
			if ( ! in_array( $signature, self::SIGNATURES, true ) ) {
				if ( self::only_zeros( $resources, $offset ) ) {
					break;
				}
				throw new UnreadableFile( 'A length or offset points outside the metadata.' );
			}

			if ( ++$count > self::MAX_RESOURCES ) {
				throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
			}

			$id          = Bytes::u16( $resources, $offset + 4 );
			$name_length = Bytes::u8( $resources, $offset + 6 );
			$offset     += 6 + ( ( $name_length + 2 ) & ~1 );
			$size        = Bytes::u32be( $resources, $offset );
			$data        = Bytes::slice( $resources, $offset + 4, $size );
			$offset     += 4 + $size + ( $size % 2 );

			if ( self::SIGNATURE === $signature && self::RESOURCE_IPTC === $id ) {
				$blocks[] = $data;
			}
		}

		return $blocks;
	}

	/**
	 * The IIM blocks in the IPTC profiles ImageMagick keeps in PNG text: image
	 * resources when they start with a resource signature, one IIM block when
	 * they start with a dataset. An empty one, or one of only zeros, is ignored;
	 * any other start, or a false length or unknown signature in the resources,
	 * spoils only its own profile and is returned as the damage. Past
	 * MAX_RESOURCES, counted over all of them, no block is kept (ADR 0008).
	 *
	 * @param string[] $profiles Profiles (untrusted).
	 * @return array{blocks: list<string>, damage: UnreadableFile|null}
	 *
	 * @throws UnreadableFile When there are more than MAX_RESOURCES resources.
	 */
	public static function profile_blocks( array $profiles ): array {
		$blocks = array();
		$damage = null;
		$count  = 0;

		foreach ( $profiles as $profile ) {
			if ( str_starts_with( $profile, self::DATASET_MARKER ) ) {
				$blocks[] = $profile;
				continue;
			}

			if ( ! in_array( substr( $profile, 0, 4 ), self::SIGNATURES, true ) ) {
				if ( ! self::only_zeros( $profile, 0 ) ) {
					$damage ??= new UnreadableFile( 'A raw profile in the PNG is malformed or has a false length.' );
				}
				continue;
			}

			try {
				array_push( $blocks, ...self::iim_blocks( $profile, $count ) );
			} catch ( UnreadableFile $e ) {
				if ( $count > self::MAX_RESOURCES ) {
					throw $e;
				}
				$damage ??= $e;
			}
		}

		return array(
			'blocks' => $blocks,
			'damage' => $damage,
		);
	}

	/**
	 * Originating Program values, each once, and the free text with its field
	 * names, from all the IIM blocks of a file. A false length, or bytes that
	 * are neither a dataset nor padding, spoil only their own block and are
	 * returned as the damage; past MAX_DATASETS the whole container is damage
	 * and nothing is kept (ADR 0008).
	 *
	 * @param string[] $blocks IIM blocks (untrusted).
	 * @return array{programs: list<string>, free_text: list<array{string, string}>, damage: UnreadableFile|null}
	 *
	 * @throws UnreadableFile When the file has more than MAX_DATASETS datasets.
	 */
	public static function parse( array $blocks ): array {
		$programs = array();
		$texts    = array();
		$damage   = null;
		$count    = 0;

		foreach ( $blocks as $iim ) {
			try {
				$values = self::values( $iim, $count );
			} catch ( UnreadableFile $e ) {
				$damage ??= $e;
				continue;
			}

			if ( $count > self::MAX_DATASETS ) {
				throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
			}

			foreach ( $values as [ $dataset, $value ] ) {
				if ( self::PROGRAM === $dataset ) {
					$programs[ $value ] ??= $value;
				} else {
					$texts[] = array( self::FREE_TEXT[ $dataset ], $value );
				}
			}
		}

		return array(
			'programs'  => array_values( $programs ),
			'free_text' => $texts,
			'damage'    => $damage,
		);
	}

	/**
	 * The Originating Programs and free texts of one block that are not blank,
	 * with their dataset number. The walk stops as soon as $count is past
	 * MAX_DATASETS. 5 or more bytes left that are neither a dataset nor all zero
	 * are damage; fewer, or only zeros, are ignored (ADR 0008).
	 *
	 * @param string $iim   IIM datasets (untrusted).
	 * @param int    $count Datasets of the file met so far, of any kind; updated.
	 * @return list<array{int, string}>
	 *
	 * @throws UnreadableFile When a length is false or a dataset does not start with its marker.
	 */
	private static function values( string $iim, int &$count ): array {
		$values = array();
		$offset = 0;
		$length = strlen( $iim );

		while ( $offset + 5 <= $length ) {
			if ( self::DATASET_MARKER !== $iim[ $offset ] ) {
				if ( self::only_zeros( $iim, $offset ) ) {
					break;
				}
				throw new UnreadableFile( 'A length or offset points outside the metadata.' );
			}

			$size = Bytes::u16( $iim, $offset + 3 );
			if ( $size & 0x8000 ) {
				// Extended datasets hold large binary data, never a name or a caption.
				break;
			}

			if ( ++$count > self::MAX_DATASETS ) {
				break;
			}

			$value   = trim( Bytes::slice( $iim, $offset + 5, $size ) );
			$dataset = 2 === Bytes::u8( $iim, $offset + 1 ) ? Bytes::u8( $iim, $offset + 2 ) : 0;
			if ( '' !== $value && ( self::PROGRAM === $dataset || isset( self::FREE_TEXT[ $dataset ] ) ) ) {
				$values[] = array( $dataset, $value );
			}

			$offset += 5 + $size;
		}

		return $values;
	}

	/**
	 * Whether every byte from $offset to the end is zero, or none is left.
	 *
	 * @param string $data   Bytes (untrusted).
	 * @param int    $offset Where to start, within them.
	 */
	private static function only_zeros( string $data, int $offset ): bool {
		return strspn( $data, "\x00", $offset ) === strlen( $data ) - $offset;
	}
}
