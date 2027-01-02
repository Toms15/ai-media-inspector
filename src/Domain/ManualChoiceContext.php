<?php
/**
 * Shape of the context values passed with a Manual choice.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Context is what other plugins send along with a Manual choice, for their
 * own callbacks: a small flat map of scalars. Only its shape is checked; the
 * texts stay as sent, so whoever reads them sanitizes and escapes them.
 */
final class ManualChoiceContext {

	/**
	 * Most values in one context.
	 */
	public const MAX_VALUES = 20;

	/**
	 * Longest text value, in bytes: several pages, for a form field.
	 */
	public const MAX_TEXT_BYTES = 8192;

	/**
	 * Longest key, in characters, all ASCII.
	 */
	public const MAX_KEY_LENGTH = 64;

	/**
	 * A key: a lowercase letter, then letters, digits, `_` and `-`.
	 */
	private const KEY = '/^[a-z][a-z0-9_-]*$/D';

	/**
	 * The first problem in the values, with the key it is in ('' when there
	 * are too many values; an invalid key is cut and made valid UTF-8); null
	 * when they have the accepted shape.
	 *
	 * @param array<array-key, mixed> $values Values by key.
	 * @return array{ContextProblem, string}|null
	 */
	public static function problem( array $values ): ?array {
		if ( count( $values ) > self::MAX_VALUES ) {
			return array( ContextProblem::TooMany, '' );
		}

		foreach ( $values as $key => $value ) {
			$key = (string) $key;
			if ( strlen( $key ) > self::MAX_KEY_LENGTH || 1 !== preg_match( self::KEY, $key ) ) {
				return array( ContextProblem::Key, BoundedText::cut( $key, self::MAX_KEY_LENGTH ) );
			}

			$problem = self::value_problem( $value );
			if ( null !== $problem ) {
				return array( $problem, $key );
			}
		}

		return null;
	}

	/**
	 * What is wrong with one value: only a boolean, a finite number or a
	 * bounded UTF-8 text is accepted.
	 *
	 * @param mixed $value Value.
	 */
	private static function value_problem( mixed $value ): ?ContextProblem {
		if ( is_string( $value ) ) {
			if ( strlen( $value ) > self::MAX_TEXT_BYTES ) {
				return ContextProblem::TooLong;
			}

			return 1 === preg_match( '//u', $value ) ? null : ContextProblem::Encoding;
		}

		return is_bool( $value ) || is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ? null : ContextProblem::Type;
	}
}
