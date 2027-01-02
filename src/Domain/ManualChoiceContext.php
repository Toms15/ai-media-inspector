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
	 * A key: a lowercase letter, then letters, digits, `_` and `-`, 64 characters in all.
	 */
	private const KEY = '/^[a-z][a-z0-9_-]{0,63}$/D';

	/**
	 * Whether the values have the accepted shape.
	 *
	 * @param array<array-key, mixed> $values Values by key.
	 */
	public static function accepts( array $values ): bool {
		if ( count( $values ) > self::MAX_VALUES ) {
			return false;
		}

		foreach ( $values as $key => $value ) {
			if ( 1 !== preg_match( self::KEY, (string) $key ) || ! self::accepts_value( $value ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether one value is a boolean, a finite number or a bounded UTF-8 text.
	 *
	 * @param mixed $value Value.
	 */
	private static function accepts_value( mixed $value ): bool {
		if ( is_string( $value ) ) {
			return strlen( $value ) <= self::MAX_TEXT_BYTES && 1 === preg_match( '//u', $value );
		}

		return is_bool( $value ) || is_int( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}
}
