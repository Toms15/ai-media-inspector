<?php
/**
 * ISOBMFF (AVIF, HEIC/HEIF) container reader.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the top-level boxes of an AVIF or HEIF file, reads the `meta` box,
 * finds the Exif and XMP items in `iinf` and reads their extents as `iloc`
 * locates them: by file offset (construction method 0) or inside the `meta`
 * box's `idat` (method 1). Items in other files or built by other methods
 * are skipped. A top-level C2PA `uuid` box gives the manifest store; when an
 * `update` box is present it holds the active manifest and is preferred to
 * the `manifest`/`original` one (C2PA §A.5).
 */
final class IsoBmffReader implements ContainerReader {

	/**
	 * Most top-level boxes, or boxes inside `meta`, walked.
	 */
	private const MAX_BOXES = 1024;

	/**
	 * Largest `meta` box read, in bytes.
	 */
	private const MAX_META_LENGTH = 4 * 1024 * 1024;

	/**
	 * Most items listed in `iinf` or `iloc`.
	 */
	private const MAX_ITEMS = 4096;

	/**
	 * Most extents of one item.
	 */
	private const MAX_EXTENTS = 64;

	private const XMP_CONTENT_TYPE = 'application/rdf+xml';

	/**
	 * Extended type of the C2PA `uuid` box.
	 */
	private const C2PA_UUID = "\xD8\xFE\xC3\xD6\x1B\x0E\x48\x3C\x92\x97\x58\x28\x87\x7E\xC4\x81";

	/**
	 * Bytes read to identify a `uuid` box: extended type, version and flags,
	 * and a box purpose of up to 63 bytes with its NUL.
	 */
	private const UUID_PROBE = 84;

	/**
	 * {@inheritDoc}
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void {
		$offset = 0;
		$size   = $file->size();
		$c2pa   = array(
			'manifest' => array(),
			'update'   => array(),
		);

		for ( $i = 0; $i < self::MAX_BOXES && $offset + 8 <= $size; $i++ ) {
			$header = $file->read( $offset, min( 16, $size - $offset ) );
			$box    = self::box_header( $header, 0, $size - $offset );

			if ( 'meta' === $box['type'] ) {
				if ( $box['size'] > self::MAX_META_LENGTH ) {
					throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
				}
				$meta = $file->read( $offset + $box['header'], $box['size'] - $box['header'] );
				$this->meta( $file, $meta, $payloads );
			} elseif ( 'uuid' === $box['type'] ) {
				$this->uuid( $file, $offset + $box['header'], $box['size'] - $box['header'], $payloads, $c2pa );
			}

			$offset += $box['size'];
		}

		self::walked_all( $offset, $size );

		foreach ( $c2pa['update'] ? $c2pa['update'] : $c2pa['manifest'] as [ $start, $length ] ) {
			if ( $length > JumbfStore::MAX_STORE_LENGTH ) {
				throw new UnreadableFile( 'The C2PA manifest store is larger than the analysis limit.' );
			}
			$payloads->c2pa[] = $payloads->admit( $file->read( $start, $length ) );
		}
	}

	/**
	 * Locates the manifest store of a C2PA `uuid` box, by purpose; it is read
	 * once the walk ends. Other `uuid` boxes and Merkle boxes are skipped.
	 *
	 * @param BoundedReader                                                         $file     File.
	 * @param int                                                                   $start    Box content start.
	 * @param int                                                                   $length   Box content length.
	 * @param MetadataPayloads                                                      $payloads Where presence is recorded.
	 * @param array{manifest: list<array{int, int}>, update: list<array{int, int}>} $c2pa     Stores located so far, by purpose.
	 *
	 * @throws UnreadableFile When the box is truncated.
	 */
	private function uuid( BoundedReader $file, int $start, int $length, MetadataPayloads $payloads, array &$c2pa ): void {
		$probe = $file->read( $start, min( self::UUID_PROBE, $length ) );
		if ( ! str_starts_with( $probe, self::C2PA_UUID ) ) {
			return;
		}

		$payloads->c2pa_found   = true;
		[ $purpose, $position ] = Bytes::cstring( $probe, 20 );

		if ( 'manifest' === $purpose || 'original' === $purpose ) {
			$position += 8; // first_merkle_aux_offset, never followed.
			$key       = 'manifest';
		} elseif ( 'update' === $purpose ) {
			$key = 'update';
		} else {
			return;
		}

		if ( $position > $length ) {
			throw new UnreadableFile( 'The C2PA box is truncated.' );
		}

		$c2pa[ $key ][] = array( $start + $position, $length - $position );
	}

