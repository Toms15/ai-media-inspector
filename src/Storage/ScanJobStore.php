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
		$value = $this->raw();

		return null === $value ? null : ScanJob::from_array( maybe_unserialize( $value ) );
	}

	/**
	 * Stores a new job, replacing the previous one. Only a start writes this
	 * way; every change to an existing job goes through replace().
	 *
	 * @param ScanJob $job Job.
	 */
	public function save( ScanJob $job ): void {
		wp_cache_delete( self::OPTION, 'options' );
		update_option( self::OPTION, $job->to_array(), false );
	}

	/**
	 * Replaces $expected with $next only if the stored job is still exactly
	 * $expected: a compare-and-swap on the option row, so two batches can
	 * never both save over the same job (ADR 0013).
	 *
	 * @param ScanJob $expected Job as read before the change.
	 * @param ScanJob $next     Job to store.
	 * @return bool Whether it was stored.
	 */
	public function replace( ScanJob $expected, ScanJob $next ): bool {
		global $wpdb;

		$current = $this->raw();
		if ( null === $current || ScanJob::from_array( maybe_unserialize( $current ) ) != $expected ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Value objects compared by their properties.
			return false;
		}

		$value = maybe_serialize( $next->to_array() );
		if ( $value === $current ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the value just read; the cache is cleared below.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION, $current ) );
		wp_cache_delete( self::OPTION, 'options' );

		return 1 === $updated;
	}

	/**
	 * The stored value, read past every cache, or null when there is none.
	 */
	private function raw(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- replace() compares with the value in the table, not a cached one.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );

		return is_string( $value ) ? $value : null;
	}
}
