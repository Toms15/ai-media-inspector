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
	 * @param bool                 $rewritten      Whether $result was read before the file was changed: $file and $fingerprint are those of the changed file.
	 * @param Status|null          $earlier_status Status read in an earlier file, when the attachment now points to another one with no marker and the status is `review` for that reason.
	 */
	public function __construct(
		public readonly DetectionResult $result,
		?string $file,
		public readonly ?FileFingerprint $fingerprint,
		public readonly DateTimeImmutable $analysed_at,
		public readonly bool $processed_only = false,
		public readonly bool $rewritten = false,
		public readonly ?Status $earlier_status = null,
	) {
		$this->file = null !== $file && '' !== $file && strlen( $file ) <= self::MAX_FILE_LENGTH ? $file : null;
	}

	/**
	 * This Analysis after its file was changed by something that is no
	 * replacement, such as an optimizer: the result stays, the file and its
	 * fingerprint are the current ones (ADR 0011).
	 *
	 * @param string|null       $file           Path of the file now.
	 * @param FileFingerprint   $fingerprint    What it looks like now.
	 * @param DateTimeImmutable $analysed_at    When the file was looked at again.
	 * @param bool              $processed_only Whether only a processed version of the upload is available.
	 */
	public function kept( ?string $file, FileFingerprint $fingerprint, DateTimeImmutable $analysed_at, bool $processed_only ): self {
		return new self( $this->result, $file, $fingerprint, $analysed_at, $processed_only, true, $this->earlier_status );
	}

	/**
	 * This Analysis after its attachment was pointed to another file with no
	 * marker, and nothing tells an optimized copy from a new image: `review`,
	 * with the earlier status and Signals kept for the technical details.
	 *
	 * @param string|null       $file           Path of the file now.
	 * @param FileFingerprint   $fingerprint    What it looks like now.
	 * @param DateTimeImmutable $analysed_at    When the file was looked at again.
	 * @param bool              $processed_only Whether only a processed version of the upload is available.
	 */
	public function to_review( ?string $file, FileFingerprint $fingerprint, DateTimeImmutable $analysed_at, bool $processed_only ): self {
		return new self( $this->result->with_status( Status::Review ), $file, $fingerprint, $analysed_at, $processed_only, true, $this->earlier_status ?? $this->result->status );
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
