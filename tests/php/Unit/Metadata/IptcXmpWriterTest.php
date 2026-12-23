<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Metadata;

use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Detection\WebpReader;
use AiMediaInspector\Domain\IptcOrigin;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Metadata\IptcXmpWriter;
use AiMediaInspector\Metadata\Refusal;
use AiMediaInspector\Metadata\WriteRefused;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use PHPUnit\Framework\TestCase;

/**
 * Marker writing at the byte level, on fixtures built in code (ADR 0018).
 */
final class IptcXmpWriterTest extends TestCase {

	private const IPTC = 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"';

	protected function tearDown(): void {
		F::remove_files();
	}

	public function test_adds_the_marker_to_a_jpeg_after_exif_and_the_detector_reads_it(): void {
		$exif  = F::jpeg_exif( F::tiff( 'Camera' ) );
		$empty = F::segment( 0xFE, '' ); // A valid comment segment of length 2.
		$out   = self::mark( F::jpeg( F::segment( 0xE0, "JFIF\0\x01\x02" ), $exif, $empty, F::segment( 0xDB, str_repeat( "\x01", 65 ) ) ), IptcOrigin::Edited, 'Firefly <&"> ✓' );

		$this->assertIsString( $out );
		$xmp = strpos( $out, "\xFF\xE1", 2 + 11 + strlen( $exif ) - 1 );
		$this->assertSame( 2 + 11 + strlen( $exif ), $xmp, 'The new segment follows APP0 and Exif, before the tables.' );
		$this->assertStringContainsString( '<?xpacket begin=', $out );
		$this->assertStringContainsString( '<?xpacket end="w"?>', $out );
		$this->assertStringNotContainsString( '<?xml', $out, 'No XML declaration inside the packet.' );
		$this->assertStringContainsString( 'AISystemUsed="Firefly &lt;&amp;&quot;&gt; ✓"', $out, 'The name is escaped as XML.' );

		$this->assertSame( Status::Edited, self::detect( $out )->status );
	}

	public function test_adds_the_marker_to_an_existing_packet_and_keeps_its_other_properties(): void {
		$packet = F::xmp_packet( self::IPTC . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmp:CreatorTool="Editor"', '<dc:creator><rdf:Seq><rdf:li>Ada</rdf:li></rdf:Seq></dc:creator>' );
		$out    = (string) self::mark( F::jpeg( F::jpeg_xmp( $packet ) ), IptcOrigin::Generated, 'Générateur' );

		$this->assertStringContainsString( 'xmp:CreatorTool="Editor"', $out );
		$this->assertStringContainsString( 'AISystemUsed="Générateur"', $out, 'Non-ASCII names stay UTF-8.' );
		$this->assertStringContainsString( '<rdf:li>Ada</rdf:li>', $out );
		$this->assertSame( 1, substr_count( $out, 'http://ns.adobe.com/xap/1.0/' . "\0" ), 'One packet, replaced in place.' );
		$this->assertSame( Status::Generated, self::detect( $out )->status );

		// Only an https URI in dcterms:provenance is a Remote manifest reference (ADR 0010).
		$text = F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:dcterms="http://purl.org/dc/terms/" dcterms:provenance="Scanned from a print"', '' ) ) );
		$this->assertIsString( self::mark( $text, IptcOrigin::Generated, null ) );
		$dcterms  = 'xmlns:dcterms="http://purl.org/dc/terms/"';
		$resource = F::jpeg( F::jpeg_xmp( F::xmp_packet( $dcterms, '<dcterms:provenance rdf:resource="https://example.com/m.c2pa"/>' ) ) );
		$this->assertSame( Refusal::C2pa, self::refusal( $resource, IptcOrigin::Generated, null )->reason, 'rdf:resource form.' );
		$bag = F::jpeg( F::jpeg_xmp( F::xmp_packet( $dcterms, '<dcterms:provenance><rdf:Bag><rdf:li>A print</rdf:li><rdf:li>https://example.com/m.c2pa</rdf:li></rdf:Bag></dcterms:provenance>' ) ) );
		$this->assertSame( Refusal::C2pa, self::refusal( $bag, IptcOrigin::Generated, null )->reason, 'A valid URI after free text in a Bag.' );
	}

	public function test_png_gets_an_itxt_chunk_before_idat_or_in_place_of_the_old_one_anywhere(): void {
		$fresh = (string) self::mark( F::png(), IptcOrigin::Generated, 'Midjourney' );
		$this->assertLessThan( strpos( $fresh, 'IDAT' ), strpos( $fresh, 'iTXtXML:com.adobe.xmp' ) );
		$this->assertSame( Status::Generated, self::detect( $fresh )->status );

		// XMP after IDAT is allowed: it is replaced where it is, not refused as a second packet.
		$late = F::png();
		$late = substr( $late, 0, -12 ) . F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( self::IPTC, '' ), true ) . substr( $late, -12 );
		$out  = (string) self::mark( $late, IptcOrigin::Edited, null );
		$this->assertSame( 1, substr_count( $out, 'XML:com.adobe.xmp' ) );
		$this->assertGreaterThan( strpos( $out, 'IDAT' ), strpos( $out, 'XML:com.adobe.xmp' ) );
		$this->assertSame( Status::Edited, self::detect( $out )->status );
	}

