<?php
/**
 * Library scan state vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Where a Library scan stands. `running` and `paused` are active: only one
 * active scan exists at a time.
 */
enum ScanState: string {

	case Running   = 'running';
	case Paused    = 'paused';
	case Cancelled = 'cancelled';
	case Completed = 'completed';
}
