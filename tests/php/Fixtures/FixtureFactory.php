<?php
/**
 * Builds minimal image files in code, so no binary fixture is committed.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Tests\Fixtures;

/**
 * Byte-level builders for JPEG, PNG, WebP and ISOBMFF files and the metadata
 * they carry. The images hold no pixels worth decoding: the detector reads
 * only the metadata containers.
 */
final class FixtureFactory {

	public const DST_URI = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

	/**
	 * Temporary files written by file(), removed by remove_files().
	 *
	 * @var list<string>
	 */
	private static array $files = array();

	/**
	 * Writes $bytes to a temporary file and returns its path.
	 *
	 * @param string $bytes File content.
	 */
	public static function file( string $bytes ): string {
		$path = (string) tempnam( sys_get_temp_dir(), 'aimi' );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture, no WordPress.

		self::$files[] = $path;

		return $path;
	}

	/**
	 * An XMP packet with one rdf:Description.
	 *
	 * @param string $attributes Attributes of rdf:Description, namespaces included.
	 * @param string $content    Content of rdf:Description.
	 */
	public static function xmp_packet( string $attributes, string $content ): string {
		return '<?xpacket begin="' . "\u{FEFF}" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>'
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. '<rdf:Description rdf:about="" ' . $attributes . '>' . $content . '</rdf:Description>'
			. '</rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
	}

	/**
	 * An XMP packet declaring a Digital Source Type code and, optionally, a
	 * creator tool.
	 *
	 * @param string|null $dst_code     Code under the IPTC namespace, or null for none.
	 * @param string|null $creator_tool xmp:CreatorTool, or null for none.
	 */
	public static function xmp( ?string $dst_code, ?string $creator_tool = null ): string {
		$content = '';
		if ( null !== $dst_code ) {
			$content .= '<Iptc4xmpExt:DigitalSourceType>' . self::DST_URI . $dst_code . '</Iptc4xmpExt:DigitalSourceType>';
		}
		if ( null !== $creator_tool ) {
			$content .= '<xmp:CreatorTool>' . $creator_tool . '</xmp:CreatorTool>';
		}

		return self::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmlns:xmp="http://ns.adobe.com/xap/1.0/"', $content );
	}

	/**
	 * An ISOBMFF box.
	 *
	 * @param string $type    Four-character type.
	 * @param string $payload Box content.
	 */
	public static function box( string $type, string $payload ): string {
		return pack( 'N', 8 + strlen( $payload ) ) . $type . $payload;
	}

	/**
	 * An ISOBMFF full box (version and flags before the content).
	 *
	 * @param string $type    Four-character type.
	 * @param int    $version Box version.
	 * @param string $payload Box content after version and flags.
	 */
	public static function full_box( string $type, int $version, string $payload ): string {
		return self::box( $type, chr( $version ) . "\x00\x00\x00" . $payload );
	}

	/**
	 * An ISOBMFF `ftyp` box.
	 *
	 * @param string   $major      Major brand.
	 * @param string[] $compatible Compatible brands.
	 */
	public static function ftyp( string $major, array $compatible ): string {
		return self::box( 'ftyp', $major . "\x00\x00\x00\x00" . implode( '', $compatible ) );
	}

