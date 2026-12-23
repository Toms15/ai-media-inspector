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
 * `C2PA`. It relies on no VP8X flag: chunks are found by walking. A chunk
 * over a cap spoils only itself and the walk goes on; only a false length or
 * too many chunks stop it (ADR 0008).
 */
final class WebpReader implements ContainerReader {

	/**
	 * Most chunks walked. Marker writing refuses a file that would pass it.
	 */
	public const MAX_CHUNKS = 16384;

	/**
	 * Whether a C2PA chunk was refused: any other is then not the only store.
	 *
	 * @var bool
	 */
	private bool $store_refused = false;

	/**
	 * Message of the first damage met, whether or not it stopped the walk.
	 *
	 * @var string|null
	 */
	private ?string $damage = null;

	/**
	 * {@inheritDoc}
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void {
		$this->store_refused = false;
		$this->damage        = null;

		try {
			$this->walk( $file, $payloads );
		} catch ( UnreadableFile $e ) {
			$this->damage ??= $e->getMessage();
		}

		if ( $this->store_refused ) {
			$payloads->c2pa = array(); // Several stores: none counts (C2PA §14.5.2.1), even if only one was kept.
		}

		if ( null !== $this->damage ) {
			throw new UnreadableFile( $this->damage ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- One of this plugin's own messages; escaped where it is shown.
		}
	}

	/**
	 * Walks the chunks to the end of the RIFF. A chunk over a cap does not
	 * stop it.
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the RIFF or a chunk has a false length, or there are too many chunks.
	 */
	private function walk( BoundedReader $file, MetadataPayloads $payloads ): void {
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

			try {
				$this->chunk( $file, $fourcc, $offset + 8, $size, $payloads );
			} catch ( UnreadableFile $e ) {
				$this->damage ??= $e->getMessage(); // Only this chunk is lost: the walk goes on.
			}

			$offset += 8 + $size + ( $size % 2 );
		}

		// Fewer than 8 bytes left is padding; more means the cap stopped the walk.
		if ( $offset + 8 <= $end ) {
			throw new UnreadableFile( 'The WebP file has too many chunks.' );
		}
	}

	/**
	 * Files one chunk, if it holds metadata. Its size is checked against the
	 * caps before it is read.
	 *
	 * @param BoundedReader    $file     File.
	 * @param string           $fourcc   Chunk identifier.
	 * @param int              $start    Chunk data start.
	 * @param int              $size     Chunk data length, already checked against the RIFF.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the chunk is over a cap.
	 */
	private function chunk( BoundedReader $file, string $fourcc, int $start, int $size, MetadataPayloads $payloads ): void {
		$data = static function () use ( $file, $start, $size, $payloads ): string {
			$payloads->check_room( $size );
			return $payloads->admit( $file->read( $start, $size ) );
		};

		if ( 'EXIF' === $fourcc ) {
			$payloads->exif[] = $data();
		} elseif ( 'XMP ' === $fourcc ) {
			$payloads->xmp[] = $data();
		} elseif ( 'C2PA' === $fourcc ) {
			$payloads->c2pa_found = true;
			try {
				if ( $size > JumbfStore::MAX_STORE_LENGTH ) {
					throw new UnreadableFile( 'The C2PA manifest store is larger than the analysis limit.' );
				}
				$payloads->c2pa[] = $data();
			} catch ( UnreadableFile $e ) {
				$this->store_refused = true;
				throw $e;
			}
		}
	}
}