	/**
	 * Ends a walk that a cap stopped with a box still ahead: what follows was
	 * never read, so the file cannot be called read. Fewer than 8 bytes left
	 * is padding.
	 *
	 * @param int $offset Where the walk stopped.
	 * @param int $end    Where it should have ended.
	 *
	 * @throws UnreadableFile When a box was left unread.
	 */
	private static function walked_all( int $offset, int $end ): void {
		if ( $offset + 8 <= $end ) {
			throw new UnreadableFile( 'The file has more boxes than the analysis limit.' );
		}
	}

	/**
	 * Type, total size and header length of the box at $offset in $data;
	 * the size must fit in $available bytes.
	 *
	 * @param string $data      Bytes holding the header.
	 * @param int    $offset    Box start in $data.
	 * @param int    $available Bytes from the box start to the end of its parent.
	 * @return array{type: string, size: int, header: int}
	 *
	 * @throws UnreadableFile When the size is false.
	 */
	private static function box_header( string $data, int $offset, int $available ): array {
		$size   = Bytes::u32be( $data, $offset );
		$type   = Bytes::slice( $data, $offset + 4, 4 );
		$header = 8;

		if ( 1 === $size ) {
			$size   = Bytes::u64be( $data, $offset + 8 );
			$header = 16;
		} elseif ( 0 === $size ) {
			$size = $available;
		}

		if ( $size < $header || $size > $available ) {
			throw new UnreadableFile( 'An ISOBMFF box has a false length.' );
		}

		return array(
			'type'   => $type,
			'size'   => $size,
			'header' => $header,
		);
	}

	/**
	 * Child boxes of a container's content, by type (the first of each type).
	 *
	 * @param string $data Container content.
	 * @return array<string, string> Box content (after the header) by type.
	 *
	 * @throws UnreadableFile When a child box has a false length.
	 */
	private static function children( string $data ): array {
		$children = array();
		$offset   = 0;
		$length   = strlen( $data );

		for ( $i = 0; $i < self::MAX_BOXES && $offset + 8 <= $length; $i++ ) {
			$box = self::box_header( $data, $offset, $length - $offset );

			$children[ $box['type'] ] ??= substr( $data, $offset + $box['header'], $box['size'] - $box['header'] );
			$offset                    += $box['size'];
		}

		self::walked_all( $offset, $length );

		return $children;
	}

	/**
	 * Reads the Exif and XMP items listed in a `meta` box.
	 *
	 * @param BoundedReader    $file     File.
	 * @param string           $meta     `meta` content, version and flags first.
	 * @param MetadataPayloads $payloads Where to put the items.
	 *
	 * @throws UnreadableFile When a box or extent is false.
	 */
	private function meta( BoundedReader $file, string $meta, MetadataPayloads $payloads ): void {
		$boxes = self::children( Bytes::slice( $meta, 4, strlen( $meta ) - 4 ) );
		if ( ! isset( $boxes['iinf'], $boxes['iloc'] ) ) {
			return;
		}

		$wanted = self::item_types( $boxes['iinf'] );
		if ( ! $wanted ) {
			return;
		}

		foreach ( self::locations( $boxes['iloc'], $wanted ) as $id => $location ) {
			$data = '';
			foreach ( $location['extents'] as [ $offset, $length ] ) {
				if ( $length > XmpParser::MAX_XMP_LENGTH - strlen( $data ) ) {
					throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
				}
				$data .= 1 === $location['method'] ? Bytes::slice( $boxes['idat'] ?? '', $offset, $length ) : $file->read( $offset, $length );
			}

			if ( 'Exif' === $wanted[ $id ] ) {
				// The item starts with the offset of the TIFF header after it.
				$start            = Bytes::u32be( $data, 0 );
				$payloads->exif[] = $payloads->admit( Bytes::slice( $data, 4 + $start, strlen( $data ) - 4 - $start ) );
			} else {
				$payloads->xmp[] = $payloads->admit( $data );
			}
		}
	}

