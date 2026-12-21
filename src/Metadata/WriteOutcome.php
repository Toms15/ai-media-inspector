<?php
/**
 * What a Marker writing did.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Metadata;

use AiMediaInspector\Domain\WriteMode;

defined( 'ABSPATH' ) || exit;

/**
 * The marked attachment (the copy or the original), whether anything was
 * written, and the size files left without the marker, with the reason.
 */
final class WriteOutcome {

	/**
	 * Builds the outcome.
	 *
	 * @param int                         $attachment_id Marked attachment, or the source when nothing was written.
	 * @param WriteMode                   $mode          Where it was written.
	 * @param bool                        $written       False when the file already carried the values.
	 * @param array<string, WriteRefused> $skipped       Size file name => why it was not marked.
	 */
	public function __construct(
		public readonly int $attachment_id,
		public readonly WriteMode $mode,
		public readonly bool $written,
		public readonly array $skipped = array(),
	) {}
}
