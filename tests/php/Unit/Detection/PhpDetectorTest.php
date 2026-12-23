<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use PHPUnit\Framework\TestCase;

/**
 * What the shared fixture corpus cannot hold (CorpusTest covers every file
 * case): the versions a result records, a missing file, which damage is
 * reported, and files too large to commit that check memory stays bounded.
 */
final class PhpDetectorTest extends TestCase {

	private const GUID = '0123456789ABCDEF0123456789ABCDEF';

	protected function tearDown(): void {
		F::remove_files();
	}

	private static function detector(): PhpDetector {
		return new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.2.3' );
	}

	public function test_records_the_detector_version_and_the_rules_version(): void {
		$result = self::detector()->detect( F::file( F::jpeg( F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ) ) ) );

		$this->assertSame( '1.2.3', $result->detector_version );
		$this->assertSame( PhpDetector::RULES_VERSION, $result->rules_version );
	}

	public function test_a_missing_file_is_an_error(): void {
		$result = self::detector()->detect( sys_get_temp_dir() . '/aimi-missing-' . uniqid() . '.jpg' );

		$this->assertSame( Status::Error, $result->status );
		$this->assertNotNull( $result->error );
		$this->assertSame( PhpDetector::RULES_VERSION, $result->rules_version );
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 */
	public function test_the_damage_that_stopped_the_walk_is_the_one_reported(): void {
		$main   = F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="' . self::GUID . '"', '' );
		$result = self::detector()->detect( F::file( "\xFF\xD8" . F::jpeg_xmp( $main ) . "\xFF\xE0\xFF\xF0abc" ) );

		$this->assertSame( 'A JPEG segment has a false length.', $result->error );
	}

	/**
	 * Each case: corpus file with something in its XMP past a cap, message.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function xmp_past_a_cap(): array {
		$attributes = 'An XMP element has more attributes than the analysis limit.';
		$markup     = 'An XMP comment, CDATA section or processing instruction is longer than the analysis limit.';
		$namespace  = 'An XMP namespace URI is longer than the analysis limit.';

		return array(
			'namespace URI'               => array( 'jpeg/xmp-namespace-uri-1025.jpg', $namespace ),
			'namespace URI in a value'    => array( 'jpeg/xmp-namespace-uri-in-value.jpg', $namespace ),
			'attributes'                  => array( 'jpeg/xmp-attributes-1025.jpg', $attributes ),
			'attributes and declarations' => array( 'jpeg/xmp-attributes-1025-xmlns.jpg', $attributes ),
			'declarations'                => array( 'jpeg/xmp-declarations-1025.jpg', 'The XMP metadata declares more namespaces than the analysis limit.' ),
			'">" in values'               => array( 'jpeg/xmp-value-gt-1025.jpg', "An XMP element has more '>' in its values than the analysis limit." ),
			'comment'                     => array( 'png/xmp-comment-over-cap.png', $markup ),
			'CDATA section'               => array( 'png/xmp-cdata-over-cap.png', $markup ),
			'processing instruction'      => array( 'png/xmp-instruction-over-cap.png', $markup ),
			'reserved instructions'       => array( 'jpeg/xmp-reserved-instructions-1025.jpg', 'The XMP metadata has more XML processing instructions than the analysis limit.' ),
		);
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 *
	 * @dataProvider xmp_past_a_cap
	 *
	 * @param string $file    Corpus path.
	 * @param string $message Expected error.
	 */
	public function test_each_xmp_cap_has_its_own_message( string $file, string $message ): void {
		$this->assertSame( $message, self::detector()->detect( __DIR__ . '/../../../corpus/' . $file )->error );
	}

	public function test_too_many_compressed_png_parameters_have_their_own_message(): void {
		$this->assertSame( 'The PNG has more compressed generation parameters than the analysis limit.', self::detector()->detect( __DIR__ . '/../../../corpus/png/parameters-compressed-33.png' )->error );
	}

	/**
	 * Each case: corpus file with a damaged raw profile, message.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function damaged_raw_profiles(): array {
		$malformed = 'A raw profile in the PNG is malformed or has a false length.';
		$limit     = 'The metadata is larger than the analysis limit.';

		return array(
			'invalid hex'      => array( 'png/raw-profile-invalid-hex.png', 'Partial read: ' . $malformed ),
			'false length'     => array( 'png/raw-profile-length-short.png', $malformed ),
			'too much space'   => array( 'png/raw-profile-whitespace-over-cap.png', $malformed ),
			'truncated stream' => array( 'png/raw-profile-truncated-stream.png', 'Compressed metadata is truncated.' ),
			'over its cap'     => array( 'png/raw-profile-xmp-over-cap.png', $limit ),
			'one too many'     => array( 'png/raw-profile-257.png', $limit ),
		);
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 *
	 * @dataProvider damaged_raw_profiles
	 *
	 * @param string $file    Corpus path.
	 * @param string $message Expected error.
	 */
	public function test_a_damaged_raw_profile_says_why( string $file, string $message ): void {
		$this->assertSame( $message, self::detector()->detect( __DIR__ . '/../../../corpus/' . $file )->error );
	}

	/**
	 * Each case: file whose unused metadata is large.
	 *
	 * @return array<string, array{string}>
	 */
	public static function large_unused_metadata(): array {
		$decoy = str_repeat( 'x', 4 * 1024 * 1024 - 1 );
		$main  = F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmpNote:HasExtendedXMP="' . self::GUID . '"', '<Iptc4xmpExt:DigitalSourceType>' . F::DST_URI . 'trainedAlgorithmicMedia</Iptc4xmpExt:DigitalSourceType>' );
		$xmp   = array( F::jpeg_xmp( $main ) );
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
		$detector = self::detector();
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
		$detector = self::detector();
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$result = $detector->detect( $path );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertLessThan( 2 * 1024 * 1024, memory_get_peak_usage() - $before );
	}
}
