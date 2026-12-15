<?php
/**
 * Runs when the plugin is deleted. Data removal, behind an explicit option,
 * comes with the delivery phase (#13); until then nothing is deleted.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
