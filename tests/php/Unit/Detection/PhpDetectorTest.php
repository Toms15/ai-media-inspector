<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use PHPUnit\Framework\TestCase;

/**
 * The PHP detector on files built in code: every container, every non-C2PA
 * signal, and hostile files.
 */
final class PhpDetectorTest extends TestCase {

	private const GUID = '0123456789ABCDEF0123456789ABCDEF';

	protected function tearDown(): void {
		F::remove_files();
	}

	private static function detect( string $bytes ): DetectionResult {
		return ( new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.2.3' ) )->detect( F::file( $bytes ) );
	}

	/**
	 * Each case: file bytes, expected status, expected container of the signal.
	 *
	 * @return array<string, array{string, Status, Container}>
	 */
	public static function digital_source_types(): array {
		$generated = F::xmp( 'trainedAlgorithmicMedia' );
		$edited    = F::xmp( 'compositeWithTrainedAlgorithmicMedia' );
		$main      = F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="' . self::GUID . '"', '' );
		$half      = intdiv( strlen( $edited ), 2 );

		return array(
			'jpeg app1, generated'     => array( F::jpeg( F::jpeg_xmp( $generated ) ), Status::Generated, Container::Xmp ),
			'jpeg app1, edited'        => array( F::jpeg( F::jpeg_xmp( $edited ) ), Status::Edited, Container::Xmp ),
			'jpeg extended xmp'        => array(
				F::jpeg(
					F::jpeg_xmp( $main ),
					F::jpeg_extended_xmp( self::GUID, strlen( $edited ), $half, substr( $edited, $half ) ),
					F::jpeg_extended_xmp( self::GUID, strlen( $edited ), 0, substr( $edited, 0, $half ) )
				),
				Status::Edited,
				Container::Xmp,
			),
			'png iTXt'                 => array( F::png( F::itxt( 'XML:com.adobe.xmp', $generated, false ) ), Status::Generated, Container::Xmp ),
			'png iTXt compressed'      => array( F::png( F::itxt( 'XML:com.adobe.xmp', $edited, true ) ), Status::Edited, Container::Xmp ),
			'webp XMP chunk'           => array( F::webp( F::riff_chunk( 'XMP ', $generated ) ), Status::Generated, Container::Xmp ),
			'heic xmp item in idat'    => array(
				F::heif(
					'heic',
					array(
						array(
							'type' => 'mime',
							'data' => $generated,
						),
					),
					1
				),
				Status::Generated,
				Container::Xmp,
			),
			'avif xmp item'            => array(
				F::heif(
					'avif',
					array(
						array(
							'type' => 'mime',
							'data' => $generated,
						),
					)
				),
				Status::Generated,
				Container::Xmp,
			),
			'heic xmp item after exif' => array(
				F::heif(
					'heic',
					array(
						array(
							'type' => 'Exif',
							'data' => F::heif_exif( F::tiff( 'iPhone' ) ),
						),
						array(
							'type' => 'mime',
							'data' => $edited,
						),
					)
				),
				Status::Edited,
				Container::Xmp,
			),
		);
	}

	/**
	 * Generated and edited via XMP, in every container that carries XMP.
	 *
	 * @dataProvider digital_source_types
	 *
	 * @param string    $bytes     File content.
	 * @param Status    $status    Expected status.
	 * @param Container $container Expected container.
	 */
	public function test_reads_the_digital_source_type_from_xmp( string $bytes, Status $status, Container $container ): void {
		$result = self::detect( $bytes );

		$this->assertSame( $status, $result->status );
		$this->assertSame( SignalKind::DigitalSourceType, $result->signals[0]->kind );
		$this->assertSame( $container, $result->signals[0]->container );
		$this->assertSame( Confidence::High, $result->signals[0]->confidence );
		$this->assertSame( C2paPresence::None, $result->c2pa_presence );
		$this->assertSame( SignatureState::Unsigned, $result->signature_state );
		$this->assertSame( '1.2.3', $result->detector_version );
	}

	public function test_a_non_ai_digital_source_type_is_kept_but_gives_no_marker(): void {
		$result = self::detect( F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ) ) );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( F::DST_URI . 'digitalCapture', $result->signals[0]->value );
	}

	/**
	 * Each case: file bytes, expected container of the generator signal.
	 *
	 * @return array<string, array{string, Container}>
	 */
	public static function generator_only(): array {
		return array(
			'jpeg exif software'    => array( F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney v6' ) ) ), Container::Exif ),
			'jpeg xmp creator tool' => array( F::jpeg( F::jpeg_xmp( F::xmp( null, 'Adobe Firefly' ) ) ), Container::Xmp ),
			'jpeg iptc program'     => array( F::jpeg( F::jpeg_iptc( F::iim( 2, 65, 'DALL-E 3' ) ) ), Container::Iptc ),
			'png eXIf'              => array( F::png( F::chunk( 'eXIf', F::tiff( 'Stable Diffusion' ) ) ), Container::Exif ),
			'png Software text'     => array( F::png( F::text( 'Software', 'NovelAI' ) ), Container::PngText ),
			'webp EXIF chunk'       => array( F::webp( F::riff_chunk( 'EXIF', F::tiff( 'Midjourney' ) ) ), Container::Exif ),
			'heic exif item'        => array(
				F::heif(
					'heic',
					array(
						array(
							'type' => 'Exif',
							'data' => F::heif_exif( F::tiff( 'ChatGPT' ) ),
						),
					)
				),
				Container::Exif,
			),
		);
	}

	/**
	 * A known generator name alone gives review, never generated.
	 *
	 * @dataProvider generator_only
	 *
	 * @param string    $bytes     File content.
	 * @param Container $container Expected container.
	 */
	public function test_a_known_generator_alone_gives_review( string $bytes, Container $container ): void {
		$result = self::detect( $bytes );

		$this->assertSame( Status::Review, $result->status );
		$this->assertCount( 1, $result->signals );
		$this->assertSame( SignalKind::KnownGenerator, $result->signals[0]->kind );
		$this->assertSame( $container, $result->signals[0]->container );
		$this->assertSame( Confidence::Low, $result->signals[0]->confidence );
		$this->assertNotNull( $result->tool );
	}

	public function test_reads_tool_and_creation_date_without_inventing_a_signal(): void {
		$result = self::detect( F::jpeg( F::jpeg_exif( F::tiff( 'GIMP 2.10', '2026:11:30 09:15:00' ) ) ) );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( array(), $result->signals );
		$this->assertSame( 'GIMP 2.10', $result->tool );
		$this->assertSame( '2026-11-30 09:15:00', $result->creation_date?->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Each case: file bytes, expected keyword recorded.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function generation_parameters(): array {
		$prompt = 'a secret prompt, Steps: 20, Sampler: Euler a, CFG scale: 7, Seed: 1';
		$graph  = '{"3":{"class_type":"KSampler","inputs":{"text":"a secret prompt"}}}';

		return array(
			'stable diffusion tEXt'        => array( F::png( F::text( 'parameters', $prompt ) ), 'parameters' ),
			'stable diffusion compressed'  => array( F::png( F::ztxt( 'parameters', $prompt ) ), 'parameters' ),
			'comfyui prompt compressed'    => array( F::png( F::ztxt( 'prompt', $graph ) ), 'prompt' ),
			'comfyui workflow iTXt zipped' => array( F::png( F::itxt( 'workflow', $graph, true ) ), 'workflow' ),
		);
	}

	/**
	 * PNG generation parameters give generated at medium confidence, and only
	 * their presence is recorded.
	 *
	 * @dataProvider generation_parameters
	 *
	 * @param string $bytes   File content.
	 * @param string $keyword Expected keyword.
	 */
	public function test_png_generation_parameters_are_recorded_as_present( string $bytes, string $keyword ): void {
		$result = self::detect( $bytes );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( SignalKind::GenerationParameters, $result->signals[0]->kind );
		$this->assertSame( Container::PngText, $result->signals[0]->container );
		$this->assertSame( Confidence::Medium, $result->signals[0]->confidence );
		$this->assertSame( $keyword, $result->signals[0]->value );
		$stored = array_merge( array( $result->tool, $result->error ), array_map( static fn( $s ) => $s->value, $result->signals ) );
		$this->assertStringNotContainsString( 'secret', implode( "\n", array_filter( $stored ) ) );
	}

	public function test_a_prompt_chunk_that_is_not_a_comfyui_graph_is_no_marker(): void {
		$this->assertSame( Status::NoMarker, self::detect( F::png( F::text( 'prompt', 'just a caption' ) ) )->status );
	}

	public function test_xmp_wins_over_png_parameters_and_both_are_kept(): void {
		$result = self::detect( F::png( F::text( 'parameters', 'x' ), F::itxt( 'XML:com.adobe.xmp', F::xmp( 'compositeWithTrainedAlgorithmicMedia' ), false ) ) );

		$this->assertSame( Status::Edited, $result->status );
		$this->assertCount( 2, $result->signals );
	}

	/**
	 * Each case: file bytes, expected status.
	 *
	 * @return array<string, array{string, Status}>
	 */
	public static function no_signal(): array {
		return array(
			'jpeg without metadata' => array( F::jpeg(), Status::NoMarker ),
			'png without metadata'  => array( F::png(), Status::NoMarker ),
			'webp without metadata' => array( F::webp(), Status::NoMarker ),
			'heif without items'    => array( F::heif( 'heic', array() ), Status::NoMarker ),
			'gif'                   => array( "GIF89a\x01\x00\x01\x00\x00\x00\x00;", Status::Unsupported ),
			'png text with bad crc' => array( F::png( substr( F::text( 'Software', 'Midjourney' ), 0, -1 ) . 'X' ), Status::NoMarker ),
		);
	}

	/**
	 * No metadata is no_marker (never "not AI"); another format is unsupported.
	 *
	 * @dataProvider no_signal
	 *
	 * @param string $bytes  File content.
	 * @param Status $status Expected status.
	 */
	public function test_files_without_a_marker( string $bytes, Status $status ): void {
		$result = self::detect( $bytes );

		$this->assertSame( $status, $result->status );
		$this->assertSame( array(), $result->signals );
		$this->assertNull( $result->error );
	}

	public function test_a_missing_file_is_an_error(): void {
		$detector = new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.2.3' );
		$result   = $detector->detect( sys_get_temp_dir() . '/aimi-missing-' . uniqid() . '.jpg' );

		$this->assertSame( Status::Error, $result->status );
		$this->assertNotNull( $result->error );
	}

	/**
	 * Each case: hostile file bytes.
	 *
	 * @return array<string, array{string}>
	 */
	public static function corrupt(): array {
		$png  = F::png( F::text( 'Software', 'x' ) );
		$tiff = F::tiff( 'Midjourney' );
		$xmp  = F::xmp( 'trainedAlgorithmicMedia' );
		$bomb = str_repeat( ' ', 6 * 1024 * 1024 );

		return array(
			'empty file'                        => array( '' ),
			'jpeg segment longer than the file' => array( "\xFF\xD8\xFF\xE1\xFF\xF0Exif\x00\x00" ),
			'jpeg segment length below 2'       => array( "\xFF\xD8\xFF\xE1\x00\x01" . str_repeat( "\x00", 16 ) ),
			'jpeg truncated before the scan'    => array( substr( F::jpeg( F::jpeg_xmp( $xmp ) ), 0, 40 ) ),
			'jpeg exif ifd offset past the end' => array( F::jpeg( F::jpeg_exif( substr( $tiff, 0, 4 ) . pack( 'N', 0x7FFFFFFF ) ) ) ),
			'jpeg exif value offset past end'   => array( F::jpeg( F::jpeg_exif( substr( $tiff, 0, 18 ) . pack( 'N', 9999 ) . substr( $tiff, 22 ) ) ) ),
			'jpeg iptc size past the segment'   => array( F::jpeg( F::segment( 0xED, "Photoshop 3.0\x00" . '8BIM' . pack( 'n', 0x0404 ) . "\x00\x00" . pack( 'N', 5000 ) . 'abc' ) ) ),
			'jpeg extended xmp out of range'    => array( F::jpeg( F::jpeg_xmp( self::main_xmp( false ) ), F::jpeg_extended_xmp( self::GUID, 10, 8, 'abcdef' ) ) ),
			'png chunk longer than the file'    => array( substr( $png, 0, 33 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $png, 37 ) ),
			'png truncated in a chunk'          => array( substr( $png, 0, -20 ) ),
			'webp walk stopped by its cap'      => array( F::webp( str_repeat( F::riff_chunk( 'ANMF', '' ), 16385 ), F::riff_chunk( 'XMP ', $xmp ) ) ),
			'heif walk stopped by its cap'      => array( F::heif( 'heic', array() ) . str_repeat( F::box( 'free', '' ), 1025 ) ),
			'heif iloc of unknown version'      => array(
				str_replace(
					'iloc' . chr( 0 ),
					'iloc' . chr( 3 ),
					F::heif(
						'avif',
						array(
							array(
								'type' => 'mime',
								'data' => $xmp,
							),
						)
					)
				),
			),
			'png zTXt truncated stream'         => array( F::png( F::chunk( 'zTXt', "Software\x00\x00" . substr( (string) gzcompress( 'Midjourney' ), 0, -6 ) ) ) ),
			'webp chunk longer than the riff'   => array( F::webp( 'EXIF' . pack( 'V', 0x00FFFFFF ) . 'MM' ) ),
			'heif box longer than the file'     => array( F::ftyp( 'heic', array( 'mif1' ) ) . pack( 'N', 0x00FFFFFF ) . 'meta' ),
			'heif extent past the end'          => array(
				substr(
					F::heif(
						'heic',
						array(
							array(
								'type' => 'Exif',
								'data' => F::heif_exif( $tiff ),
							),
						)
					),
					0,
					-10
				),
			),
			'png compressed xmp bomb'           => array( F::png( F::itxt( 'XML:com.adobe.xmp', $bomb, true ) ) ),
			'png zTXt bomb'                     => array( F::png( F::ztxt( 'Software', $bomb ) ) ),
			'xmp with an external entity'       => array( F::jpeg( F::jpeg_xmp( '<!DOCTYPE x [<!ENTITY e SYSTEM "http://example.com/">]><x>&e;</x>' ) ) ),
		);
	}

	/**
	 * False lengths, truncated structures and decompression bombs end the
	 * parse with error: no exception, no warning, no partial signal.
	 *
	 * @dataProvider corrupt
	 *
	 * @param string $bytes File content.
	 */
	public function test_corrupt_files_are_an_error( string $bytes ): void {
		$result = self::detect( $bytes );

		$this->assertSame( Status::Error, $result->status );
		$this->assertSame( array(), $result->signals );
		$this->assertNotNull( $result->error );
	}

	private static function main_xmp( bool $with_dst = true ): string {
		$dst = $with_dst ? '<Iptc4xmpExt:DigitalSourceType>' . F::DST_URI . 'trainedAlgorithmicMedia</Iptc4xmpExt:DigitalSourceType>' : '';

		return F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmpNote:HasExtendedXMP="' . self::GUID . '"', $dst );
	}

	public function test_damage_elsewhere_keeps_an_ai_signal_from_an_intact_container(): void {
		$tiff   = F::tiff( null, '2026:11:30 09:15:00' );
		$broken = substr( $tiff, 0, 18 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $tiff, 22 );
		$result = self::detect( F::jpeg( F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ), F::jpeg_exif( $broken ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertStringStartsWith( 'Partial read', (string) $result->error );
	}

	public function test_damage_with_no_ai_signal_is_an_error_never_no_marker(): void {
		$tiff   = F::tiff( 'GIMP' );
		$broken = substr( $tiff, 0, 18 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $tiff, 22 );
		$result = self::detect( F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ), F::jpeg_exif( $broken ) ) );

		$this->assertSame( Status::Error, $result->status );
		$this->assertCount( 1, $result->signals );
	}

	public function test_reads_an_extended_xmp_written_before_its_main_packet(): void {
		$extension = F::xmp( 'trainedAlgorithmicMedia' );
		$result    = self::detect( F::jpeg( F::jpeg_extended_xmp( self::GUID, strlen( $extension ), 0, $extension ), F::jpeg_xmp( self::main_xmp( false ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertNull( $result->error );
	}

	public function test_finds_the_extended_xmp_guid_in_any_form_the_parser_reads(): void {
		$main      = F::xmp_packet( 'xmlns:note="http://ns.adobe.com/xmp/note/"', '<note:HasExtendedXMP rdf:resource="' . self::GUID . '"/>' );
		$extension = F::xmp( 'trainedAlgorithmicMedia' );

		$found   = self::detect( F::jpeg( F::jpeg_xmp( $main ), F::jpeg_extended_xmp( self::GUID, strlen( $extension ), 0, $extension ) ) );
		$missing = self::detect( F::jpeg( F::jpeg_xmp( $main ) ) );

		$this->assertSame( Status::Generated, $found->status );
		$this->assertSame( Status::Error, $missing->status );
	}

	public function test_a_declared_extended_xmp_that_is_missing_is_damage(): void {
		$result = self::detect( F::jpeg( F::jpeg_xmp( self::main_xmp( false ) ) ) );

		$this->assertSame( Status::Error, $result->status );
		$this->assertNotNull( $result->error );
	}

	public function test_reads_image_resources_split_over_two_app13_segments(): void {
		$result = self::detect( F::jpeg( F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ), ...F::jpeg_iptc_split( F::iim( 2, 65, 'Midjourney' ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertNull( $result->error );
		$this->assertSame( Container::Iptc, $result->signals[1]->container );
	}

	/**
	 * Each case: file whose unused metadata is large.
	 *
	 * @return array<string, array{string}>
	 */
	public static function large_unused_metadata(): array {
		$decoy = str_repeat( 'x', 4 * 1024 * 1024 - 1 );
		$xmp   = array( F::jpeg_xmp( self::main_xmp() ) );
		foreach ( array( 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB' ) as $guid ) {
			foreach ( str_split( $decoy, 65000 ) as $i => $chunk ) {
				$xmp[] = F::jpeg_extended_xmp( $guid, strlen( $decoy ), 65000 * $i, $chunk );
			}
		}

		return array(
			'png 16 MiB Comment chunk'          => array( F::png( F::text( 'Comment', str_repeat( 'x', 16 * 1024 * 1024 ) ) ) ),
			'jpeg Extended XMP of unused GUIDs' => array( F::jpeg( ...$xmp ) ),
		);
	}

	/**
	 * Metadata the detector does not use is never held in memory.
	 *
	 * @dataProvider large_unused_metadata
	 *
	 * @param string $bytes File content.
	 */
	public function test_peak_memory_stays_bounded( string $bytes ): void {
		$path     = F::file( $bytes );
		$detector = new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.2.3' );
		unset( $bytes );
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$result = $detector->detect( $path );

		$this->assertLessThan( 2 * 1024 * 1024, memory_get_peak_usage() - $before );
		$this->assertNotSame( Status::Error, $result->status );
	}

	public function test_a_bomb_in_generation_parameters_inflates_only_their_head(): void {
		$path     = F::file( F::png( F::ztxt( 'parameters', str_repeat( 'a', 8 * 1024 * 1024 ) ) ) );
		$detector = new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.2.3' );
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$result = $detector->detect( $path );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertLessThan( 2 * 1024 * 1024, memory_get_peak_usage() - $before );
	}
}
