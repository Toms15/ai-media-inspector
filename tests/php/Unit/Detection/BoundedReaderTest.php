<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\BoundedReader;
use AiMediaInspector\Detection\UnreadableFile;
use AiMediaInspector\Tests\Fixtures\FixtureFactory;
use PHPUnit\Framework\TestCase;

/**
 * Reads by offset and length, and refuses anything outside the file or the caps.
 */
final class BoundedReaderTest extends TestCase {

	protected function tearDown(): void {
		FixtureFactory::remove_files();
	}

	public function test_reads_a_range(): void {
		$reader = BoundedReader::open( FixtureFactory::file( 'abcdefghij' ) );

		$this->assertSame( 10, $reader->size() );
		$this->assertSame( 'cde', $reader->read( 2, 3 ) );
		$this->assertSame( '', $reader->read( 10, 0 ) );
	}

	/**
	 * Each case: offset, length.
	 *
	 * @return array<string, array{int, int}>
	 */
	public static function out_of_range(): array {
		return array(
			'past the end'       => array( 8, 3 ),
			'offset past end'    => array( 11, 0 ),
			'negative offset'    => array( -1, 2 ),
			'negative length'    => array( 0, -1 ),
			'overflowing length' => array( 1, PHP_INT_MAX ),
			'over the read cap'  => array( 0, BoundedReader::MAX_READ_LENGTH + 1 ),
		);
	}

	/**
	 * A false length or offset never reads short.
	 *
	 * @dataProvider out_of_range
	 *
	 * @param int $offset Start.
	 * @param int $length Number of bytes.
	 */
	public function test_refuses_ranges_outside_the_file( int $offset, int $length ): void {
		$reader = BoundedReader::open( FixtureFactory::file( 'abcdefghij' ) );

		$this->expectException( UnreadableFile::class );
		$reader->read( $offset, $length );
	}

	public function test_stops_at_the_total_read_budget(): void {
		$reader = BoundedReader::open( FixtureFactory::file( 'abcdefghij' ), 6 );
		$reader->read( 0, 4 );

		$this->expectException( UnreadableFile::class );
		$reader->read( 4, 4 );
	}

	public function test_a_missing_file_cannot_be_opened(): void {
		$this->expectException( UnreadableFile::class );
		BoundedReader::open( sys_get_temp_dir() . '/aimi-does-not-exist.jpg' );
	}
}