	/**
	 * A HEIF/AVIF file whose `meta` box lists $items. With `iloc` version 0
	 * they sit in `mdat` at file offsets; with version 1 they sit in the
	 * `meta` box's `idat` (construction method 1).
	 *
	 * @param string                                                         $brand        Major brand.
	 * @param list<array{type: string, data: string, content_type?: string}> $items        Exif or mime items.
	 * @param int                                                            $iloc_version 0 or 1.
	 */
	public static function heif( string $brand, array $items, int $iloc_version = 0 ): string {
		$ftyp  = self::ftyp( $brand, array( 'mif1', 'miaf' ) );
		$infes = '';
		foreach ( $items as $i => $item ) {
			$content_type = 'mime' === $item['type'] ? ( $item['content_type'] ?? 'application/rdf+xml' ) . "\x00" : '';
			$infes       .= self::full_box( 'infe', 2, pack( 'nn', $i + 1, 0 ) . $item['type'] . "\x00" . $content_type );
		}
		$iinf = self::full_box( 'iinf', 0, pack( 'n', count( $items ) ) . $infes );
		$hdlr = self::full_box( 'hdlr', 0, "\x00\x00\x00\x00pict" . str_repeat( "\x00", 12 ) . "\x00" );
		$data = implode( '', array_column( $items, 'data' ) );

		// The iloc size does not depend on the offsets, so build it twice.
		$iloc = static function ( int $data_start ) use ( $items, $iloc_version ): string {
			$body   = "\x44\x00" . pack( 'n', count( $items ) );
			$offset = $data_start;
			foreach ( $items as $i => $item ) {
				$method  = 1 === $iloc_version ? pack( 'n', 1 ) : '';
				$body   .= pack( 'n', $i + 1 ) . $method . pack( 'nnNN', 0, 1, $offset, strlen( $item['data'] ) );
				$offset += strlen( $item['data'] );
			}
			return self::full_box( 'iloc', $iloc_version, $body );
		};

		if ( 1 === $iloc_version ) {
			return $ftyp . self::full_box( 'meta', 0, $hdlr . $iinf . $iloc( 0 ) . self::box( 'idat', $data ) );
		}

		$meta_length = strlen( self::full_box( 'meta', 0, $hdlr . $iinf . $iloc( 0 ) ) );
		$data_start  = strlen( $ftyp ) + $meta_length + 8;
		$meta        = self::full_box( 'meta', 0, $hdlr . $iinf . $iloc( $data_start ) );

		return $ftyp . $meta . self::box( 'mdat', $data );
	}

	/**
	 * A HEIF Exif item payload: offset to the TIFF header, then the Exif data.
	 *
	 * @param string $tiff TIFF bytes.
	 */
	public static function heif_exif( string $tiff ): string {
		return pack( 'N', 6 ) . "Exif\x00\x00" . $tiff;
	}

	/**
	 * A JPEG file: SOI, the given segments, a scan and EOI.
	 *
	 * @param string ...$segments Marker segments.
	 */
	public static function jpeg( string ...$segments ): string {
		return "\xFF\xD8" . implode( '', $segments ) . "\xFF\xDA\x00\x02\x01\x02\x03\xFF\xD9";
	}

	/**
	 * A JPEG marker segment.
	 *
	 * @param int    $marker  Marker byte after 0xFF.
	 * @param string $payload Segment content.
	 */
	public static function segment( int $marker, string $payload ): string {
		return "\xFF" . chr( $marker ) . pack( 'n', strlen( $payload ) + 2 ) . $payload;
	}

	/**
	 * JPEG APP1 XMP segment.
	 *
	 * @param string $xml XMP packet.
	 */
	public static function jpeg_xmp( string $xml ): string {
		return self::segment( 0xE1, "http://ns.adobe.com/xap/1.0/\x00" . $xml );
	}

	/**
	 * JPEG APP1 Extended XMP segment.
	 *
	 * @param string $guid        32-character GUID.
	 * @param int    $full_length Length of the whole extension.
	 * @param int    $offset      Offset of this chunk in it.
	 * @param string $chunk       Chunk bytes.
	 */
	public static function jpeg_extended_xmp( string $guid, int $full_length, int $offset, string $chunk ): string {
		return self::segment( 0xE1, "http://ns.adobe.com/xmp/extension/\x00" . $guid . pack( 'NN', $full_length, $offset ) . $chunk );
	}

	/**
	 * JPEG APP1 EXIF segment.
	 *
	 * @param string $tiff TIFF bytes.
	 */
	public static function jpeg_exif( string $tiff ): string {
		return self::segment( 0xE1, "Exif\x00\x00" . $tiff );
	}

	/**
	 * JPEG APP13 segment holding one IPTC-NAA resource.
	 *
	 * @param string $iim IIM datasets.
	 */
	public static function jpeg_iptc( string $iim ): string {
		return self::jpeg_resources( self::image_resource( 0x0404, $iim ) );
	}

