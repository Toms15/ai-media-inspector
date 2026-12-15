<?php
/**
 * JPEG container reader.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Walks JPEG marker segments up to the first scan, reading only APP1 (EXIF,
 * XMP, Extended XMP) and APP13 (IPTC) payloads; every other segment is
 * skipped by its length without being read.
 */
final class JpegReader implements ContainerReader {

	/**
	 * Most marker segments walked before the scan.
	 */
	private const MAX_SEGMENTS = 1024;

	private const APP1  = 0xE1;
	private const APP13 = 0xED;
	private const SOS   = 0xDA;
	private const EOI   = 0xD9;

	private const EXIF_HEADER     = "Exif\x00\x00";
	private const XMP_HEADER      = "http://ns.adobe.com/xap/1.0/\x00";
	private const EXTENDED_HEADER = "http://ns.adobe.com/xmp/extension/\x00";
	private const IPTC_HEADER     = "Photoshop 3.0\x00";

	/**
	 * Extended XMP chunks by GUID, then by offset.
	 *
	 * @var array<string, array{length: int, chunks: array<int, string>}>
	 */
	private array $extended = array();

	/**
	 * {@inheritDoc}
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void {
		$this->extended = array();
		$offset         = 2;

		for ( $i = 0; $i < self::MAX_SEGMENTS; $i++ ) {
			$marker = $this->next_marker( $file, $offset );
			$offset = $marker['offset'];

			if ( self::SOS === $marker['type'] || self::EOI === $marker['type'] ) {
				$this->assemble_extended( $payloads );
				return;
			}

			if ( ( $marker['type'] >= 0xD0 && $marker['type'] <= 0xD7 ) || 0x01 === $marker['type'] ) {
				continue; // Standalone markers carry no length.
			}

			$length = Bytes::u16( $file->read( $offset, 2 ), 0 );
			if ( $length < 2 ) {
				throw new UnreadableFile( 'A JPEG segment has a false length.' );
			}

			if ( self::APP1 === $marker['type'] || self::APP13 === $marker['type'] ) {
				$this->segment( $marker['type'], $file->read( $offset + 2, $length - 2 ), $payloads );
			} elseif ( $length - 2 > $file->size() - $offset - 2 ) {
				throw new UnreadableFile( 'A JPEG segment runs past the end of the file.' );
			}

			$offset += $length;
		}

		throw new UnreadableFile( 'The JPEG file has too many segments.' );
	}

	/**
	 * The marker at $offset (fill bytes skipped) and the offset after it.
	 *
	 * @param BoundedReader $file   File.
	 * @param int           $offset Where the marker should start.
	 * @return array{type: int, offset: int}
	 *
	 * @throws UnreadableFile When no marker is there.
	 */
	private function next_marker( BoundedReader $file, int $offset ): array {
		if ( "\xFF" !== $file->read( $offset, 1 ) ) {
			throw new UnreadableFile( 'The JPEG structure is corrupt.' );
		}

		for ( $fill = 0; $fill < 64; $fill++ ) {
			$type = Bytes::u8( $file->read( ++$offset, 1 ), 0 );
			if ( 0xFF !== $type ) {
				return array(
					'type'   => $type,
					'offset' => $offset + 1,
				);
			}
		}

		throw new UnreadableFile( 'The JPEG structure is corrupt.' );
	}

	/**
	 * Files one APP1 or APP13 payload by its identifying header.
	 *
	 * @param int              $type     Marker type.
	 * @param string           $data     Segment payload.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the payload is corrupt or over a cap.
	 */
	private function segment( int $type, string $data, MetadataPayloads $payloads ): void {
		if ( self::APP13 === $type ) {
			if ( str_starts_with( $data, self::IPTC_HEADER ) ) {
				foreach ( IptcParser::iim_blocks( substr( $data, strlen( self::IPTC_HEADER ) ) ) as $block ) {
					$payloads->iptc[] = $payloads->admit( $block );
				}
			}
			return;
		}

		if ( str_starts_with( $data, self::EXIF_HEADER ) ) {
			$payloads->exif[] = $payloads->admit( substr( $data, strlen( self::EXIF_HEADER ) ) );
		} elseif ( str_starts_with( $data, self::XMP_HEADER ) ) {
			$payloads->xmp[] = $payloads->admit( substr( $data, strlen( self::XMP_HEADER ) ) );
		} elseif ( str_starts_with( $data, self::EXTENDED_HEADER ) ) {
			$this->extended_chunk( substr( $data, strlen( self::EXTENDED_HEADER ) ) );
		}
	}

	/**
	 * Records one Extended XMP chunk: GUID (32), full length (4), offset (4), data.
	 *
	 * @param string $data Chunk after the namespace header.
	 *
	 * @throws UnreadableFile When the chunk does not fit the declared length.
	 */
	private function extended_chunk( string $data ): void {
		$guid   = Bytes::slice( $data, 0, 32 );
		$length = Bytes::u32be( $data, 32 );
		$offset = Bytes::u32be( $data, 36 );
		$chunk  = substr( $data, 40 );

		if ( $length > XmpParser::MAX_XMP_LENGTH ) {
			throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
		}

		$known = $this->extended[ $guid ]['length'] ?? $length;
		if ( $known !== $length || $offset > $length || strlen( $chunk ) > $length - $offset ) {
			throw new UnreadableFile( 'An Extended XMP chunk has a false length or offset.' );
		}

		$this->extended[ $guid ]['length']            = $length;
		$this->extended[ $guid ]['chunks'][ $offset ] = $chunk;
	}

	/**
	 * Joins each GUID's chunks in offset order; they must cover the declared
	 * length exactly, with no gap or overlap.
	 *
	 * @param MetadataPayloads $payloads Where to put the joined packets.
	 *
	 * @throws UnreadableFile When the chunks do not join up.
	 */
	private function assemble_extended( MetadataPayloads $payloads ): void {
		foreach ( $this->extended as $guid => $extension ) {
			ksort( $extension['chunks'] );

			$joined = '';
			foreach ( $extension['chunks'] as $offset => $chunk ) {
				if ( strlen( $joined ) !== $offset ) {
					throw new UnreadableFile( 'The Extended XMP chunks do not join up.' );
				}
				$joined .= $chunk;
			}

			if ( strlen( $joined ) !== $extension['length'] ) {
				throw new UnreadableFile( 'The Extended XMP chunks do not join up.' );
			}

			$payloads->extended_xmp[ $guid ] = $payloads->admit( $joined );
		}
	}
}
