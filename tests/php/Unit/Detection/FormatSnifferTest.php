<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\BoundedReader;
use AiMediaInspector\Detection\FormatSniffer;
use AiMediaInspector\Detection\ImageFormat;
use AiMediaInspector\Tests\Fixtures\FixtureFactory;
use PHPUnit\Framework\TestCase;

/**
 * Format by magic bytes, never by file name.
 */
final class FormatSnifferTest extends TestCase {

	protected function tearDown(): void {
		FixtureFactory::remove_files();
	}

	/**
	 * Each case: leading bytes, expected format (null = unsupported).
	 *
	 * @return array<string, array{string, ?ImageFormat}>
	 */
	public static function files(): array {
		return array(
			'jpeg'                => array( "\xFF\xD8\xFF\xE0", ImageFormat::Jpeg ),
			'png'                 => array( "\x89PNG\r\n\x1A\n", ImageFormat::Png ),
			'webp'                => array( "RIFF\x04\x00\x00\x00WEBP", ImageFormat::Webp ),
			'avif'                => array( FixtureFactory::ftyp( 'avif', array( 'mif1', 'miaf' ) ), ImageFormat::Avif ),
			'avif as compatible'  => array( FixtureFactory::ftyp( 'mif1', array( 'avif' ) ), ImageFormat::Avif ),
			'heic'                => array( FixtureFactory::ftyp( 'heic', array( 'mif1' ) ), ImageFormat::Heif ),
			'heif mif1 only'      => array( FixtureFactory::ftyp( 'mif1', array() ), ImageFormat::Heif ),
			'mp4 is not an image' => array( FixtureFactory::ftyp( 'isom', array( 'mp41' ) ), null ),
			'gif'                 => array( 'GIF89a', null ),
			'riff but not webp'   => array( "RIFF\x04\x00\x00\x00WAVE", null ),
			'empty'               => array( '', null ),
		);
	}

	/**
	 * Each format is told by its leading bytes.
	 *
	 * @dataProvider files
	 *
	 * @param string           $bytes    File content.
	 * @param ImageFormat|null $expected Expected format.
	 */
	public function test_sniffs_the_format( string $bytes, ?ImageFormat $expected ): void {
		$reader = BoundedReader::open( FixtureFactory::file( $bytes ) );

		$this->assertSame( $expected, FormatSniffer::sniff( $reader ) );
	}
}
