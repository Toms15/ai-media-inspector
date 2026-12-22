<?php
/**
 * Signal value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * One Marker found in one file.
 */
final class Signal {

	/**
	 * Longest value kept, in bytes.
	 */
	public const MAX_VALUE_LENGTH = 255;

	/**
	 * Longest field name kept, in bytes.
	 */
	public const MAX_FIELD_LENGTH = 40;

	/**
	 * What was found, cut to MAX_VALUE_LENGTH: the Digital Source Type value,
	 * the generator name, the name of the chunk or field holding generation
	 * parameters, the name of an IPTC AI field, what an AIGC label says, the
	 * algorithm of a Declared watermark, or the listed name or phrase an AI
	 * mention matched. Never a prompt or other free text from the file.
	 *
	 * @var string
	 */
	public readonly string $value;

	/**
	 * Name of the free-text field an AI mention was found in, cut to
	 * MAX_FIELD_LENGTH; null for every other kind.
	 *
	 * @var string|null
	 */
	public readonly ?string $field;

	/**
	 * Builds a Signal.
	 *
	 * @param SignalKind $kind       What kind of Marker this is.
	 * @param string     $value      What was found (see $value).
	 * @param Container  $container  Where it was read from.
	 * @param Confidence $confidence How far it can be relied on.
	 * @param Scope      $scope      The file itself or a C2PA ingredient.
	 * @param ?string    $field      Free-text field an AI mention was found in; null for any other kind.
	 */
	public function __construct(
		public readonly SignalKind $kind,
		string $value,
		public readonly Container $container,
		public readonly Confidence $confidence,
		public readonly Scope $scope = Scope::Active,
		?string $field = null,
	) {
		$this->field = null === $field ? null : BoundedText::cut( $field, self::MAX_FIELD_LENGTH );
		$this->value = BoundedText::cut( $value, self::MAX_VALUE_LENGTH );
	}
}
