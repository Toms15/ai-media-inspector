<?php
/**
 * Format sniffing by magic bytes.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the image format from the file's leading bytes, never from its name.
 */
final class FormatSniffer {

	/**
	 * Longest `ftyp` box read, in bytes; real ones hold a handful of brands.
	 */
	private const MAX_FTYP_LENGTH = 1024;

	private const AVIF_BRANDS = array( 'avif', 'avis' );

	private const HEIF_BRANDS = array( 'heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'hevm', 'hevs', 'heif', 'mif1', 'msf1' );

	/**
	 * The format of the file, or null when it is not one the detector reads.
	 *
	 * @param BoundedReader $file File to sniff.
	 *
	 * @throws UnreadableFile When the file cannot be read.
	 */
	public static function sniff( BoundedReader $file ): ?ImageFormat {
		$head = $file->read( 0, min( 12, $file->size() ) );

		if ( str_starts_with( $head, "\xFF\xD8\xFF" ) ) {
			return ImageFormat::Jpeg;
		}

		if ( str_starts_with( $head, "\x89PNG\r\n\x1A\n" ) ) {
			return ImageFormat::Png;
		}

		if ( 12 === strlen( $head ) && str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			return ImageFormat::Webp;
		}

		if ( 12 === strlen( $head ) && 'ftyp' === substr( $head, 4, 4 ) ) {
			return self::isobmff( $file, Bytes::u32be( $head, 0 ) );
		}

		return null;
	}

	/**
	 * AVIF or HEIF by the brands of the `ftyp` box, AVIF first: AVIF files
	 * also list the generic HEIF brand `mif1`.
	 *
	 * @param BoundedReader $file File to sniff.
	 * @param int           $size Declared `ftyp` box size.
	 *
	 * @throws UnreadableFile When the file cannot be read.
	 */
	private static function isobmff( BoundedReader $file, int $size ): ?ImageFormat {
		if ( $size < 16 || $size > self::MAX_FTYP_LENGTH || $size > $file->size() ) {
			return null;
		}

		$box    = $file->read( 0, $size );
		$brands = array( substr( $box, 8, 4 ) );
		for ( $offset = 16; $offset + 4 <= $size; $offset += 4 ) {
			$brands[] = substr( $box, $offset, 4 );
		}

		if ( array_intersect( $brands, self::AVIF_BRANDS ) ) {
			return ImageFormat::Avif;
		}

		return array_intersect( $brands, self::HEIF_BRANDS ) ? ImageFormat::Heif : null;
	}
}
