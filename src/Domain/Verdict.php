<?php
/**
 * Verdict value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The Detected status StatusDerivation drew from a file's Signals.
 */
final class Verdict {

	/**
	 * Builds a Verdict.
	 *
	 * @param Status          $status     Generated, Edited, Review or NoMarker.
	 * @param Confidence|null $confidence How far the status can be relied on; null for NoMarker.
	 * @param Signal|null     $signal     The Signal that decided it, if one did.
	 */
	public function __construct(
		public readonly Status $status,
		public readonly ?Confidence $confidence = null,
		public readonly ?Signal $signal = null,
	) {}
}