	/**
	 * JPEG APP13 segment holding Photoshop image resources.
	 *
	 * @param string $resources Image resources.
	 */
	public static function jpeg_resources( string $resources ): string {
		return self::segment( 0xED, "Photoshop 3.0\x00" . $resources );
	}

	/**
	 * One Photoshop image resource, without a name.
	 *
	 * @param int    $id        Resource ID.
	 * @param string $data      Data.
	 * @param string $signature Signature, four bytes.
	 */
	public static function image_resource( int $id, string $data, string $signature = '8BIM' ): string {
		return $signature . pack( 'n', $id ) . "\x00\x00" . pack( 'N', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\x00" : '' );
	}

	/**
	 * Two JPEG APP13 segments with one IPTC-NAA resource split between them,
	 * as Photoshop writes image resources too large for one segment.
	 *
	 * @param string $iim IIM datasets.
	 * @return array{string, string}
	 */
	public static function jpeg_iptc_split( string $iim ): array {
		$irb  = self::image_resource( 0x0404, $iim );
		$half = intdiv( strlen( $irb ), 2 );

		return array(
			self::segment( 0xED, "Photoshop 3.0\x00" . substr( $irb, 0, $half ) ),
			self::segment( 0xED, "Photoshop 3.0\x00" . substr( $irb, $half ) ),
		);
	}

	/**
	 * One IIM dataset.
	 *
	 * @param int    $record  Record number.
	 * @param int    $dataset Dataset number.
	 * @param string $value   Value.
	 */
	public static function iim( int $record, int $dataset, string $value ): string {
		return "\x1C" . chr( $record ) . chr( $dataset ) . pack( 'n', strlen( $value ) ) . $value;
	}

	/**
	 * Big-endian TIFF with an optional Software tag in IFD0 and an optional
	 * DateTimeOriginal in the Exif IFD.
	 *
	 * @param string|null $software          Software.
	 * @param string|null $date_time_original "YYYY:MM:DD HH:MM:SS".
	 */
	public static function tiff( ?string $software, ?string $date_time_original = null ): string {
		$entries = ( null !== $software ? 1 : 0 ) + ( null !== $date_time_original ? 1 : 0 );
		$ifd0    = 8;
		$data    = $ifd0 + 2 + 12 * $entries + 4;
		$exif    = '';
		$values  = '';
		$body    = pack( 'n', $entries );

		if ( null !== $software ) {
			$body   .= pack( 'nnNN', 0x0131, 2, strlen( $software ) + 1, $data );
			$values .= $software . "\x00";
		}

		if ( null !== $date_time_original ) {
			$exif_ifd = $data + strlen( $values );
			$body    .= pack( 'nnNN', 0x8769, 4, 1, $exif_ifd );
			$exif     = pack( 'n', 1 ) . pack( 'nnNN', 0x9003, 2, 20, $exif_ifd + 18 ) . pack( 'N', 0 ) . $date_time_original . "\x00";
		}

		return "MM\x00\x2A" . pack( 'N', $ifd0 ) . $body . pack( 'N', 0 ) . $values . $exif;
	}

	/**
	 * TIFF with the given IFD0 entries and, when $exif_ifd is not empty, an
	 * Exif IFD holding its entries. Each entry is tag => [type, value bytes];
	 * the count is the value's length, so use byte-sized types (1, 2, 7).
	 *
	 * @param array<int, array{int, string}> $ifd0       IFD0 entries.
	 * @param array<int, array{int, string}> $exif_ifd   Exif IFD entries.
	 * @param bool                           $big_endian Byte order (MM or II).
	 */
	public static function tiff_entries( array $ifd0, array $exif_ifd = array(), bool $big_endian = true ): string {
		$u16 = static fn( int $v ): string => pack( $big_endian ? 'n' : 'v', $v );
		$u32 = static fn( int $v ): string => pack( $big_endian ? 'N' : 'V', $v );

		$ifd0_size = 2 + 12 * ( count( $ifd0 ) + ( $exif_ifd ? 1 : 0 ) ) + 4;
		$exif_at   = 8 + $ifd0_size;
		$values_at = $exif_at + ( $exif_ifd ? 2 + 12 * count( $exif_ifd ) + 4 : 0 );
		$values    = '';

		$directory = static function ( array $entries ) use ( $u16, $u32, $values_at, &$values ): string {
			$out = $u16( count( $entries ) );
			foreach ( $entries as $tag => [ $type, $value ] ) {
				if ( 0x8769 === $tag ) {
					$out .= $u16( $tag ) . $u16( 4 ) . $u32( 1 ) . $u32( (int) $value );
					continue;
				}
				$field = strlen( $value ) <= 4 ? str_pad( $value, 4, "\x00" ) : $u32( $values_at + strlen( $values ) );
				if ( strlen( $value ) > 4 ) {
					$values .= $value . ( strlen( $value ) % 2 ? "\x00" : '' );
				}
				$out .= $u16( $tag ) . $u16( $type ) . $u32( strlen( $value ) ) . $field;
			}

			return $out . $u32( 0 );
		};

		if ( $exif_ifd ) {
			$ifd0[0x8769] = array( 4, (string) $exif_at );
		}

		$body = $directory( $ifd0 ) . ( $exif_ifd ? $directory( $exif_ifd ) : '' );

		return ( $big_endian ? "MM\x00\x2A" : "II\x2A\x00" ) . $u32( 8 ) . $body . $values;
	}

	/**
	 * A PNG file: signature, IHDR, the given chunks, IDAT and IEND.
	 *
	 * @param string ...$chunks Chunks.
	 */
	public static function png( string ...$chunks ): string {
		return "\x89PNG\r\n\x1A\n" . self::chunk( 'IHDR', pack( 'NN', 1, 1 ) . "\x08\x02\x00\x00\x00" )
			. implode( '', $chunks ) . self::chunk( 'IDAT', "\x78\x9C\x63\x00\x00\x00\x01\x00\x01" ) . self::chunk( 'IEND', '' );
	}

	/**
	 * A PNG chunk with its CRC.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data.
	 */
	public static function chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	}

