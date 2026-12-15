<?php
/**
 * Manual choice vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A person's declaration about an image, kept apart from the Detected status
 * (ADR 0003). The only way to say "not AI".
 */
enum ManualChoice: string {

	case Auto      = 'auto';
	case Generated = 'generated';
	case Edited    = 'edited';
	case NotAi     = 'not_ai';
}
