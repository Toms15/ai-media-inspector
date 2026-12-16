<?php
/**
 * Analysis value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * One run of a Detector on one attachment's file, as it is stored: the
 * Detection result, the file it read and what that file looked like.
 */
final class Analysis {

	/**
	 * Longest stored path of the analysed file, in bytes. A longer path is
	 * not stored, and the staleness check then looks at the file the
	 * attachment points to now.
	 */
	public const MAX_FILE_LENGTH = 1024;

	/**
	 * Path of the analysed file, relative to the uploads directory when it is
	 * inside it (as `_wp_attached_file`), or null when it was too long to keep.
	 *
	 * @var string|null
	 */
	public readonly ?string $file;

	/**
	 * Builds an Analysis.
	 *
	 * @param DetectionResult      $result         What the Detector found.
	 * @param string|null          $file           Path of the analysed file, relative to the uploads directory when inside it.
	 * @param FileFingerprint|null $fingerprint    Size, mtime and hash of the file, or null when it could not be read.
	 * @param DateTimeImmutable    $analysed_at    When the Analysis ran.
	 * @param bool                 $processed_only Whether only a processed version of the upload (browser-made JPEG, `-scaled`) was available.
	 */
	public function __construct(
		public readonly DetectionResult $result,
		?string $file,
		public readonly ?FileFingerprint $fingerprint,
		public readonly DateTimeImmutable $analysed_at,
		public readonly bool $processed_only = false,
	) {
		$this->file = null !== $file && '' !== $file && strlen( $file ) <= self::MAX_FILE_LENGTH ? $file : null;
	}

	/**
	 * Whether the Analysis is provisional: it read only a processed version,
	 * so its result is not final until the Original file is analysed. A
	 * provisional `no_marker` must never be shown or counted as a final one.
	 */
	public function is_provisional(): bool {
		return $this->processed_only;
	}
}
