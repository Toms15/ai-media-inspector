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
 * Walks PNG chunks to IEND, reading only `tEXt`, `zTXt`, `iTXt` and `eXIf`
 * data; every other chunk (image data included) is skipped by its length.
 * Text is decompressed only for the keywords the detector uses, under a cap.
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
	 * Largest decompressed `Software` text, in bytes.
	 */
	public const MAX_TEXT_LENGTH = 64 * 1024;

	/**
	 * Bytes of generation parameters inflated to recognise them: never the
	 * whole prompt.
	 */
	private const PARAMETERS_HEAD = 64;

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

			if ( in_array( $type, array( 'tEXt', 'zTXt', 'iTXt', 'eXIf' ), true ) ) {
				$data = $file->read( $offset + 8, $length );
				$crc  = Bytes::u32be( $file->read( $offset + 8 + $length, 4 ), 0 );

				// A chunk with a bad CRC is damaged: ignore it, as decoders do.
				if ( crc32( $type . $data ) === $crc ) {
					$this->chunk( $type, $data, $payloads );
				}
			}

			$offset += 12 + $length;
		}

		throw new UnreadableFile( 'The PNG file has too many chunks.' );
	}

	/**
	 * Files one text or EXIF chunk.
	 *
	 * @param string           $type     Chunk type.
	 * @param string           $data     Chunk data.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the chunk is corrupt or over a cap.
	 */
	private function chunk( string $type, string $data, MetadataPayloads $payloads ): void {
		if ( 'eXIf' === $type ) {
			$payloads->exif[] = $payloads->admit( $data );
			return;
		}

		[ $keyword, $position ] = Bytes::cstring( $data, 0 );
		$compressed             = false;

		if ( 'zTXt' === $type ) {
			$compressed = true;
			++$position; // Compression method.
		} elseif ( 'iTXt' === $type ) {
			$compressed     = 1 === Bytes::u8( $data, $position );
			[ , $position ] = Bytes::cstring( $data, $position + 2 ); // Language tag.
			[ , $position ] = Bytes::cstring( $data, $position ); // Translated keyword.
		}

		$text = Bytes::slice( $data, $position, strlen( $data ) - $position );

		if ( self::XMP_KEYWORD === $keyword ) {
			$payloads->xmp[] = $payloads->admit( self::whole( $text, $compressed, XmpParser::MAX_XMP_LENGTH ) );
		} elseif ( 'Software' === $keyword ) {
			$payloads->png_software[] = $payloads->admit( self::whole( $text, $compressed, self::MAX_TEXT_LENGTH ) );
		} elseif ( GenerationParameters::is_keyword( $keyword ) ) {
			$head = $compressed ? Inflater::inflate( $text, self::PARAMETERS_HEAD )[0] : substr( $text, 0, self::PARAMETERS_HEAD );
			if ( GenerationParameters::recognise( $keyword, $head ) ) {
				$payloads->generation_parameters[] = $keyword;
			}
		}
	}

	/**
	 * The whole text, inflated if needed; over $max it is refused.
	 *
	 * @param string $text       Raw text.
	 * @param bool   $compressed Whether it is zlib data.
	 * @param int    $max        Cap in bytes.
	 *
	 * @throws UnreadableFile When the text is over the cap or corrupt.
	 */
	private static function whole( string $text, bool $compressed, int $max ): string {
		if ( $compressed ) {
			[ $text, $cut ] = Inflater::inflate( $text, $max );
		} else {
			$cut = strlen( $text ) > $max;
		}

		if ( $cut ) {
			throw new UnreadableFile( 'Compressed metadata is larger than the decompression limit.' );
		}

		return $text;
	}
}
