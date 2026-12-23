<?php
/**
 * Enqueues the plugin's script modules from the domain of the page.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The one way the plugin loads its JavaScript.
 */
final class ScriptModule {

	/**
	 * Enqueues a script module with a root-relative URL. `plugins_url()` can
	 * name another domain than the page's, such as the main site's on a
	 * multisite with dedicated domains; browsers fetch modules in CORS mode,
	 * so a module from there can be blocked.
	 *
	 * @param string $id   Script module ID.
	 * @param string $path Path of the file inside the plugin.
	 */
	public static function enqueue( string $id, string $path ): void {
		wp_enqueue_script_module( $id, wp_make_link_relative( plugins_url( $path, PLUGIN_FILE ) ), array(), VERSION );
	}
}
