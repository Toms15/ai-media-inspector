<?php
/**
 * PNG container reader.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Walks PNG chunks to IEND. For `tEXt`, `zTXt` and `iTXt` it reads the keyword
 * first, and the body only for the keywords the detector uses: XMP and
 * `Software` in full (CRC checked), generation parameters only their head.
 * `eXIf` and `caBX` (C2PA) are read in full, CRC checked; every other chunk,
 * image data included, is skipped by its length without being read.
 */
final class PngReader implements ContainerReader {

	/**
	 * Most chunks walked; large images split IDAT into many chunks.
	 */
	private const MAX_CHUNKS = 100000;

	/**
	 * Largest chunk length the PNG specification allows.
	 */
	private const MAX_CHUNK_LENGTH = 0x7FFFFFFF;

	/**
	 * Largest `Software` text, compressed or decompressed, in bytes.
	 */
	public const MAX_TEXT_LENGTH = 64 * 1024;

	/**
	 * Largest `eXIf` chunk read, in bytes.
	 */
	private const MAX_EXIF_LENGTH = 1024 * 1024;

	/**
	 * Bytes read to find a keyword: at most 79 characters and its NUL.
	 */
	private const KEYWORD_PROBE = 80;

	/**
	 * Bytes of generation parameters inflated to recognise them: never the
	 * whole prompt.
	 */
	private const PARAMETERS_HEAD = 64;

	/**
	 * Raw bytes read from a generation-parameters chunk, enough to inflate
	 * PARAMETERS_HEAD bytes.
	 */
	private const PARAMETERS_PROBE = 1024;

	private const XMP_KEYWORD = 'XML:com.adobe.xmp';

	/**
	 * {@inheritDoc}
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void {
		$offset = 8;

		for ( $i = 0; $i < self::MAX_CHUNKS; $i++ ) {
			$header = $file->read( $offset, 8 );
			$length = Bytes::u32be( $header, 0 );
			$type   = substr( $header, 4, 4 );

			if ( $length > self::MAX_CHUNK_LENGTH || $length > $file->size() - $offset - 12 ) {
				throw new UnreadableFile( 'A PNG chunk has a false length.' );
			}

			if ( 'IEND' === $type ) {
				return;
			}

			if ( 'eXIf' === $type ) {
				$data = $this->checked_body( $file, $offset, $type, $length, self::MAX_EXIF_LENGTH );
				if ( null !== $data ) {
					$payloads->exif[] = $payloads->admit( $data );
				}
			} elseif ( 'caBX' === $type ) {
				$payloads->c2pa_found = true;
				$data                 = $this->checked_body( $file, $offset, $type, $length, JumbfStore::MAX_STORE_LENGTH );
				if ( null !== $data ) {
					$payloads->c2pa[] = $payloads->admit( $data );
				}
			} elseif ( in_array( $type, array( 'tEXt', 'zTXt', 'iTXt' ), true ) ) {
				$this->text( $file, $offset, $type, $length, $payloads );
			}

			$offset += 12 + $length;
		}

		throw new UnreadableFile( 'The PNG file has too many chunks.' );
	}

	/**
	 * Files one text chunk, reading its body only when its keyword is used.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $offset   Chunk start.
	 * @param string           $type     Chunk type.
	 * @param int              $length   Chunk data length.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the chunk is corrupt or over a cap.
	 */
	private function text( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads ): void {
		$probe = $file->read( $offset + 8, min( self::KEYWORD_PROBE, $length ) );
		$nul   = strpos( $probe, "\x00" );
		if ( false === $nul ) {
			return; // No keyword terminator: not a valid text chunk, skip it.
		}

		$keyword = substr( $probe, 0, $nul );

		if ( GenerationParameters::is_keyword( $keyword ) ) {
			// Only the head, and no CRC: the body is never read in full.
			[ $text, $compressed ] = self::text_body( $type, $file->read( $offset + 8, min( $length, $nul + self::PARAMETERS_PROBE ) ) );
			$head                  = $compressed ? Inflater::inflate( $text, self::PARAMETERS_HEAD )[0] : substr( $text, 0, self::PARAMETERS_HEAD );
			if ( GenerationParameters::recognise( $keyword, $head ) ) {
				$payloads->generation_parameters[] = $keyword;
			}
			return;
		}

		$max = match ( $keyword ) {
			self::XMP_KEYWORD => XmpParser::MAX_XMP_LENGTH,
			'Software'        => self::MAX_TEXT_LENGTH,
			default           => null,
		};
		if ( null === $max ) {
			return;
		}

		$data = $this->checked_body( $file, $offset, $type, $length, $max + self::KEYWORD_PROBE );
		if ( null === $data ) {
			return;
		}

		[ $text, $compressed ] = self::text_body( $type, $data );
		$text                  = self::whole( $text, $compressed, $max );

		if ( self::XMP_KEYWORD === $keyword ) {
			$payloads->xmp[] = $payloads->admit( $text );
		} else {
			$payloads->png_software[] = $payloads->admit( $text );
		}
	}

