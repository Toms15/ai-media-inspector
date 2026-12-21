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
	 * What was found, cut to MAX_VALUE_LENGTH: the Digital Source Type value,
	 * the generator name, the name of the chunk or field holding generation
	 * parameters, or the name of an IPTC AI field. Never a prompt or other
	 * free text from the file.
	 *
	 * @var string
	 */
	public readonly string $value;

	/**
	 * Builds a Signal.
	 *
	 * @param SignalKind $kind       What kind of Marker this is.
	 * @param string     $value      What was found (see $value).
	 * @param Container  $container  Where it was read from.
	 * @param Confidence $confidence How far it can be relied on.
	 * @param Scope      $scope      The file itself or a C2PA ingredient.
	 */
	public function __construct(
		public readonly SignalKind $kind,
		string $value,
		public readonly Container $container,
		public readonly Confidence $confidence,
		public readonly Scope $scope = Scope::Active,
	) {
		$this->value = BoundedText::cut( $value, self::MAX_VALUE_LENGTH );
	}
}
