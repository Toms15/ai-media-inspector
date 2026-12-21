<?php
/**
 * Origins that Marker writing can add to a file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What Marker writing adds (ADR 0018): only the two IPTC Digital Source
 * Types that say AI. There is no value for "no AI" or "unknown": IPTC has
 * none, and only a Manual choice can say `not_ai` (GLOSSARY.md).
 */
enum IptcOrigin: string {

	case Generated = 'generated';
	case Edited    = 'edited';

	/**
	 * The full IPTC Digital Source Type URI written in XMP.
	 */
	public function uri(): string {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Enum cases are objects in PHP 8.2.
		return 'http://cv.iptc.org/newscodes/digitalsourcetype/' . $this->code();
	}

	/**
	 * The IPTC code at the end of the URI.
	 */
	public function code(): string {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Enum cases are objects in PHP 8.2.
		return self::Generated === $this ? 'trainedAlgorithmicMedia' : 'compositeWithTrainedAlgorithmicMedia';
	}

	/**
	 * The origin a Manual choice preselects in the writing form, or null.
	 *
	 * @param ManualChoice $choice Manual choice.
	 */
	public static function preselected( ManualChoice $choice ): ?self {
		return match ( $choice ) {
			ManualChoice::Generated => self::Generated,
			ManualChoice::Edited    => self::Edited,
			default                 => null,
		};
	}

	/**
	 * Whether Marker writing may be offered for a Detected status: never when
	 * the file already says `generated` or `edited` (ADR 0018).
	 *
	 * @param Status $detected Detected status.
	 */
	public static function offered_for( Status $detected ): bool {
		return Status::Generated !== $detected && Status::Edited !== $detected;
	}
}
