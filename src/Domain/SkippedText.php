<?php
/**
 * Skipped free text value object.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A free-text field or PNG property chunk the Detector could not read and skipped: noted for the
 * technical details, never an error (ADR 0016). Only its name is kept.
 */
final class SkippedText {

	/**
	 * The field name of a Digital Source Type, as in Detection\PngProperties.
	 */
	public const SOURCE_TYPE = 'DigitalSourceType';

	/**
	 * Builds a SkippedText.
	 *
	 * @param Container $container Where the field is.
	 * @param string    $field     Name of the field, as in Signal::$field.
	 */
	public function __construct(
		public readonly Container $container,
		public readonly string $field,
	) {}
}
