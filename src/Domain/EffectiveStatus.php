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
 * otherwise the Detected status. Computed, never stored (ADR 0003). A
 * `no_marker` from a Provisional analysis is `provisional`, so it is never
 * shown, filtered or counted as a final `no_marker` (ADR 0012).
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
	case Provisional = 'provisional';

	/**
	 * The Effective status of an image.
	 *
	 * @param ManualChoice $choice      What a person declared.
	 * @param Status       $detected    What the last Analysis concluded.
	 * @param bool         $provisional Whether that Analysis is provisional (read only a processed version).
	 */
	public static function of( ManualChoice $choice, Status $detected, bool $provisional = false ): EffectiveStatus {
		if ( ManualChoice::Auto !== $choice ) {
			return EffectiveStatus::from( $choice->value );
		}

		// A marker found in a processed copy is in the upload too; only its absence is not final.
		if ( $provisional && Status::NoMarker === $detected ) {
			return EffectiveStatus::Provisional;
		}

		return EffectiveStatus::from( $detected->value );
	}

	/**
	 * Whether an image with this status gets a frontend Label: only
	 * `generated` and `edited`, never `review` and never `provisional`.
	 *
	 * @param EffectiveStatus $status Effective status.
	 */
	public static function is_labelled( EffectiveStatus $status ): bool {
		return EffectiveStatus::Generated === $status || EffectiveStatus::Edited === $status;
	}
}
