<?php

declare(strict_types=1);

namespace Imprinta\Tests\Unit\Domain;

use Imprinta\Domain\ContextProblem;
use Imprinta\Domain\ManualChoiceContext;
use PHPUnit\Framework\TestCase;

/**
 * The shape of the context sent with a Manual choice.
 */
final class ManualChoiceContextTest extends TestCase {

	/**
	 * Values, and the first problem with its key; null when accepted.
	 *
	 * @return array<string, array{array<array-key, mixed>, array{ContextProblem, string}|null}>
	 */
	public static function contexts(): array {
		$entries = static fn( int $count ): array => array_combine( array_map( static fn( int $n ): string => "key$n", range( 1, $count ) ), range( 1, $count ) );

		return array(
			'empty'                => array( array(), null ),
			'every scalar type'    => array(
				array(
					'reason'       => "Two lines,\nwith àccents.",
					'my_plugin-id' => 7,
					'ratio'        => 0.5,
					'confirmed'    => false,
				),
				null,
			),
			'a list'               => array( array( 'reason' ), array( ContextProblem::Key, '0' ) ),
			'an empty key'         => array( array( '' => 'x' ), array( ContextProblem::Key, '' ) ),
			'an uppercase key'     => array( array( 'Reason' => 'x' ), array( ContextProblem::Key, 'Reason' ) ),
			'a key with a newline' => array( array( "reason\n" => 'x' ), array( ContextProblem::Key, "reason\n" ) ),
			'a nested array'       => array( array( 'reason' => array( 'x' ) ), array( ContextProblem::Type, 'reason' ) ),
			'an object'            => array( array( 'reason' => new \stdClass() ), array( ContextProblem::Type, 'reason' ) ),
			'null'                 => array( array( 'reason' => null ), array( ContextProblem::Type, 'reason' ) ),
			'a number not finite'  => array( array( 'ratio' => INF ), array( ContextProblem::Type, 'ratio' ) ),
			'text not in UTF-8'    => array( array( 'reason' => "\xE9" ), array( ContextProblem::Encoding, 'reason' ) ),
			'the longest key'      => array( array( str_repeat( 'k', 64 ) => 'x' ), null ),
			'the second value'     => array(
				array(
					'reason' => 'x',
					'ids'    => array( 1 ),
				),
				array( ContextProblem::Type, 'ids' ),
			),
			'a key not in UTF-8'   => array( array( "\xE9" => 'x' ), array( ContextProblem::Key, '?' ) ),
			'a key too long'       => array( array( str_repeat( 'k', 65 ) => 'x' ), array( ContextProblem::Key, str_repeat( 'k', 64 ) ) ),
			'the longest text'     => array( array( 'reason' => str_repeat( 'x', 8192 ) ), null ),
			'a text too long'      => array( array( 'reason' => str_repeat( 'x', 8193 ) ), array( ContextProblem::TooLong, 'reason' ) ),
			'the most values'      => array( $entries( 20 ), null ),
			'too many values'      => array( $entries( 21 ), array( ContextProblem::TooMany, '' ) ),
		);
	}

	/**
	 * Limits and types.
	 *
	 * @dataProvider contexts
	 *
	 * @param array<array-key, mixed>            $values  Values.
	 * @param array{ContextProblem, string}|null $problem The problem and the key it is in.
	 */
	public function test_only_a_small_flat_map_of_scalars_is_accepted( array $values, ?array $problem ): void {
		$this->assertSame( $problem, ManualChoiceContext::problem( $values ) );
	}
}
