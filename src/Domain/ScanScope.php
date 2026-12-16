<?php
/**
 * Library scan scope vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Which images a Library scan analyses.
 */
enum ScanScope: string {

	/**
	 * Images never analysed, and those whose Analysis is stale. The default.
	 */
	case Pending = 'pending';

	/**
	 * Images whose Detected status is `error`.
	 */
	case Errors = 'errors';

	/**
	 * Every image, up to date or not (after a detector update, say).
	 */
	case All = 'all';
}
