<?php
/**
 * Origins chosen when creating an IPTC copy.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * User declarations supported by the Media Library's IPTC copy action.
 * Unknown and no-AI-declared deliberately have no Digital Source Type URI.
 */
enum IptcOrigin: string {

	case Generated = 'generated';
	case Edited    = 'edited';
	case NoAi      = 'no_ai_declared';
	case Unknown   = 'unknown';

	/**
	 * The standard Digital Source Type URI, or null when IPTC has no accurate
	 * equivalent for the selected declaration.
	 */
	public function digital_source_type(): ?string {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Enum cases are objects in PHP 8.2; this match selects the URI for this case.
		return match ( $this ) {
			self::Generated => 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia',
			self::Edited    => 'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia',
			self::NoAi, self::Unknown => null,
		};
	}
}
