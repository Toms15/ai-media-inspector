<?php
/**
 * JPEG container reader.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\Container;

defined( 'ABSPATH' ) || exit;

/**
 * Walks JPEG marker segments up to the first scan. Only APP1 (EXIF, XMP,
 * Extended XMP), APP11 (JUMBF) and APP13 (IPTC) are read, each identified by
 * its header before its body is read, and the comments (COM), as free text;
 * every other segment is skipped by its length. APP11 segments are grouped by box instance and joined in sequence
 * order once the walk ends, and only the group whose first segment holds a
 * C2PA manifest store is read (docs/research/c2pa-jumbf-layout.md §2).
 * Extended XMP chunks are located during the walk, in any order, and only
 * those of the GUID the main XMP names (as XmpParser reads it) are read once
 * it ends; the image
 * resources of all APP13 segments are joined before they are parsed, since
 * Photoshop splits large ones across segments. Damage inside a segment's
 * payload spoils only its container and the walk goes on; only a damaged
 * segment structure stops it. A walk stopped by damage still joins what it
 * located before it, and each join is damaged on its own (ADR 0008).
 */
final class JpegReader implements ContainerReader {

	/**
	 * Most marker segments walked before the scan.
	 */
	private const MAX_SEGMENTS = 1024;

	private const APP1  = 0xE1;
	private const APP11 = 0xEB;
	private const APP13 = 0xED;
	private const COM   = 0xFE;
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
	 * JUMBF segment fields before the box: common identifier "JP", box
	 * instance number and packet sequence number.
	 */
	private const JUMBF_FIELDS = 8;

	/**
	 * Type UUID of a C2PA manifest store's description box.
	 */
	private const C2PA_UUID = "c2pa\x00\x11\x00\x10\x80\x00\x00\xAA\x00\x38\x9B\x71";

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
	 * JUMBF segments by box instance number: whether the first holds a C2PA
	 * store, and each one's sequence number, box length repeated in it, and
	 * where its part of the box sits in the file.
	 *
	 * @var array<int, array{c2pa: bool, parts: list<array{sequence: int, box: int, start: int, length: int}>}>
	 */
	private array $jumbf = array();

	/**
	 * Image resources of every Photoshop APP13 segment, joined.
	 *
	 * @var string
	 */
	private string $resources = '';

	/**
	 * Whether a Photoshop APP13 segment was refused: the image resources can
	 * then not be joined, so the IPTC container is lost.
	 *
	 * @var bool
	 */
	private bool $iptc_refused = false;

