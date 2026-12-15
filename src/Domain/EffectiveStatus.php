<?php
/**
 * Effective status vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The status labels and counts use: the Manual choice when it is not `auto`,
 * otherwise the Detected status. Computed, never stored (ADR 0003).
 */
enum EffectiveStatus: string {

	case Generated   = 'generated';
	case Edited      = 'edited';
	case Review      = 'review';
	case NoMarker    = 'no_marker';
	case Unsupported = 'unsupported';
	case Error       = 'error';
	case NotScanned  = 'not_scanned';
	case NotAi       = 'not_ai';

	/**
	 * The Effective status of an image.
	 *
	 * @param ManualChoice $choice   What a person declared.
	 * @param Status       $detected What the last Analysis concluded.
	 */
	public static function of( ManualChoice $choice, Status $detected ): EffectiveStatus {
		return EffectiveStatus::from( ManualChoice::Auto === $choice ? $detected->value : $choice->value );
	}
}