	/**
	 * PNG `tEXt` chunk.
	 *
	 * @param string $keyword Keyword.
	 * @param string $text    Latin-1 text.
	 */
	public static function text( string $keyword, string $text ): string {
		return self::chunk( 'tEXt', $keyword . "\x00" . $text );
	}

	/**
	 * PNG `zTXt` chunk (zlib-compressed).
	 *
	 * @param string $keyword Keyword.
	 * @param string $text    Text to compress.
	 */
	public static function ztxt( string $keyword, string $text ): string {
		return self::chunk( 'zTXt', $keyword . "\x00\x00" . gzcompress( $text, 9 ) );
	}

	/**
	 * PNG `iTXt` chunk.
	 *
	 * @param string $keyword    Keyword.
	 * @param string $text       UTF-8 text.
	 * @param bool   $compressed Whether to zlib-compress the text.
	 */
	public static function itxt( string $keyword, string $text, bool $compressed ): string {
		$flags = $compressed ? "\x01\x00" : "\x00\x00";

		return self::chunk( 'iTXt', $keyword . "\x00" . $flags . "\x00\x00" . ( $compressed ? gzcompress( $text, 9 ) : $text ) );
	}

	/**
	 * Text of an ImageMagick raw profile: a blank line, the name, the length
	 * in 8 columns, then the data in lines of hex.
	 *
	 * @param string       $name   Profile name.
	 * @param string       $data   Profile data.
	 * @param int|null     $length Length declared, or null for the true one.
	 * @param positive-int $digits Hex digits per line.
	 */
	public static function raw_profile_text( string $name, string $data, ?int $length = null, int $digits = 72 ): string {
		return "\n" . $name . "\n" . sprintf( '%8d', $length ?? strlen( $data ) ) . "\n" . chunk_split( bin2hex( $data ), $digits, "\n" );
	}

