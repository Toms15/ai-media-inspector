<?php
/**
 * Plugin Name:       Imprinta – AI Image Provenance
 * Description:       Looks for AI-generation markers (IPTC DigitalSourceType, C2PA, generation parameters) in image metadata, shows the result in the Media Library and can label images on the frontend. The absence of markers does not prove an image is not AI-generated.
 * Version:           1.1.0
 * Requires at least: 6.6
 * Requires PHP:      8.2
 * Author:            Tommaso Costantini
 * Author URI:        https://github.com/Toms15
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       imprinta-ai-image-provenance
 * Domain Path:       /languages
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta;

defined( 'ABSPATH' ) || exit;

const VERSION     = '1.1.0';
const PLUGIN_FILE = __FILE__;

// Composer's autoloader already knows the namespace on Bedrock; on a standard
// install the plugin ships without vendor/, so it registers its own.
if ( ! class_exists( Plugin::class ) ) {
	require_once __DIR__ . '/src/autoload.php';
}

require_once __DIR__ . '/src/functions.php';

Plugin::boot();
