<?php
/**
 * Builds the detectors with their WordPress-side configuration.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;

use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that reads WordPress configuration for the detectors, so
 * `src/Detection` stays free of WordPress.
 */
final class DetectorFactory {

	/**
	 * The PHP detector, with the filtered list of known generators.
	 */
	public static function php_detector(): PhpDetector {
		/**
		 * Filters the AI generator names looked for in software and creator-tool
		 * fields (EXIF Software, XMP CreatorTool, IPTC Originating Program, PNG
		 * Software). A name matches as a whole word, ignoring case. A match alone
		 * gives "review", never "generated". Returning anything but an array
		 * keeps the built-in list.
		 *
		 * @param string[] $names Generator names.
		 */
		$names = apply_filters( 'aimi_known_generators', KnownGenerators::DEFAULTS );

		return new PhpDetector( KnownGenerators::from_filter_result( $names ), VERSION );
	}
}
