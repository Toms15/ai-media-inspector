<?php
/**
 * The text size of the frontend Label.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * How large the Label is. The value is stored in the settings and ends the
 * Label's class, `imprinta-label--medium`.
 */
enum LabelSize: string {

	case Small  = 'small';
	case Medium = 'medium';
	case Large  = 'large';

	/**
	 * The size for a stored or submitted value: medium when missing or unknown.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function from_value( mixed $value ): self {
		return self::tryFrom( is_string( $value ) ? $value : '' ) ?? self::Medium;
	}
}
