<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\Cbor;
use AiMediaInspector\Detection\UnreadableFile;
use AiMediaInspector\Tests\Fixtures\C2paFixtures as C;
use PHPUnit\Framework\TestCase;

/**
 * The bounded CBOR decoder on the encodings C2PA uses and on hostile ones.
 */
final class CborTest extends TestCase {

	public function test_decodes_what_c2pa_writes(): void {
		$bytes = C::head( 5, 4 )
			. C::cbor( 'when' ) . "\xC0" . C::cbor( '2026-12-15T10:00:00Z' ) // Tag 0, unwrapped.
			. C::cbor( 'start' ) . "\x1A\x00\x00\x00\x05" // Non-shortest integer.
			. "\x01" . C::cbor( 'int key, ignored' )
			. C::cbor( 'list' ) . C::head( 4, 4 ) . "\x22\xF5\xF6\xF9\x3C\x00"; // -3, true, null, half float 1.0.

		$this->assertSame(
			array(
				'when'  => '2026-12-15T10:00:00Z',
				'start' => 5,
				'list'  => array( -3, true, null, null ),
			),
			Cbor::decode( $bytes )
		);
	}

	/**
	 * Each case: hostile CBOR.
	 *
	 * @return array<string, array{string}>
	 */
	public static function malformed(): array {
		return array(
			'indefinite map'      => array( "\xBF\xFF" ),
			'reserved length'     => array( "\x1C" ),
			'text past the end'   => array( "\x65abc" ),
			'trailing bytes'      => array( "\x01\x02" ),
			'64-bit count'        => array( "\x9B\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF" ),
			'nested past the cap' => array( str_repeat( "\x81", Cbor::MAX_DEPTH + 1 ) . "\x00" ),
			'break code'          => array( "\xFF" ),
		);
	}

	/**
	 * Malformed or over-cap CBOR ends the parse with damage, never a warning.
	 *
	 * @dataProvider malformed
	 *
	 * @param string $bytes CBOR bytes.
	 */
	public function test_refuses_malformed_cbor( string $bytes ): void {
		$this->expectException( UnreadableFile::class );

		Cbor::decode( $bytes );
	}
}
