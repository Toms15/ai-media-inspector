<?php
/**
 * Detected status vocabulary.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What an Analysis concluded about a file. No case means "not AI": only a
 * Manual choice can say that (see ManualChoice::NotAi).
 */
enum Status: string {

	case Generated   = 'generated';
	case Edited      = 'edited';
	case Review      = 'review';
	case NoMarker    = 'no_marker';
	case Unsupported = 'unsupported';
	case Error       = 'error';
	case NotScanned  = 'not_scanned';
}
