<?php
/**
 * A Library scan request that cannot be carried out now.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Scan;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by the scanner when the request does not fit the scan's state.
 * The reason is a code the caller words for its own audience (REST, WP-CLI).
 */
final class ScanConflict extends RuntimeException {

	/**
	 * A scan is already running or paused.
	 */
	public const ACTIVE = 'active';

	/**
	 * Another holder (a tab, WP-CLI) drives the scan and its lock has not expired.
	 */
	public const LOCKED = 'locked';

	/**
	 * There is no active scan, or it is not in the state the request needs.
	 */
	public const STATE = 'state';

	/**
	 * Builds the conflict.
	 *
	 * @param string $reason One of the constants.
	 */
	public function __construct( public readonly string $reason ) {
		parent::__construct( 'Library scan conflict: ' . $reason );
	}

	/**
	 * A scan is already active.
	 */
	public static function active(): self {
		return new self( self::ACTIVE );
	}

	/**
	 * Another holder has the lock.
	 */
	public static function locked(): self {
		return new self( self::LOCKED );
	}

	/**
	 * The scan is not in the state the request needs.
	 */
	public static function state(): self {
		return new self( self::STATE );
	}
}
