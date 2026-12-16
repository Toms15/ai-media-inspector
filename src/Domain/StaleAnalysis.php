<?php
/**
 * Stale analysis check.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether an Analysis must be redone (decisions 2 and 3 in #1). Only a
 * changed file makes it stale: the detector version and the Rules version are
 * informative and never do, so this check takes neither.
 */
final class StaleAnalysis {

	/**
	 * Whether the file changed since the Analysis that stored $stored, judged
	 * on the quick `stat` comparison of size and mtime.
	 *
	 * @param FileFingerprint $stored Fingerprint stored with the Analysis.
	 * @param int             $size   Current size in bytes.
	 * @param int             $mtime  Current modification time, Unix seconds.
	 */
	public static function is_stale( FileFingerprint $stored, int $size, int $mtime ): bool {
		return $stored->size !== $size || $stored->mtime !== $mtime;
	}
}
