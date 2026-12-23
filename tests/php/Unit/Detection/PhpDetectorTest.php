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