	/**
	 * PNG `zTXt` chunk holding an ImageMagick raw profile.
	 *
	 * @param string       $name   Profile name.
	 * @param string       $data   Profile data.
	 * @param int|null     $length Length declared, or null for the true one.
	 * @param positive-int $digits Hex digits per line.
	 */
	public static function raw_profile( string $name, string $data, ?int $length = null, int $digits = 72 ): string {
		return self::ztxt( 'Raw profile type ' . $name, self::raw_profile_text( $name, $data, $length, $digits ) );
	}

	/**
	 * A WebP file (extended format): VP8X, the given chunks and image data.
	 *
	 * @param string ...$chunks RIFF chunks.
	 */
	public static function webp( string ...$chunks ): string {
		return self::webp_of( self::vp8x( 0, 1, 1 ), self::vp8l( 1, 1 ), ...$chunks );
	}

	/**
	 * A WebP file of exactly the given chunks.
	 *
	 * @param string ...$chunks RIFF chunks.
	 */
	public static function webp_of( string ...$chunks ): string {
		$body = implode( '', $chunks );

		return 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}

	/**
	 * A WebP `VP8X` chunk.
	 *
	 * @param int $flags  0x20 ICC, 0x10 alpha, 0x08 EXIF, 0x04 XMP, 0x02 animation.
	 * @param int $width  Canvas width.
	 * @param int $height Canvas height.
	 */
	public static function vp8x( int $flags, int $width, int $height ): string {
		return self::riff_chunk( 'VP8X', pack( 'V', $flags ) . self::u24( $width - 1 ) . self::u24( $height - 1 ) );
	}

	/**
	 * A lossy WebP `VP8 ` chunk: the header of a key frame with the image
	 * size, then a few bytes in place of the image data.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 */
	public static function vp8( int $width, int $height ): string {
		return self::riff_chunk( 'VP8 ', "\x10\x00\x00\x9D\x01\x2A" . pack( 'vv', $width, $height ) . 'pixel' );
	}

	/**
	 * A lossless WebP `VP8L` chunk: its header with the image size only.
	 *
	 * @param int  $width  Width.
	 * @param int  $height Height.
	 * @param bool $alpha  Whether it says the image has transparency.
	 */
	public static function vp8l( int $width, int $height, bool $alpha = false ): string {
		return self::riff_chunk( 'VP8L', "\x2F" . pack( 'V', ( $width - 1 ) | ( ( $height - 1 ) << 14 ) | ( $alpha ? 1 << 28 : 0 ) ) );
	}

	/**
	 * The `ANIM` chunk of an animated WebP, looping forever.
	 */
	public static function anim(): string {
		return self::riff_chunk( 'ANIM', str_repeat( "\x00", 6 ) );
	}

	/**
	 * An `ANMF` frame of an animated WebP, 100 ms long.
	 *
	 * @param int    $x      Left edge, even.
	 * @param int    $y      Top edge, even.
	 * @param int    $width  Frame width.
	 * @param int    $height Frame height.
	 * @param string $image  Image chunk of the frame.
	 */
	public static function anmf( int $x, int $y, int $width, int $height, string $image ): string {
		return self::riff_chunk( 'ANMF', self::u24( intdiv( $x, 2 ) ) . self::u24( intdiv( $y, 2 ) ) . self::u24( $width - 1 ) . self::u24( $height - 1 ) . self::u24( 100 ) . "\x00" . $image );
	}

	/**
	 * A little-endian 24-bit integer.
	 *
	 * @param int $value Value.
	 */
	private static function u24( int $value ): string {
		return substr( pack( 'V', $value ), 0, 3 );
	}

	/**
	 * A RIFF chunk, padded to an even length.
	 *
	 * @param string $fourcc Chunk identifier.
	 * @param string $data   Chunk data.
	 */
	public static function riff_chunk( string $fourcc, string $data ): string {
		return $fourcc . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) % 2 ? "\x00" : '' );
	}

	/**
	 * Removes every file written by file().
	 */
	public static function remove_files(): void {
		foreach ( self::$files as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture, no WordPress.
			}
		}

		self::$files = array();
	}
}
