<?php
/**
 * Stores the Library scan job.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

use AiMediaInspector\Domain\ScanJob;

defined( 'ABSPATH' ) || exit;

/**
 * The current (or last) Library scan, in one site option that is not
 * autoloaded. It survives the page being closed, so the scan can be resumed.
 */
final class ScanJobStore {

	public const OPTION = 'aimi_scan_job';

	/**
	 * The stored job, read fresh (another request may have changed it), or
	 * null when there is none or it is not valid.
	 */
	public function get(): ?ScanJob {
		wp_cache_delete( self::OPTION, 'options' );

		return ScanJob::from_array( get_option( self::OPTION, null ) );
	}

	/**
	 * Stores the job, replacing the previous one.
	 *
	 * @param ScanJob $job Job.
	 */
	public function save( ScanJob $job ): void {
		update_option( self::OPTION, $job->to_array(), false );
	}
}