	/**
	 * WebP layouts: the chunks of the image, then the chunks expected before
	 * and after the `XMP ` chunk written.
	 *
	 * @return array<string, array{list<string>, list<string>, list<string>}>
	 */
	public static function webps(): array {
		$vp8    = F::vp8( 4, 3 );
		$icc    = F::riff_chunk( 'ICCP', 'icc' );
		$alph   = F::riff_chunk( 'ALPH', "\x00abc" );
		$exif   = F::riff_chunk( 'EXIF', F::tiff( 'Camera' ) );
		$other  = F::riff_chunk( 'ABCD', 'unknown' );
		$old    = F::riff_chunk( 'XMP ', F::xmp( null ) );
		$frames = array( F::anim(), F::anmf( 0, 0, 4, 4, F::vp8l( 4, 4 ) ), F::anmf( 2, 2, 2, 2, F::vp8( 2, 2 ) ) );

		return array(
			'simple, lossy'                         => array( array( $vp8 ), array( F::vp8x( 0x04, 4, 3 ), $vp8 ), array() ),
			'simple, lossless'                      => array( array( F::vp8l( 300, 2 ) ), array( F::vp8x( 0x04, 300, 2 ), F::vp8l( 300, 2 ) ), array() ),
			'simple, lossless with alpha'           => array( array( F::vp8l( 16384, 16384, true ) ), array( F::vp8x( 0x14, 16384, 16384 ), F::vp8l( 16384, 16384, true ) ), array() ),
			'simple, lossy with scaling bits'       => array( array( F::vp8( 0x4000 | 4, 0xC000 | 3 ) ), array( F::vp8x( 0x04, 4, 3 ), F::vp8( 0x4000 | 4, 0xC000 | 3 ) ), array() ),
			'extended, no metadata'                 => array( array( F::vp8x( 0, 4, 3 ), $vp8 ), array( F::vp8x( 0x04, 4, 3 ), $vp8 ), array() ),
			'extended, ICC, alpha and EXIF'         => array( array( F::vp8x( 0x38, 4, 3 ), $icc, $alph, $vp8, $exif ), array( F::vp8x( 0x3C, 4, 3 ), $icc, $alph, $vp8, $exif ), array() ),
			'extended, reserved bits stay'          => array( array( F::vp8x( 0xABCDEFC1, 4, 3 ), $vp8 ), array( F::vp8x( 0xABCDEFC5, 4, 3 ), $vp8 ), array() ),
			'extended, an unknown chunk at the end' => array( array( F::vp8x( 0x08, 4, 3 ), $vp8, $exif, $other ), array( F::vp8x( 0x0C, 4, 3 ), $vp8, $exif ), array( $other ) ),
			'extended, XMP replaced where it is'    => array( array( F::vp8x( 0x0C, 4, 3 ), $vp8, $old, $exif ), array( F::vp8x( 0x0C, 4, 3 ), $vp8 ), array( $exif ) ),
			'extended, XMP without its flag'        => array( array( F::vp8x( 0, 4, 3 ), $vp8, $old ), array( F::vp8x( 0x04, 4, 3 ), $vp8 ), array() ),
			'animated'                              => array( array( F::vp8x( 0x12, 4, 4 ), ...$frames ), array( F::vp8x( 0x16, 4, 4 ), ...$frames ), array() ),
		);
	}

