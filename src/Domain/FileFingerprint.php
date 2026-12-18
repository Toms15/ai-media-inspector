<?php
/**
 * File fingerprint value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What an Analysis records about the file it read (decision 3 in #1). Size
 * and mtime come from `stat` and are compared on every check; the hash is
 * computed only when the file is analysed again.
 */
final class FileFingerprint {

	/**
	 * Builds a FileFingerprint.
	 *
	 * @param int    $size  Size in bytes.
	 * @param int    $mtime Modification time, Unix seconds.
	 * @param string $hash  Content hash taken during the Analysis.
	 */
	public function __construct(
		public readonly int $size,
		public readonly int $mtime,
		public readonly string $hash,
	) {}

	/**
	 * Whether both describe a file that nothing touched in between.
	 *
	 * @param self $other Another fingerprint.
	 */
	public function equals( self $other ): bool {
		return $this->size === $other->size && $this->mtime === $other->mtime && $this->hash === $other->hash;
	}
}
