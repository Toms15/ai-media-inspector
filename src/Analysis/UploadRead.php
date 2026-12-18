<?php
/**
 * What the Detector read in an upload's temporary file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Domain\DetectionResult;

defined( 'ABSPATH' ) || exit;

/**
 * The Detection result of a file as it was uploaded, read before other
 * plugins could change it, kept until its attachment exists.
 */
final class UploadRead {

	/**
	 * Builds an UploadRead.
	 *
	 * @param DetectionResult $result Result with an AI marker, which stands, or with an embedded manifest, of which only the hash matters.
	 * @param string          $hash   Content hash of the file that was read.
	 */
	public function __construct(
		public readonly DetectionResult $result,
		public readonly string $hash,
	) {}
}
