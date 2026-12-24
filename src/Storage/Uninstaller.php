<?php
/**
 * Removes the plugin's data when the plugin is deleted.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

use AiMediaInspector\Analysis\SignaturePass;

defined( 'ABSPATH' ) || exit;

/**
 * Run by `uninstall.php`. A site's data goes only when that site turned on
 * "Delete this site's data" (off by default); on a network every site is
 * checked on its own, with its own choice (decision 6 in #1). Pending
 * signature checks are unscheduled on every site in any case: their handler
 * goes with the plugin, and a kept Analysis records the check as never run.
 */
final class Uninstaller {

	/**
	 * Sites read per query on a network.
	 */
	private const SITES_PER_PAGE = 100;

	/**
	 * Every option the plugin stores on a site.
	 */
	public const OPTIONS = array(
		SettingsStore::OPTION,
		ScanJobStore::OPTION,
		ScanLock::OPTION,
		OneOffRunStore::OPTION,
	);

	/**
	 * Cleans the current site, or every site of the network.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::clean_site();
			return;
		}

		$offset = 0;
		do {
			$sites = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => self::SITES_PER_PAGE,
					'offset'                 => $offset,
					'orderby'                => 'id',
					'update_site_meta_cache' => false,
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::clean_site();
				restore_current_blog();
			}
			$offset += self::SITES_PER_PAGE;
			$more    = count( $sites ) === self::SITES_PER_PAGE;
		} while ( $more );
	}

	/**
	 * Cleans the current site: its data only when its option says so.
	 */
	private static function clean_site(): void {
		wp_unschedule_hook( SignaturePass::HOOK );

		if ( ! ( new SettingsStore() )->get()->delete_data ) {
			return;
		}

		foreach ( AnalysisRepository::META_KEYS as $key ) {
			delete_post_meta_by_key( $key );
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}
}
