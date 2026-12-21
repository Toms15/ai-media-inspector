<?php
/**
 * A refusal of Marker writing.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Metadata;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when the writer leaves a file as it was. The message is for logs;
 * the admin shows a translated text built from the reason, the format and
 * the existing value.
 */
final class WriteRefused extends RuntimeException {

	/**
	 * Longest existing value carried back, in bytes.
	 */
	public const MAX_EXISTING_BYTES = 255;

	/**
	 * Builds the refusal.
	 *
	 * @param Refusal     $reason   Why.
	 * @param string      $format   Format name, such as "JPEG", "PNG" or "WebP"; '' when unknown.
	 * @param string|null $existing The value already in the file (untrusted text), for a conflict.
	 * @param string      $file_name Name of the file refused, when one of several; '' otherwise.
	 */
	public function __construct(
		public readonly Refusal $reason,
		public readonly string $format = '',
		public readonly ?string $existing = null,
		public readonly string $file_name = '',
	) {
		parent::__construct( sprintf( 'Marker writing refused (%s) for a %s file.', $reason->value, '' === $format ? 'unknown' : $format ) );
	}
}
