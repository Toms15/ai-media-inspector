<?php
/**
 * Runs when the plugin is deleted. Each site's data is removed only when
 * that site turned on "Delete this site's data" in Media > AI analysis >
 * Settings; on a network every site is checked (see Storage\Uninstaller).
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The main plugin file is not loaded on uninstall; Composer's autoloader may
// already know the namespace on Bedrock.
if ( ! class_exists( AiMediaInspector\Storage\Uninstaller::class ) ) {
	require_once __DIR__ . '/src/autoload.php';
}

AiMediaInspector\Storage\Uninstaller::run();