	/**
	 * Message of the first damage met, whether or not it stopped the walk. Not
	 * the exception: its trace can hold the payload being read.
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
		$this->guid         = null;
		$this->chunks       = array();
		$this->resources    = '';
		$this->jumbf        = array();
		$this->iptc_refused = false;
		$this->damage       = null;

		// Each step spoils only itself; the first damage met is the one reported.
		foreach ( array( $this->walk( ... ), $this->join_c2pa( ... ), $this->join_iptc( ... ), $this->join_extended_xmp( ... ) ) as $step ) {
			try {
				$step( $file, $payloads );
			} catch ( UnreadableFile $e ) {
				$this->damage ??= $e->getMessage();
			}
		}

		if ( null !== $this->damage ) {
			throw new UnreadableFile( $this->damage ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- One of this plugin's own messages; escaped where it is shown.
		}
	}

	/**
	 * Walks the segments up to the first scan, reading the payloads that
	 * stand alone and locating the ones to join. Damage inside a payload
	 * does not stop it.
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the segment structure is corrupt or there are too many segments.
	 */
	private function walk( BoundedReader $file, MetadataPayloads $payloads ): void {
		$offset = 2;

		for ( $i = 0; $i < self::MAX_SEGMENTS; $i++ ) {
			$marker = $this->next_marker( $file, $offset );
			$offset = $marker['offset'];

			if ( self::SOS === $marker['type'] || self::EOI === $marker['type'] ) {
				return;
			}

			if ( ( $marker['type'] >= 0xD0 && $marker['type'] <= 0xD7 ) || 0x01 === $marker['type'] ) {
				continue; // Standalone markers carry no length.
			}

			$length = Bytes::u16( $file->read( $offset, 2 ), 0 );
			$left   = $file->size() - $offset - 2;
			if ( $length < 2 || $length - 2 > $left ) {
				if ( self::APP11 === $marker['type'] && $length > 2 ) {
					// A store cut inside this segment is still an embedded one (ADR 0010).
					$this->locate_jumbf( $file->read( $offset + 2, min( self::HEADER_PROBE, $left ) ), $offset + 2, $length - 2 );
				}
				throw new UnreadableFile( 'A JPEG segment has a false length.' );
			}

			try {
				if ( self::APP1 === $marker['type'] || self::APP11 === $marker['type'] || self::APP13 === $marker['type'] ) {
					$this->segment( $file, $marker['type'], $offset + 2, $length - 2, $payloads );
				} elseif ( self::COM === $marker['type'] && $payloads->admit_text( Container::JpegComment, 'Comment' ) ) {
					// A segment is always under AiMentions::MAX_TEXT_LENGTH.
					$payloads->free_text[] = array( Container::JpegComment, 'Comment', $file->read( $offset + 2, $length - 2 ) );
				}
			} catch ( UnreadableFile $e ) {
				$this->damage ??= $e->getMessage(); // Only this payload is lost: the walk goes on.
				unset( $e ); // Its trace can hold the payload: free it before the next segment is read.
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
	 * Identifies one APP1, APP11 or APP13 segment by its header and reads the
	 * body only when it is used.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $type     Marker type.
	 * @param int              $start    Payload start.
	 * @param int              $length   Payload length.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the payload is over a cap.
	 */
	private function segment( BoundedReader $file, int $type, int $start, int $length, MetadataPayloads $payloads ): void {
		$probe = $file->read( $start, min( self::HEADER_PROBE, $length ) );

		// Checked against the caps before it is read.
		$body = static function ( string $header ) use ( $file, $start, $length, $payloads ): string {
			$payloads->check_room( $length - strlen( $header ) );
			return $payloads->admit( $file->read( $start + strlen( $header ), $length - strlen( $header ) ) );
		};

		if ( self::APP11 === $type ) {
			$this->locate_jumbf( $probe, $start, $length );
		} elseif ( self::APP13 === $type ) {
			if ( str_starts_with( $probe, self::IPTC_HEADER ) && ! $this->iptc_refused ) {
				try {
					$this->resources .= $body( self::IPTC_HEADER );
				} catch ( UnreadableFile $e ) {
					// The rest cannot be joined without it: none is read.
					$this->iptc_refused = true;
					$this->resources    = '';
					throw $e;
				}
			}
		} elseif ( str_starts_with( $probe, self::EXIF_HEADER ) ) {
			$payloads->exif[] = $body( self::EXIF_HEADER );
		} elseif ( str_starts_with( $probe, self::XMP_HEADER ) ) {
			$payloads->xmp[] = $body( self::XMP_HEADER );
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
	 * Records where one APP11 JUMBF segment's part of its box sits. The box
	 * header (length and type) is repeated in every segment; the part starts
	 * at that header in the first segment and after it in the others.
	 *
	 * @param string $probe  Start of the segment payload.
	 * @param int    $start  Payload start in the file.
	 * @param int    $length Payload length, as declared.
	 */
	private function locate_jumbf( string $probe, int $start, int $length ): void {
		if ( strlen( $probe ) < self::JUMBF_FIELDS + 8 || ! str_starts_with( $probe, 'JP' ) ) {
			return; // Not JUMBF: APP11 has other uses.
		}

		$instance = Bytes::u16( $probe, 2 );
		$sequence = Bytes::u32be( $probe, 4 );
		$box      = Bytes::u32be( $probe, 8 );
		$first    = 1 === $sequence;
		$skip     = $first ? self::JUMBF_FIELDS : self::JUMBF_FIELDS + 8;

		if ( 'jumb' !== substr( $probe, 12, 4 ) ) {
			return;
		}

		$this->jumbf[ $instance ] ??= array(
			'c2pa'  => false,
			'parts' => array(),
		);
		if ( $first ) {
			// The description box follows: length, "jumd", type UUID, toggles, label.
			$jumd                             = 1 === $box ? 24 : 16;
			$this->jumbf[ $instance ]['c2pa'] = 'jumd' === substr( $probe, $jumd + 4, 4 ) && self::C2PA_UUID === substr( $probe, $jumd + 8, 16 ) && "c2pa\x00" === substr( $probe, $jumd + 25, 5 );
		}

		$this->jumbf[ $instance ]['parts'][] = array(
			'sequence' => $sequence,
			'box'      => $box,
			'start'    => $start + $skip,
			'length'   => $length - $skip,
		);
	}

	/**
	 * Joins the segments of the C2PA manifest store: one store only, its
	 * sequence numbers 1, 2, 3... with no gap or repeat, every segment
	 * repeating the same box length, and the parts adding up to it. A box
	 * over 4 GiB (64-bit length) is not read: its layout across segments is
	 * not settled.
	 *
	 * @param BoundedReader    $file     File.
	 * @param MetadataPayloads $payloads Where to put the store.
	 *
	 * @throws UnreadableFile When there are several stores, or the store does not join up or is over a cap.
	 */
	private function join_c2pa( BoundedReader $file, MetadataPayloads $payloads ): void {
		$stores = array_filter( $this->jumbf, static fn( array $group ): bool => $group['c2pa'] );
		if ( ! $stores ) {
			return;
		}

		$payloads->c2pa_found = true;
		if ( count( $stores ) > 1 ) {
			throw new UnreadableFile( 'The file has more than one C2PA manifest store.' );
		}

		$parts = current( $stores )['parts'];
		usort( $parts, static fn( array $a, array $b ): int => $a['sequence'] <=> $b['sequence'] );
		$box   = $parts[0]['box'];
		$total = 0;

		if ( 1 === $box ) {
			throw new UnreadableFile( 'The C2PA manifest store uses a 64-bit length, which is not supported.' );
		}
		if ( $box > JumbfStore::MAX_STORE_LENGTH ) {
			throw new UnreadableFile( 'The C2PA manifest store is larger than the analysis limit.' );
		}

		foreach ( $parts as $i => $part ) {
			if ( $i + 1 !== $part['sequence'] || $box !== $part['box'] ) {
				throw new UnreadableFile( 'The C2PA segments are missing, repeated or do not agree.' );
			}
			$total += $part['length'];
		}

		if ( $total !== $box ) {
			throw new UnreadableFile( 'The C2PA manifest store is truncated.' );
		}

		$store = '';
		foreach ( $parts as $part ) {
			$store .= $file->read( $part['start'], $part['length'] );
		}

		$payloads->c2pa[] = $payloads->admit( $store );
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
	 * Splits the joined image resources into IIM blocks. When an APP13
	 * segment was refused there are none: the walk reported it.
	 *
	 * @param BoundedReader    $file     File; the resources are already read.
	 * @param MetadataPayloads $payloads Where to put the blocks.
	 *
	 * @throws UnreadableFile When a resource is false.
	 */
	private function join_iptc( BoundedReader $file, MetadataPayloads $payloads ): void {
		if ( '' !== $this->resources ) {
			$payloads->iptc = IptcParser::iim_blocks( $this->resources );
		}
	}

	/**
	 * Reads and joins the chunks of the Extended XMP the main packet names.
	 * They must agree on the full length and cover it with no gap or overlap.
	 *
	 * @param BoundedReader    $file     File.
	 * @param MetadataPayloads $payloads Where to put the extension.
	 *
	 * @throws UnreadableFile When the named extension is missing or does not join up.
	 */
	private function join_extended_xmp( BoundedReader $file, MetadataPayloads $payloads ): void {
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