	/**
	 * The chunk data, or null when its CRC is wrong (a damaged ancillary
	 * chunk is ignored, as decoders do). Over $max it is refused.
	 *
	 * @param BoundedReader $file   File.
	 * @param int           $offset Chunk start.
	 * @param string        $type   Chunk type.
	 * @param int           $length Chunk data length.
	 * @param int           $max    Largest length accepted.
	 *
	 * @throws UnreadableFile When the chunk is over $max or cannot be read.
	 */
	private function checked_body( BoundedReader $file, int $offset, string $type, int $length, int $max ): ?string {
		if ( $length > $max ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}

		$data = $file->read( $offset + 8, $length );
		$crc  = $file->read( $offset + 8 + $length, 4 );

		// Hashed in two pieces so the data is never copied.
		$context = hash_init( 'crc32b' );
		hash_update( $context, $type );
		hash_update( $context, $data );

		return hash_final( $context, true ) === $crc ? $data : null;
	}

	/**
	 * The text after the keyword and the header fields of its chunk type,
	 * and whether it is zlib data.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data (or its start).
	 * @return array{string, bool}
	 *
	 * @throws UnreadableFile When a header field is missing.
	 */
	private static function text_body( string $type, string $data ): array {
		[ , $position ] = Bytes::cstring( $data, 0 );
		$compressed     = false;

		if ( 'zTXt' === $type ) {
			$compressed = true;
			++$position; // Compression method.
		} elseif ( 'iTXt' === $type ) {
			$compressed     = 1 === Bytes::u8( $data, $position );
			[ , $position ] = Bytes::cstring( $data, $position + 2 ); // Language tag.
			[ , $position ] = Bytes::cstring( $data, $position ); // Translated keyword.
		}

		return array( Bytes::slice( $data, $position, strlen( $data ) - $position ), $compressed );
	}

	/**
	 * The whole text, inflated if needed. Over $max, or a compressed stream
	 * that stops before its end, is refused.
	 *
	 * @param string $text       Raw text.
	 * @param bool   $compressed Whether it is zlib data.
	 * @param int    $max        Cap in bytes.
	 *
	 * @throws UnreadableFile When the text is over the cap, truncated or corrupt.
	 */
	private static function whole( string $text, bool $compressed, int $max ): string {
		if ( ! $compressed ) {
			if ( strlen( $text ) > $max ) {
				throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
			}
			return $text;
		}

		[ $text, $cut, $ended ] = Inflater::inflate( $text, $max );

		if ( $cut ) {
			throw new UnreadableFile( 'Compressed metadata is larger than the decompression limit.' );
		}

		if ( ! $ended ) {
			throw new UnreadableFile( 'Compressed metadata is truncated.' );
		}

		return $text;
	}
}
