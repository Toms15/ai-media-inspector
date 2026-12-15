<?php
/**
 * Detection result value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * The immutable output of a Detector for one file.
 */
final class DetectionResult {

	/**
	 * Longest tool name kept, in bytes.
	 */
	public const MAX_TOOL_LENGTH = 100;

	/**
	 * Longest detector version kept, in bytes.
	 */
	public const MAX_DETECTOR_VERSION_LENGTH = 32;

	/**
	 * Longest error message kept, in bytes.
	 */
	public const MAX_ERROR_LENGTH = 255;

	/**
	 * Name of the tool that made the file, cut to MAX_TOOL_LENGTH.
	 *
	 * @var string|null
	 */
	public readonly ?string $tool;

	/**
	 * Version of the Detector that produced this result, cut to
	 * MAX_DETECTOR_VERSION_LENGTH. Informative only: it never makes an
	 * Analysis stale.
	 *
	 * @var string
	 */
	public readonly string $detector_version;

	/**
	 * Why the Analysis failed, cut to MAX_ERROR_LENGTH. Set with Status::Error,
	 * and also with Generated, Edited or Review after a partial read ("Partial
	 * read: ..."): a container was damaged but an intact one gave an AI Signal.
	 *
	 * @var string|null
	 */
	public readonly ?string $error;

	/**
	 * Builds a DetectionResult.
	 *
	 * @param Status                 $status           Detected status.
	 * @param Signal[]               $signals          Every Signal found, conflicting ones included.
	 * @param string|null            $tool             Tool that made the file, if known.
	 * @param DateTimeImmutable|null $creation_date    When the file says it was created, if it does.
	 * @param bool                   $c2pa_present     Whether the file carries a C2PA manifest.
	 * @param SignatureState         $signature_state  Unsigned exactly when no manifest is present.
	 * @param string                 $detector_version Version of the Detector.
	 * @param string|null            $error            Why the Analysis failed (Status::Error), or what it could not read when an AI status still stands ("Partial read: ...").
	 * @param bool                   $c2pa_readable    False when a C2PA manifest is present but could not be read (Brotli-compressed, damaged, several stores); always true without one.
	 *
	 * @throws InvalidArgumentException When the signature state or readability contradicts C2PA presence.
	 */
	public function __construct(
		public readonly Status $status,
		public readonly array $signals,
		?string $tool,
		public readonly ?DateTimeImmutable $creation_date,
		public readonly bool $c2pa_present,
		public readonly SignatureState $signature_state,
		string $detector_version,
		?string $error = null,
		public readonly bool $c2pa_readable = true,
	) {
		$unsigned = SignatureState::Unsigned === $signature_state;
		if ( $unsigned === $c2pa_present ) {
			throw new InvalidArgumentException( 'The signature state must be "unsigned" exactly when no C2PA manifest is present.' );
		}

		if ( ! $c2pa_present && ! $c2pa_readable ) {
			throw new InvalidArgumentException( 'Only a C2PA manifest that is present can be unreadable.' );
		}

		$this->tool             = null === $tool ? null : BoundedText::cut( $tool, self::MAX_TOOL_LENGTH );
		$this->detector_version = BoundedText::cut( $detector_version, self::MAX_DETECTOR_VERSION_LENGTH );
		$this->error            = null === $error ? null : BoundedText::cut( $error, self::MAX_ERROR_LENGTH );
	}
}
