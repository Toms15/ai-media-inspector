<?php
/**
 * Detector seam.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Detection;

use Imprinta\Domain\DetectionResult;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an image file into a DetectionResult. Implementations read the file
 * as hostile input, never modify it, never use the network, and never throw:
 * a missing, unreadable or corrupt file gives Status::Error, a format they
 * cannot read Status::Unsupported.
 */
interface Detector {

	/**
	 * Analyses one file.
	 *
	 * @param string $file_path Absolute path of the file to read.
	 */
	public function detect( string $file_path ): DetectionResult;
}
