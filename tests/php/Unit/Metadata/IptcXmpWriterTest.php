<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Metadata;

use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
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
		$xmp  = F::jpeg_xmp( F::xmp( null ) );
		$jpeg = F::jpeg();
		$full = str_repeat( ' ', 65533 - 29 - strlen( F::xmp_packet( self::IPTC, '' ) ) - 4 ); // Fits now, not with the marker.

		return array(
			'JPEG length past the end'      => array( "\xFF\xD8\xFF\xE1\xFF\xF0abc", Refusal::Malformed ),
			'JPEG length below 2'           => array( "\xFF\xD8\xFF\xE1\x00\x01" . substr( $jpeg, 2 ), Refusal::Malformed ),
			'JPEG without image data'       => array( "\xFF\xD8" . F::segment( 0xE0, 'x' ) . "\xFF\xD9", Refusal::Malformed ),
			'DOCTYPE with an entity'        => array( F::jpeg( F::jpeg_xmp( '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x:xmpmeta xmlns:x="adobe:ns:meta/">&e;</x:xmpmeta>' ) ), Refusal::Malformed ),
			'XMP that is not XML'           => array( F::jpeg( F::jpeg_xmp( '<x:xmpmeta><rdf:RDF' ) ), Refusal::Malformed ),
			'Extended XMP segment'          => array( F::jpeg( $xmp, F::jpeg_extended_xmp( str_repeat( 'A', 32 ), 10, 0, 'abc' ) ), Refusal::ExtendedXmp ),
			'HasExtendedXMP'                => array( F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="ABC"', '' ) ) ), Refusal::ExtendedXmp ),
			'two JPEG packets'              => array( F::jpeg( $xmp, $xmp ), Refusal::MultiplePackets ),
			'two PNG packets'               => array( F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp( null ), false ), F::itxt( 'XML:com.adobe.xmp', F::xmp( null ), false ) ), Refusal::MultiplePackets ),
			'JPEG with JUMBF (C2PA)'        => array( F::jpeg( F::segment( 0xEB, "JP\x02\x11" . str_repeat( "\0", 8 ) ) ), Refusal::C2pa ),
			'PNG with caBX (C2PA)'          => array( F::png( F::chunk( 'caBX', 'jumb' ) ), Refusal::C2pa ),
			'Remote manifest reference'     => array( F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:dcterms="http://purl.org/dc/terms/" dcterms:provenance="https://example.com/m.c2pa"', '' ) ) ), Refusal::C2pa ),
			'PNG chunk length past the end' => array( "\x89PNG\r\n\x1A\n\x00\x00\xFF\xFFIHDR", Refusal::Malformed ),
			'PNG without IDAT'              => array( "\x89PNG\r\n\x1A\n" . F::chunk( 'IHDR', str_repeat( "\0", 13 ) ) . F::chunk( 'IEND', '' ), Refusal::Malformed ),
			'compressed iTXt past the cap'  => array( F::png( F::itxt( 'XML:com.adobe.xmp', str_repeat( ' ', IptcXmpWriter::MAX_PACKET + 1 ), true ) ), Refusal::TooLarge ),
			'corrupt compressed iTXt'       => array( F::png( F::chunk( 'iTXt', "XML:com.adobe.xmp\0\x01\x00\0\0" . 'not zlib at all' ) ), Refusal::Malformed ),
			'JPEG packet past 64 KB'        => array( F::jpeg( F::jpeg_xmp( F::xmp_packet( self::IPTC, $full ) ) ), Refusal::TooLarge ),
			'not an image'                  => array( 'GIF89a' . str_repeat( "\0", 20 ), Refusal::UnsupportedFormat ),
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
		$webp = F::file( F::webp() );

		try {
			( new IptcXmpWriter() )->prepare( $webp, $directory, IptcOrigin::Generated, null );
			$this->fail( 'WebP is refused.' );
		} catch ( WriteRefused $refusal ) {
			$this->assertSame( Refusal::UnsupportedFormat, $refusal->reason );
			$this->assertSame( 'WebP', $refusal->format );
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
	 * @param string      $bytes  Image.
	 * @param IptcOrigin  $origin Origin.
	 * @param string|null $name   AI system name.
	 * @return string|false The new image, or false when nothing changed.
	 */
	private static function mark( string $bytes, IptcOrigin $origin, ?string $name ): string|false {
		$input  = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$output = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		self::assertIsResource( $input );
		self::assertIsResource( $output );
		fwrite( $input, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream.

		$changed = ( new IptcXmpWriter() )->mark( $input, $output, $origin, $name );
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
	 * @param string      $bytes  Image.
	 * @param IptcOrigin  $origin Origin.
	 * @param string|null $name   AI system name.
	 */
	private static function refusal( string $bytes, IptcOrigin $origin, ?string $name ): WriteRefused {
		try {
			self::mark( $bytes, $origin, $name );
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
