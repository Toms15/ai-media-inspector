<?php

declare(strict_types=1);

namespace Imprinta\Tests\Unit\Domain;

use Imprinta\Domain\ManualChoiceContext;
use PHPUnit\Framework\TestCase;

/**
 * The shape of the context sent with a Manual choice.
 */
final class ManualChoiceContextTest extends TestCase {

	/**
	 * Values, and whether they are accepted.
	 *
	 * @return array<string, array{array<array-key, mixed>, bool}>
	 */
	public static function contexts(): array {
		$entries = static fn( int $count ): array => array_combine( array_map( static fn( int $n ): string => "key$n", range( 1, $count ) ), range( 1, $count ) );

		return array(
			'empty'                => array( array(), true ),
			'every scalar type'    => array(
				array(
					'reason'       => "Two lines,\nwith àccents.",
					'my_plugin-id' => 7,
					'ratio'        => 0.5,
					'confirmed'    => false,
				),
				true,
			),
			'a list'               => array( array( 'reason' ), false ),
			'an empty key'         => array( array( '' => 'x' ), false ),
			'an uppercase key'     => array( array( 'Reason' => 'x' ), false ),
			'a key with a newline' => array( array( "reason\n" => 'x' ), false ),
			'a nested array'       => array( array( 'reason' => array( 'x' ) ), false ),
			'an object'            => array( array( 'reason' => new \stdClass() ), false ),
			'null'                 => array( array( 'reason' => null ), false ),
			'a number not finite'  => array( array( 'ratio' => INF ), false ),
			'text not in UTF-8'    => array( array( 'reason' => "\xE9" ), false ),
			'the longest key'      => array( array( str_repeat( 'k', 64 ) => 'x' ), true ),
			'a key too long'       => array( array( str_repeat( 'k', 65 ) => 'x' ), false ),
			'the longest text'     => array( array( 'reason' => str_repeat( 'x', 8192 ) ), true ),
			'a text too long'      => array( array( 'reason' => str_repeat( 'x', 8193 ) ), false ),
			'the most values'      => array( $entries( 20 ), true ),
			'too many values'      => array( $entries( 21 ), false ),
		);
	}

	/**
	 * Limits and types.
	 *
	 * @dataProvider contexts
	 *
	 * @param array<array-key, mixed> $values   Values.
	 * @param bool                    $accepted Whether they are accepted.
	 */
	public function test_only_a_small_flat_map_of_scalars_is_accepted( array $values, bool $accepted ): void {
		$this->assertSame( $accepted, ManualChoiceContext::accepts( $values ) );
	}
}
