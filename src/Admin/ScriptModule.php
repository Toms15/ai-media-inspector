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
	 * Enqueues a script module with a root-relative URL. The host of
	 * `plugins_url()` is dropped on purpose, even when it is a separate host
	 * for static files: on a multisite with dedicated domains it can be the
	 * main site's, and browsers fetch modules in CORS mode, so a module must
	 * load from the page's origin (#162). A site that needs another host can
	 * set it with core's `script_module_loader_src` filter.
	 *
	 * @param string $id   Script module ID.
	 * @param string $path Path of the file inside the plugin.
	 */
	public static function enqueue( string $id, string $path ): void {
		wp_enqueue_script_module( $id, wp_make_link_relative( plugins_url( $path, PLUGIN_FILE ) ), array(), VERSION );
	}
}
