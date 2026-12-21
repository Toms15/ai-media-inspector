<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Metadata;

use AiMediaInspector\Metadata\FileSwap;
use AiMediaInspector\Metadata\Refusal;
use AiMediaInspector\Metadata\WriteRefused;
use PHPUnit\Framework\TestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures in a private temporary directory, no WordPress.

/**
 * The commit of Marker writing: all files or none (ADR 0018).
 */
final class FileSwapTest extends TestCase {

	/**
	 * Private directory of the test.
	 *
	 * @var string
	 */
	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/aimi-swap-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
	}

	protected function tearDown(): void {
		foreach ( (array) scandir( $this->dir ) as $name ) {
			if ( is_string( $name ) && is_file( $this->dir . '/' . $name ) ) {
				unlink( $this->dir . '/' . $name );
			}
		}
		rmdir( $this->dir );
	}

	public function test_every_file_goes_in_place_and_nothing_is_left_behind(): void {
		$this->put( 'a.jpg', 'old a' );
		$this->put( '.a-new', 'new a' );
		$this->put( '.c-new', 'new c' );

		( new FileSwap() )->commit(
			array(
				$this->dir . '/a.jpg' => $this->dir . '/.a-new',
				$this->dir . '/c.jpg' => $this->dir . '/.c-new',
			)
		);

		$this->assertSame(
			array(
				'a.jpg' => 'new a',
				'c.jpg' => 'new c',
			),
			$this->contents()
		);
	}

	public function test_a_failure_after_some_renames_puts_every_file_back(): void {
		$this->put( 'a.jpg', 'old a' );
		$this->put( 'b.jpg', 'old b' );
		$this->put( '.a-new', 'new a' );
		$this->put( '.c-new', 'new c' );

		try {
			// a.jpg and the new c.jpg are in place before b.jpg fails: its new file is gone.
			( new FileSwap() )->commit(
				array(
					$this->dir . '/a.jpg' => $this->dir . '/.a-new',
					$this->dir . '/c.jpg' => $this->dir . '/.c-new',
					$this->dir . '/b.jpg' => $this->dir . '/.b-missing',
				)
			);
			$this->fail( 'The commit fails.' );
		} catch ( WriteRefused $refusal ) {
			$this->assertSame( Refusal::Io, $refusal->reason );
		}

		$this->assertSame(
			array(
				'a.jpg' => 'old a',
				'b.jpg' => 'old b',
			),
			$this->contents(),
			'Old files back, new ones gone, no old or temporary file left.'
		);
	}

	/**
	 * Writes a file in the directory.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Content.
	 */
	private function put( string $name, string $bytes ): void {
		file_put_contents( $this->dir . '/' . $name, $bytes );
	}

	/**
	 * Every file in the directory, hidden ones included.
	 *
	 * @return array<string, string>
	 */
	private function contents(): array {
		$files = array();
		foreach ( (array) scandir( $this->dir ) as $name ) {
			if ( is_string( $name ) && is_file( $this->dir . '/' . $name ) ) {
				$files[ $name ] = (string) file_get_contents( $this->dir . '/' . $name );
			}
		}
		ksort( $files );

		return $files;
	}
}
