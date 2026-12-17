<?php
/**
 * Signature verifier seam.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\SignatureCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the signature of a file's C2PA manifest (ADR 0015). It is not a
 * Detector: it reads no Signals, and the Detector's result stands whatever
 * it says. Implementations never modify the file, never throw, and give
 * null for any failure, which leaves the Signature state `not_verified`.
 */
interface SignatureVerifier {

	/**
	 * Checks one file's C2PA manifest.
	 *
	 * @param string $file_path Absolute path of the file to check.
	 */
	public function verify( string $file_path ): ?SignatureCheck;
}
