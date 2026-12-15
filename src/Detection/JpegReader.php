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
 * Walks JPEG marker segments up to the first scan. Only APP1 (EXIF, XMP,
 * Extended XMP) and APP13 (IPTC) are read, each identified by its header
 * before its body is read; every other segment is skipped by its length.
 * Extended XMP chunks are located during the walk, in any order, and only
 * those of the GUID the main XMP names (as XmpParser reads it) are read once
 * it ends; the image
 * resources of all APP13 segments are joined before they are parsed, since
 * Photoshop splits large ones across segments.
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

	/**
	 * Bytes read to identify an APP1 or APP13 segment and, for Extended XMP,
	 * its GUID, length and offset.
	 */
	private const HEADER_PROBE = 75;

	private const EXIF_HEADER     = "Exif\x00\x00";
	private const XMP_HEADER      = "http://ns.adobe.com/xap/1.0/\x00";
	private const EXTENDED_HEADER = "http://ns.adobe.com/xmp/extension/\x00";
	private const IPTC_HEADER     = "Photoshop 3.0\x00";

	/**
	 * GUID of the Extended XMP the main XMP names, once it has been read.
	 *
	 * @var string|null
	 */
	private ?string $guid = null;

	/**
	 * Where each Extended XMP chunk sits, by GUID: file offset of its fields
	 * (full length and offset, 8 bytes) followed by its bytes, and its length.
	 *
	 * @var array<string, list<array{int, int}>>
	 */
	private array $chunks = array();

	/**
	 * Image resources of every Photoshop APP13 segment, joined.
	 *
	 * @var string
	 */
	private string $resources = '';

	/**
	 * {@inheritDoc}
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void {
		$this->guid      = null;
		$this->chunks    = array();
		$this->resources = '';
		$offset          = 2;

		for ( $i = 0; $i < self::MAX_SEGMENTS; $i++ ) {
			$marker = $this->next_marker( $file, $offset );
			$offset = $marker['offset'];

			if ( self::SOS === $marker['type'] || self::EOI === $marker['type'] ) {
				$this->finish( $file, $payloads );
				return;
			}

			if ( ( $marker['type'] >= 0xD0 && $marker['type'] <= 0xD7 ) || 0x01 === $marker['type'] ) {
				continue; // Standalone markers carry no length.
			}

			$length = Bytes::u16( $file->read( $offset, 2 ), 0 );
			if ( $length < 2 || $length - 2 > $file->size() - $offset - 2 ) {
				throw new UnreadableFile( 'A JPEG segment has a false length.' );
			}

			if ( self::APP1 === $marker['type'] || self::APP13 === $marker['type'] ) {
				$this->segment( $file, $marker['type'], $offset + 2, $length - 2, $payloads );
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
	 * Identifies one APP1 or APP13 segment by its header and reads the body
	 * only when it is used.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $type     Marker type.
	 * @param int              $start    Payload start.
	 * @param int              $length   Payload length.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the payload is corrupt or over a cap.
	 */
	private function segment( BoundedReader $file, int $type, int $start, int $length, MetadataPayloads $payloads ): void {
		$probe = $file->read( $start, min( self::HEADER_PROBE, $length ) );
		$body  = static fn( string $header ): string => $file->read( $start + strlen( $header ), $length - strlen( $header ) );

		if ( self::APP13 === $type ) {
			if ( str_starts_with( $probe, self::IPTC_HEADER ) ) {
				$this->resources .= $payloads->admit( $body( self::IPTC_HEADER ) );
			}
		} elseif ( str_starts_with( $probe, self::EXIF_HEADER ) ) {
			$payloads->exif[] = $payloads->admit( $body( self::EXIF_HEADER ) );
		} elseif ( str_starts_with( $probe, self::XMP_HEADER ) ) {
			$payloads->xmp[] = $payloads->admit( $body( self::XMP_HEADER ) );
		} elseif ( str_starts_with( $probe, self::EXTENDED_HEADER ) ) {
			// Located now, read later: the main packet may come after its chunks.
			$fields = strlen( self::EXTENDED_HEADER ) + 32;
			if ( $length >= $fields + 8 ) {
				$guid                    = substr( $probe, strlen( self::EXTENDED_HEADER ), 32 );
				$this->chunks[ $guid ][] = array( $start + $fields, $length - $fields - 8 );
			}
		}
	}

	/**
	 * The GUID the main XMP names in xmpNote:HasExtendedXMP, read by the same
	 * parser the detector uses, so every form it accepts is found. A main
	 * packet that does not parse names none here: the detector reports it as
	 * damage when it parses the packet itself.
	 *
	 * @param string|null $xmp Main XMP packet (at most one segment, under 64 KB).
	 */
	private static function extended_guid( ?string $xmp ): ?string {
		if ( null === $xmp ) {
			return null;
		}

		try {
			return XmpParser::parse( $xmp )->extended_guid;
		} catch ( UnreadableFile ) {
			return null;
		}
	}

	/**
	 * Splits the joined image resources into IIM blocks, then reads and joins
	 * the chunks of the Extended XMP the main packet names. They must agree on
	 * the full length and cover it with no gap or overlap.
	 *
	 * @param BoundedReader    $file     File.
	 * @param MetadataPayloads $payloads Where to put the results.
	 *
	 * @throws UnreadableFile When a resource is false, or the named extension is missing or does not join up.
	 */
	private function finish( BoundedReader $file, MetadataPayloads $payloads ): void {
		if ( '' !== $this->resources ) {
			$payloads->iptc = array_merge( $payloads->iptc, IptcParser::iim_blocks( $this->resources ) );
		}

		$this->guid = self::extended_guid( $payloads->xmp[0] ?? null );
		if ( null === $this->guid ) {
			return;
		}

		$chunks = $this->chunks[ $this->guid ] ?? array();
		if ( ! $chunks ) {
			throw new UnreadableFile( 'The Extended XMP named by the main XMP is missing.' );
		}

		$length = null;
		$parts  = array();
		foreach ( $chunks as [ $at, $size ] ) {
			$fields   = $file->read( $at, 8 );
			$length ??= Bytes::u32be( $fields, 0 );
			$offset   = Bytes::u32be( $fields, 4 );

			if ( $length > XmpParser::MAX_XMP_LENGTH ) {
				throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
			}
			if ( Bytes::u32be( $fields, 0 ) !== $length || $offset > $length || $size > $length - $offset || isset( $parts[ $offset ] ) ) {
				throw new UnreadableFile( 'An Extended XMP chunk has a false length or offset.' );
			}

			$parts[ $offset ] = array( $at + 8, $size );
		}

		ksort( $parts );
		$joined = '';
		foreach ( $parts as $offset => [ $at, $size ] ) {
			if ( strlen( $joined ) !== $offset ) {
				throw new UnreadableFile( 'The Extended XMP chunks do not join up.' );
			}
			$joined .= $file->read( $at, $size );
		}

		if ( strlen( $joined ) !== $length ) {
			throw new UnreadableFile( 'The Extended XMP chunks do not join up.' );
		}

		$payloads->extended_xmp[ $this->guid ] = $payloads->admit( $joined );
	}
}
