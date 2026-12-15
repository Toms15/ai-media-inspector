<?php
/**
 * WebP container reader.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the RIFF chunks of a WebP file, reading only `EXIF`, `XMP ` and
 * `C2PA`. It relies on no VP8X flag: chunks are found by walking.
 */
final class WebpReader implements ContainerReader {

	/**
	 * Most chunks walked.
	 */
	private const MAX_CHUNKS = 16384;

	/**
	 * {@inheritDoc}
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void {
		$riff_size = Bytes::u32( $file->read( 4, 4 ), 0, false );
		if ( $riff_size < 4 || $riff_size > $file->size() - 8 ) {
			throw new UnreadableFile( 'The WebP file has a false length.' );
		}

		$end    = 8 + $riff_size;
		$offset = 12;

		for ( $i = 0; $i < self::MAX_CHUNKS && $offset + 8 <= $end; $i++ ) {
			$header = $file->read( $offset, 8 );
			$fourcc = substr( $header, 0, 4 );
			$size   = Bytes::u32( $header, 4, false );

			if ( $size > $end - $offset - 8 ) {
				throw new UnreadableFile( 'A WebP chunk has a false length.' );
			}

			if ( 'EXIF' === $fourcc ) {
				$payloads->exif[] = $payloads->admit( $file->read( $offset + 8, $size ) );
			} elseif ( 'XMP ' === $fourcc ) {
				$payloads->xmp[] = $payloads->admit( $file->read( $offset + 8, $size ) );
			} elseif ( 'C2PA' === $fourcc ) {
				$payloads->c2pa_found = true;
				if ( $size > JumbfStore::MAX_STORE_LENGTH ) {
					throw new UnreadableFile( 'The C2PA manifest store is larger than the analysis limit.' );
				}
				$payloads->c2pa[] = $payloads->admit( $file->read( $offset + 8, $size ) );
			}

			$offset += 8 + $size + ( $size % 2 );
		}

		// Fewer than 8 bytes left is padding; more means the cap stopped the walk.
		if ( $offset + 8 <= $end ) {
			throw new UnreadableFile( 'The WebP file has too many chunks.' );
		}
	}
}