	/**
	 * Everything but the XMP, its flag and the RIFF size stays byte for byte,
	 * with an XMP of even and of odd length.
	 *
	 * @dataProvider webps
	 *
	 * @param string[] $chunks Chunks of the image.
	 * @param string[] $before Chunks expected before the XMP.
	 * @param string[] $after  Chunks expected after it.
	 */
	public function test_webp_gets_an_xmp_chunk_and_keeps_every_other_byte( array $chunks, array $before, array $after ): void {
		$parities = array();
		foreach ( array( array( IptcOrigin::Generated, 'Tool' ), array( IptcOrigin::Generated, 'Tools' ), array( IptcOrigin::Edited, 'Tool' ) ) as [ $origin, $name ] ) {
			$out    = (string) self::mark( F::webp_of( ...$chunks ), $origin, $name );
			$from   = (int) strpos( $out, '<?xpacket begin=' );
			$until  = strpos( $out, '<?xpacket end="w"?>', $from ) + strlen( '<?xpacket end="w"?>' );
			$packet = substr( $out, $from, $until - $from );

			$this->assertSame( bin2hex( F::webp_of( ...$before, ...array( F::riff_chunk( 'XMP ', $packet ) ), ...$after ) ), bin2hex( $out ) );
			$this->assertStringContainsString( 'AISystemUsed="' . $name . '"', $packet );
			$this->assertSame( IptcOrigin::Edited === $origin ? Status::Edited : Status::Generated, self::detect( $out )->status );
			$this->assertFalse( self::mark( $out, $origin, $name ), 'Marked already: nothing to write.' );

			$parities[ strlen( $packet ) % 2 ] = true;
		}
		$this->assertCount( 2, $parities, 'Even and odd packets.' );
	}

	public function test_webp_follows_the_rules_of_the_existing_values(): void {
		$with = static fn( string $xmp ): string => F::webp_of( F::vp8x( 0x04, 4, 3 ), F::vp8( 4, 3 ), F::riff_chunk( 'XMP ', $xmp ) );

		$this->assertFalse( self::mark( $with( F::xmp( 'trainedAlgorithmicMedia' ) ), IptcOrigin::Generated, null ) );
		$this->assertSame( Refusal::DifferentSourceType, self::refusal( $with( F::xmp( 'digitalCapture' ) ), IptcOrigin::Generated, null )->reason );
		$out = (string) self::mark( $with( F::xmp_packet( 'xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmp:CreatorTool="Editor"', '' ) ), IptcOrigin::Generated, null );
		$this->assertStringContainsString( 'xmp:CreatorTool="Editor"', $out );
	}

	public function test_a_simple_webp_must_have_the_size_wordpress_recorded(): void {
		$simple = F::webp_of( F::vp8( 4, 3 ) );
		$this->assertIsString( self::mark( $simple, IptcOrigin::Generated, null, array( 4, 3 ) ) );
		foreach ( array( array( 5, 3 ), array( 4, 2 ), array( 3, 4 ) ) as $recorded ) {
			$refusal = self::refusal( $simple, IptcOrigin::Generated, null, $recorded );
			$this->assertSame( array( Refusal::SizeMismatch, 'WebP' ), array( $refusal->reason, $refusal->format ) );
		}
	}

	public function test_webp_limits_on_the_packet_and_on_the_chunks(): void {
		$padded = static fn( int $length ): string => F::webp_of( F::vp8x( 0x04, 4, 3 ), F::vp8( 4, 3 ), F::riff_chunk( 'XMP ', str_pad( F::xmp( null ), $length ) ) );
		$this->assertIsString( self::mark( $padded( IptcXmpWriter::MAX_PACKET ), IptcOrigin::Generated, null ) );
		$this->assertSame( Refusal::TooLarge, self::refusal( $padded( IptcXmpWriter::MAX_PACKET + 1 ), IptcOrigin::Generated, null )->reason );

		// VP8X and the image, then empty chunks up to one below the Detector's cap: the XMP is the last it reads.
		$chunks = static fn( int $count ): string => F::webp_of( F::vp8x( 0, 4, 3 ), str_repeat( F::riff_chunk( 'ABCD', '' ), $count - 3 ), F::vp8( 4, 3 ) );
		$out    = (string) self::mark( $chunks( WebpReader::MAX_CHUNKS ), IptcOrigin::Generated, null );
		$this->assertSame( Status::Generated, self::detect( $out )->status );
		$this->assertSame( Refusal::Malformed, self::refusal( $chunks( WebpReader::MAX_CHUNKS + 1 ), IptcOrigin::Generated, null )->reason );
	}