	/**
	 * Exif and XMP item IDs from `iinf`, mapped to "Exif" or "mime".
	 *
	 * @param string $iinf `iinf` content.
	 * @return array<int, string>
	 *
	 * @throws UnreadableFile When an entry is false.
	 */
	private static function item_types( string $iinf ): array {
		$version = Bytes::u8( $iinf, 0 );
		$start   = 0 === $version ? 6 : 8;
		$items   = array();
		$offset  = $start;
		$length  = strlen( $iinf );

		for ( $i = 0; $i < self::MAX_ITEMS && $offset + 8 <= $length; $i++ ) {
			$box     = self::box_header( $iinf, $offset, $length - $offset );
			$infe    = substr( $iinf, $offset + $box['header'], $box['size'] - $box['header'] );
			$offset += $box['size'];

			$infe_version = Bytes::u8( $infe, 0 );
			if ( 'infe' !== $box['type'] || $infe_version < 2 ) {
				continue;
			}

			$id_size = 2 === $infe_version ? 2 : 4;
			$id      = 2 === $id_size ? Bytes::u16( $infe, 4 ) : Bytes::u32be( $infe, 4 );
			$type    = Bytes::slice( $infe, 4 + $id_size + 2, 4 );

			if ( 'Exif' === $type ) {
				$items[ $id ] = 'Exif';
			} elseif ( 'mime' === $type ) {
				[ , $position ]    = Bytes::cstring( $infe, 4 + $id_size + 6 ); // Item name.
				[ $content_type, ] = Bytes::cstring( $infe, $position );
				if ( self::XMP_CONTENT_TYPE === strtolower( trim( $content_type ) ) ) {
					$items[ $id ] = 'mime';
				}
			}
		}

		self::walked_all( $offset, $length );

		return $items;
	}

	/**
	 * File extents of the wanted items, from `iloc`.
	 *
	 * @param string             $iloc   `iloc` content.
	 * @param array<int, string> $wanted Item IDs to locate.
	 * @return array<int, array{method: int, extents: list<array{int, int}>}> Construction method and offset/length pairs by item ID.
	 *
	 * @throws UnreadableFile When the box is false.
	 */
	private static function locations( string $iloc, array $wanted ): array {
		$version = Bytes::u8( $iloc, 0 );
		if ( $version > 2 ) {
			throw new UnreadableFile( 'The ISOBMFF item locations use an unknown version.' );
		}

		$sizes       = Bytes::u8( $iloc, 4 );
		$more        = Bytes::u8( $iloc, 5 );
		$offset_size = $sizes >> 4;
		$length_size = $sizes & 0x0F;
		$base_size   = $more >> 4;
		$index_size  = $version > 0 ? $more & 0x0F : 0;
		$position    = 6;
		$count       = $version < 2 ? Bytes::u16( $iloc, $position ) : Bytes::u32be( $iloc, $position );
		$position   += $version < 2 ? 2 : 4;

		if ( $count > self::MAX_ITEMS ) {
			throw new UnreadableFile( 'The ISOBMFF item list is too long.' );
		}

		$found = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$id        = $version < 2 ? Bytes::u16( $iloc, $position ) : Bytes::u32be( $iloc, $position );
			$position += $version < 2 ? 2 : 4;
			$method    = 0;
			if ( $version > 0 ) {
				$method    = Bytes::u16( $iloc, $position ) & 0x0F;
				$position += 2;
			}
			$reference = Bytes::u16( $iloc, $position );
			$base      = self::sized( $iloc, $position + 2, $base_size );
			$extents   = Bytes::u16( $iloc, $position + 2 + $base_size );
			$position += 4 + $base_size;

			if ( $extents > self::MAX_EXTENTS ) {
				throw new UnreadableFile( 'An ISOBMFF item has too many extents.' );
			}

			$pairs = array();
			for ( $e = 0; $e < $extents; $e++ ) {
				$position     += $index_size;
				$extent_offset = self::sized( $iloc, $position, $offset_size );
				if ( $extent_offset > PHP_INT_MAX - $base ) {
					throw new UnreadableFile( 'An ISOBMFF extent has a false offset.' );
				}
				$pairs[]   = array( $base + $extent_offset, self::sized( $iloc, $position + $offset_size, $length_size ) );
				$position += $offset_size + $length_size;
			}

			// Only items in this file, by offset or in idat, with a known length.
			if ( isset( $wanted[ $id ] ) && $method <= 1 && 0 === $reference && $pairs && ! in_array( 0, array_column( $pairs, 1 ), true ) ) {
				$found[ $id ] = array(
					'method'  => $method,
					'extents' => $pairs,
				);
			}
		}

		return $found;
	}

	/**
	 * An unsigned big-endian integer of 0, 4 or 8 bytes.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Position.
	 * @param int    $size   Field size.
	 *
	 * @throws UnreadableFile When the size is not 0, 4 or 8, or the range is false.
	 */
	private static function sized( string $data, int $offset, int $size ): int {
		return match ( $size ) {
			0       => 0,
			4       => Bytes::u32be( $data, $offset ),
			8       => Bytes::u64be( $data, $offset ),
			default => throw new UnreadableFile( 'An ISOBMFF field has an invalid size.' ),
		};
	}
}
