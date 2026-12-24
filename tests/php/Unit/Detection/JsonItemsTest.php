<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\JsonItems;
use PHPUnit\Framework\TestCase;

/**
 * The counting rule of the item cap on C2PA JSON (ADR 0009).
 */
final class JsonItemsTest extends TestCase {

	/**
	 * Each case: JSON, and the items it holds.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function documents(): array {
		return array(
			'number'                          => array( '7', 0 ),
			'empty list'                      => array( '[]', 1 ),
			'empty map'                       => array( ' { } ', 1 ),
			'list of one'                     => array( '[1]', 1 ),
			'list of three'                   => array( '[1,2,3]', 3 ),
			'nested lists'                    => array( '[[],[[]]]', 5 ),
			'map'                             => array( '{"a":[],"b":0}', 3 ),
			'brackets and commas in a string' => array( '["[{,",0]', 2 ),
			'in a key'                        => array( '{"[,":{"{":0}}', 2 ),
			'escaped quote'                   => array( '["\",[",0]', 2 ),
			'escaped backslash ends a string' => array( '["\\\\",[]]', 3 ),
			'escaped backslash and quote'     => array( '["\\\\\",[",0]', 2 ),
			'string that does not end'        => array( '[0,"[,[', 2 ),
			'backslash at the end'            => array( '[0,"[\\', 2 ),
		);
	}

	/**
	 * A document is accepted at its own count, and refused one below.
	 *
	 * @dataProvider documents
	 *
	 * @param string $json  JSON.
	 * @param int    $items Items it holds.
	 */
	public function test_counts_containers_and_commas_outside_strings( string $json, int $items ): void {
		$this->assertFalse( JsonItems::exceed( $json, $items ) );
		$this->assertSame( $items > 0, JsonItems::exceed( $json, max( 0, $items - 1 ) ) );
	}
}