	public function test_the_same_values_already_present_change_nothing(): void {
		$uri  = IptcOrigin::Generated->uri();
		$file = F::jpeg( F::jpeg_xmp( F::xmp_packet( self::IPTC, '<Iptc4xmpExt:DigitalSourceType>' . $uri . '/</Iptc4xmpExt:DigitalSourceType><Iptc4xmpExt:AISystemUsed>DALL-E</Iptc4xmpExt:AISystemUsed>' ) ) );

		$this->assertFalse( self::mark( $file, IptcOrigin::Generated, null ) );
		$this->assertFalse( self::mark( $file, IptcOrigin::Generated, ' DALL-E ' ) );

		// Only the missing name is added; the existing type stays as it was.
		$no_name = F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( self::IPTC . ' Iptc4xmpExt:DigitalSourceType="digsrctype:trainedAlgorithmicMedia"', '' ), false ) );
		$out     = (string) self::mark( $no_name, IptcOrigin::Generated, 'DALL-E' );
		$this->assertStringContainsString( 'DigitalSourceType="digsrctype:trainedAlgorithmicMedia"', $out );
		$this->assertStringContainsString( 'AISystemUsed="DALL-E"', $out );
	}

	public function test_a_different_value_is_refused_and_shown(): void {
		$capture = F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ) );
		$refusal = self::refusal( $capture, IptcOrigin::Generated, null );
		$this->assertSame( Refusal::DifferentSourceType, $refusal->reason );
		$this->assertSame( 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture', $refusal->existing );

		$named   = F::jpeg( F::jpeg_xmp( F::xmp_packet( self::IPTC, '<Iptc4xmpExt:AISystemUsed>Stable Diffusion</Iptc4xmpExt:AISystemUsed>' ) ) );
		$refusal = self::refusal( $named, IptcOrigin::Edited, 'Firefly' );
		$this->assertSame( Refusal::DifferentAiSystem, $refusal->reason );
		$this->assertSame( 'Stable Diffusion', $refusal->existing );
		$this->assertIsString( self::mark( $named, IptcOrigin::Edited, null ), 'Without a name the existing one is no conflict.' );
	}

	/**
	 * Hostile or ambiguous files: refused, never a warning.
	 *
	 * @return array<string, array{string, Refusal}>
	 */
	public static function refused(): array {
		$xmp      = F::jpeg_xmp( F::xmp( null ) );
		$jpeg     = F::jpeg();
		$anmf     = F::anmf( 0, 0, 4, 4, F::vp8l( 4, 4 ) );
		$webp_xmp = F::riff_chunk( 'XMP ', F::xmp( null ) );
		$full     = str_repeat( ' ', 65533 - 29 - strlen( F::xmp_packet( self::IPTC, '' ) ) - 4 ); // Fits now, not with the marker.

		return array(
			'JPEG length past the end'       => array( "\xFF\xD8\xFF\xE1\xFF\xF0abc", Refusal::Malformed ),
			'JPEG length below 2'            => array( "\xFF\xD8\xFF\xE1\x00\x01" . substr( $jpeg, 2 ), Refusal::Malformed ),
			'JPEG without image data'        => array( "\xFF\xD8" . F::segment( 0xE0, 'x' ) . "\xFF\xD9", Refusal::Malformed ),
			'DOCTYPE with an entity'         => array( F::jpeg( F::jpeg_xmp( '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x:xmpmeta xmlns:x="adobe:ns:meta/">&e;</x:xmpmeta>' ) ), Refusal::Malformed ),
			'XMP that is not XML'            => array( F::jpeg( F::jpeg_xmp( '<x:xmpmeta><rdf:RDF' ) ), Refusal::Malformed ),
			'Extended XMP segment'           => array( F::jpeg( $xmp, F::jpeg_extended_xmp( str_repeat( 'A', 32 ), 10, 0, 'abc' ) ), Refusal::ExtendedXmp ),
			'HasExtendedXMP'                 => array( F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="ABC"', '' ) ) ), Refusal::ExtendedXmp ),
			'two JPEG packets'               => array( F::jpeg( $xmp, $xmp ), Refusal::MultiplePackets ),
			'two PNG packets'                => array( F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp( null ), false ), F::itxt( 'XML:com.adobe.xmp', F::xmp( null ), false ) ), Refusal::MultiplePackets ),
			'JPEG with JUMBF (C2PA)'         => array( F::jpeg( F::segment( 0xEB, "JP\x02\x11" . str_repeat( "\0", 8 ) ) ), Refusal::C2pa ),
			'PNG with caBX (C2PA)'           => array( F::png( F::chunk( 'caBX', 'jumb' ) ), Refusal::C2pa ),
			'Remote manifest reference'      => array( F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:dcterms="http://purl.org/dc/terms/" dcterms:provenance="https://example.com/m.c2pa"', '' ) ) ), Refusal::C2pa ),
			'PNG chunk length past the end'  => array( "\x89PNG\r\n\x1A\n\x00\x00\xFF\xFFIHDR", Refusal::Malformed ),
			'PNG without IDAT'               => array( "\x89PNG\r\n\x1A\n" . F::chunk( 'IHDR', str_repeat( "\0", 13 ) ) . F::chunk( 'IEND', '' ), Refusal::Malformed ),
			'compressed iTXt past the cap'   => array( F::png( F::itxt( 'XML:com.adobe.xmp', str_repeat( ' ', IptcXmpWriter::MAX_PACKET + 1 ), true ) ), Refusal::TooLarge ),
			'corrupt compressed iTXt'        => array( F::png( F::chunk( 'iTXt', "XML:com.adobe.xmp\0\x01\x00\0\0" . 'not zlib at all' ) ), Refusal::Malformed ),
			'JPEG packet past 64 KB'         => array( F::jpeg( F::jpeg_xmp( F::xmp_packet( self::IPTC, $full ) ) ), Refusal::TooLarge ),
			'WebP RIFF size past the end'    => array( substr( F::webp(), 0, -2 ), Refusal::Malformed ),
			'WebP bytes after the RIFF'      => array( F::webp() . "\0\0", Refusal::Malformed ),
			'WebP cut in the RIFF header'    => array( "RIFF\x04\0\0\0WEB", Refusal::UnsupportedFormat ),
			'WebP without chunks'            => array( F::webp_of(), Refusal::Malformed ),
			'WebP chunk past the RIFF'       => array( F::webp_of( F::vp8x( 0, 4, 3 ), 'VP8 ' . pack( 'V', 0xFFFFFFFF ) . 'x' ), Refusal::Malformed ),
			'WebP chunk without its padding' => array( F::webp_of( substr( F::vp8( 4, 3 ), 0, -1 ) ), Refusal::Malformed ),
			'WebP cut in a chunk header'     => array( F::webp_of( F::vp8( 4, 3 ), 'EXIF' ), Refusal::Malformed ),
			'WebP without an image'          => array( F::webp_of( F::vp8x( 0, 4, 3 ) ), Refusal::Malformed ),
			'WebP with two images'           => array( F::webp_of( F::vp8x( 0, 4, 3 ), F::vp8( 4, 3 ), F::vp8( 4, 3 ) ), Refusal::Malformed ),
			'simple WebP with EXIF'          => array( F::webp_of( F::vp8( 4, 3 ), F::riff_chunk( 'EXIF', F::tiff( null ) ) ), Refusal::Malformed ),
			'WebP VP8X too short'            => array( F::webp_of( F::riff_chunk( 'VP8X', str_repeat( "\0", 8 ) ), F::vp8( 1, 1 ) ), Refusal::Malformed ),
			'WebP VP8X too long'             => array( F::webp_of( F::riff_chunk( 'VP8X', str_repeat( "\0", 12 ) ), F::vp8( 1, 1 ) ), Refusal::Malformed ),
			'WebP VP8X not first'            => array( F::webp_of( F::vp8( 4, 3 ), F::vp8x( 0, 4, 3 ) ), Refusal::Malformed ),
			'WebP with two VP8X'             => array( F::webp_of( F::vp8x( 0, 4, 3 ), F::vp8x( 0, 4, 3 ), F::vp8( 4, 3 ) ), Refusal::Malformed ),
			'WebP canvas of another width'   => array( F::webp_of( F::vp8x( 0, 5, 3 ), F::vp8( 4, 3 ) ), Refusal::Malformed ),
			'WebP canvas of another height'  => array( F::webp_of( F::vp8x( 0, 4, 4 ), F::vp8l( 4, 3 ) ), Refusal::Malformed ),
			'WebP animated without flag'     => array( F::webp_of( F::vp8x( 0, 4, 4 ), F::anim(), $anmf ), Refusal::Malformed ),
			'WebP animated without ANIM'     => array( F::webp_of( F::vp8x( 0x02, 4, 4 ), $anmf ), Refusal::Malformed ),
			'WebP animated without frames'   => array( F::webp_of( F::vp8x( 0x02, 4, 4 ), F::anim() ), Refusal::Malformed ),
			'WebP animated with an image'    => array( F::webp_of( F::vp8x( 0x02, 4, 4 ), F::anim(), $anmf, F::vp8( 4, 4 ) ), Refusal::Malformed ),
			'WebP frame past the canvas'     => array( F::webp_of( F::vp8x( 0x02, 4, 4 ), F::anim(), F::anmf( 2, 0, 3, 4, F::vp8l( 3, 4 ) ) ), Refusal::Malformed ),
			'WebP frame below the canvas'    => array( F::webp_of( F::vp8x( 0x02, 4, 4 ), F::anim(), F::anmf( 0, 2, 4, 3, F::vp8l( 4, 3 ) ) ), Refusal::Malformed ),
			'WebP frame too short'           => array( F::webp_of( F::vp8x( 0x02, 4, 4 ), F::anim(), F::riff_chunk( 'ANMF', str_repeat( "\0", 14 ) ) ), Refusal::Malformed ),
			'WebP VP8 too short'             => array( F::webp_of( F::riff_chunk( 'VP8 ', "\x10\0\0\x9D\x01\x2A\x04\0" ) ), Refusal::Malformed ),
			'WebP VP8 not a key frame'       => array( F::webp_of( F::riff_chunk( 'VP8 ', "\x11\0\0\x9D\x01\x2A\x04\0\x03\0" ) ), Refusal::Malformed ),
			'WebP VP8 without start code'    => array( F::webp_of( F::riff_chunk( 'VP8 ', "\x10\0\0\x9D\x01\x2B\x04\0\x03\0" ) ), Refusal::Malformed ),
			'WebP VP8 of no width'           => array( F::webp_of( F::vp8( 0, 3 ) ), Refusal::Malformed ),
			'WebP VP8 of no height'          => array( F::webp_of( F::vp8( 4, 0 ) ), Refusal::Malformed ),
			'WebP VP8L too short'            => array( F::webp_of( F::riff_chunk( 'VP8L', "\x2F\0\0\0" ) ), Refusal::Malformed ),
			'WebP VP8L without signature'    => array( F::webp_of( F::riff_chunk( 'VP8L', "\x2E\0\0\0\0" ) ), Refusal::Malformed ),
			'WebP VP8L of another version'   => array( F::webp_of( F::riff_chunk( 'VP8L', "\x2F\0\0\0\x20" ) ), Refusal::Malformed ),
			'WebP XMP that is not XML'       => array( F::webp( F::riff_chunk( 'XMP ', '<x:xmpmeta><rdf:RDF' ) ), Refusal::Malformed ),
			'two WebP packets'               => array( F::webp( $webp_xmp, $webp_xmp ), Refusal::MultiplePackets ),
			'WebP with C2PA'                 => array( F::webp( F::riff_chunk( 'C2PA', 'jumb' ) ), Refusal::C2pa ),
			'simple WebP with C2PA'          => array( F::webp_of( F::vp8( 4, 3 ), F::riff_chunk( 'C2PA', 'jumb' ) ), Refusal::C2pa ),
			'not an image'                   => array( 'GIF89a' . str_repeat( "\0", 20 ), Refusal::UnsupportedFormat ),
		);
	}

	/**
	 * Each hostile file is refused with its reason.
	 *
	 * @dataProvider refused
	 *
	 * @param string  $bytes  Image.
	 * @param Refusal $reason Expected reason.
	 */
	public function test_refuses_without_a_warning( string $bytes, Refusal $reason ): void {
		$this->assertSame( $reason, self::refusal( $bytes, IptcOrigin::Generated, 'Tool' )->reason );
	}

	public function test_prepare_names_an_unsupported_format_and_leaves_no_file_behind(): void {
		$directory = sys_get_temp_dir() . '/aimi-writer-' . bin2hex( random_bytes( 4 ) );
		mkdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test fixture, no WordPress.
		$avif = F::file( F::heif( 'avif', array() ) );

		try {
			( new IptcXmpWriter() )->prepare( $avif, $directory, IptcOrigin::Generated, null );
			$this->fail( 'AVIF is refused.' );
		} catch ( WriteRefused $refusal ) {
			$this->assertSame( Refusal::UnsupportedFormat, $refusal->reason );
			$this->assertSame( 'AVIF', $refusal->format );
		}

		$broken = F::file( F::jpeg( F::jpeg_xmp( F::xmp( null ) ), F::jpeg_xmp( F::xmp( null ) ) ) );
		try {
			( new IptcXmpWriter() )->prepare( $broken, $directory, IptcOrigin::Generated, null );
			$this->fail( 'Two packets are refused.' );
		} catch ( WriteRefused $refusal ) {
			$this->assertSame( 'JPEG', $refusal->format );
		}

		$jpeg = F::file( F::jpeg() );
		$temp = ( new IptcXmpWriter() )->prepare( $jpeg, $directory, IptcOrigin::Generated, null );
		$this->assertIsString( $temp );
		$this->assertSame( fileperms( $jpeg ) & 0777, fileperms( $temp ) & 0777 );
		$this->assertSame( F::jpeg(), file_get_contents( $jpeg ), 'The source is never changed.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
		unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.

		$this->assertSame( array( '.', '..' ), scandir( $directory ), 'No temporary file is left after a refusal.' );
		rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
	}

	/**
	 * Marks $bytes in memory.
	 *
	 * @param string               $bytes  Image.
	 * @param IptcOrigin           $origin Origin.
	 * @param string|null          $name   AI system name.
	 * @param array{int, int}|null $recorded Width and height WordPress recorded.
	 * @return string|false The new image, or false when nothing changed.
	 */
	private static function mark( string $bytes, IptcOrigin $origin, ?string $name, ?array $recorded = null ): string|false {
		$input  = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$output = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		self::assertIsResource( $input );
		self::assertIsResource( $output );
		fwrite( $input, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream.

		$changed = ( new IptcXmpWriter() )->mark( $input, $output, $origin, $name, $recorded );
		rewind( $output );
		$out = (string) stream_get_contents( $output );
		if ( ! $changed ) {
			self::assertSame( '', $out, 'Nothing is written when nothing changes.' );
		}

		return $changed ? $out : false;
	}

	/**
	 * The refusal of marking $bytes.
	 *
	 * @param string               $bytes  Image.
	 * @param IptcOrigin           $origin Origin.
	 * @param string|null          $name   AI system name.
	 * @param array{int, int}|null $recorded Width and height WordPress recorded.
	 */
	private static function refusal( string $bytes, IptcOrigin $origin, ?string $name, ?array $recorded = null ): WriteRefused {
		try {
			self::mark( $bytes, $origin, $name, $recorded );
		} catch ( WriteRefused $refusal ) {
			return $refusal;
		}
		self::fail( 'The file was not refused.' );
	}

	/**
	 * What the plugin's own Detector reads in $bytes.
	 *
	 * @param string $bytes Image.
	 */
	private static function detect( string $bytes ): \AiMediaInspector\Domain\DetectionResult {
		return ( new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.0.0' ) )->detect( F::file( $bytes ) );
	}
}
