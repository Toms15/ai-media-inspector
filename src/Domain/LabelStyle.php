<?php
/**
 * The colours of the frontend Label.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the Label is light text on dark or dark text on light. The value is
 * stored in the settings and ends the Label's class, `imprinta-label--dark`.
 */
enum LabelStyle: string {

	case Dark  = 'dark';
	case Light = 'light';

	/**
	 * The style for a stored or submitted value: dark when missing or unknown.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function from_value( mixed $value ): self {
		return self::tryFrom( is_string( $value ) ? $value : '' ) ?? self::Dark;
	}
}
