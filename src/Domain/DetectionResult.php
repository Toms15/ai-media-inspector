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
	 * Longest Rules version kept, in bytes.
	 */
	public const MAX_RULES_VERSION_LENGTH = 32;

	/**
	 * Longest error message kept, in bytes.
	 */
	public const MAX_ERROR_LENGTH = 255;

	/**
	 * Longest Remote manifest reference accepted, in bytes. A longer one is
	 * not a reference at all: cutting a URI would make it point elsewhere.
	 */
	public const MAX_REMOTE_MANIFEST_URI_LENGTH = 255;

	/**
	 * An absolute `https` URI: a host of dot-separated DNS labels (1-63
	 * letters, digits or inner hyphens each), optional port, then printable
	 * ASCII only.
	 */
	private const REMOTE_MANIFEST_URI = '~^https://[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*(:[0-9]{1,5})?([/?#][\x21-\x7E]*)?$~iD';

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
	 * Rules version whose fixture corpus the Detector passes (ADR 0014), cut
	 * to MAX_RULES_VERSION_LENGTH; null when unknown, as for an Analysis
	 * stored before it was recorded. Informative only, like the detector
	 * version: it never makes an Analysis stale.
	 *
	 * @var string|null
	 */
	public readonly ?string $rules_version;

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
	 * @param C2paPresence           $c2pa_presence    Embedded store, Remote manifest reference, or none.
	 * @param SignatureState         $signature_state  Unsigned exactly with C2paPresence::None; not_verified with a Remote manifest reference.
	 * @param string                 $detector_version Version of the Detector.
	 * @param string|null            $error            Why the Analysis failed (Status::Error), or what it could not read when an AI status still stands ("Partial read: ...").
	 * @param bool                   $c2pa_readable    False when an embedded store could not be read (Brotli-compressed, damaged, several stores); always true otherwise.
	 * @param string|null            $remote_manifest_uri The Remote manifest reference (untrusted, never fetched), exactly with C2paPresence::RemoteReference.
	 * @param string|null            $rules_version    Rules version the Detector follows; null when unknown.
	 *
	 * @throws InvalidArgumentException When the signature state, readability or URI contradicts C2PA presence, or the URI is not a valid reference.
	 */
	public function __construct(
		public readonly Status $status,
		public readonly array $signals,
		?string $tool,
		public readonly ?DateTimeImmutable $creation_date,
		public readonly C2paPresence $c2pa_presence,
		public readonly SignatureState $signature_state,
		string $detector_version,
		?string $error = null,
		public readonly bool $c2pa_readable = true,
		public readonly ?string $remote_manifest_uri = null,
		?string $rules_version = null,
	) {
		$unsigned = SignatureState::Unsigned === $signature_state;
		$none     = C2paPresence::None === $c2pa_presence;
		if ( $unsigned !== $none ) {
			throw new InvalidArgumentException( 'The signature state must be "unsigned" exactly when the file has no C2PA provenance.' );
		}

		$remote = C2paPresence::RemoteReference === $c2pa_presence;
		if ( $remote && SignatureState::NotVerified !== $signature_state ) {
			throw new InvalidArgumentException( 'A Remote manifest reference is never verified.' );
		}

		if ( C2paPresence::Embedded !== $c2pa_presence && ! $c2pa_readable ) {
			throw new InvalidArgumentException( 'Only an embedded C2PA manifest store can be unreadable.' );
		}

		$has_uri = null !== $remote_manifest_uri;
		if ( $remote !== $has_uri ) {
			throw new InvalidArgumentException( 'A remote manifest URI comes exactly with a Remote manifest reference.' );
		}

		if ( $has_uri && ! self::is_remote_manifest_uri( $remote_manifest_uri ) ) {
			throw new InvalidArgumentException( 'A remote manifest URI must be an absolute https URI of at most 255 bytes.' );
		}

		$this->tool             = null === $tool ? null : BoundedText::cut( $tool, self::MAX_TOOL_LENGTH );
		$this->detector_version = BoundedText::cut( $detector_version, self::MAX_DETECTOR_VERSION_LENGTH );
		$this->error            = null === $error ? null : BoundedText::cut( $error, self::MAX_ERROR_LENGTH );
		$this->rules_version    = null === $rules_version || '' === $rules_version ? null : BoundedText::cut( $rules_version, self::MAX_RULES_VERSION_LENGTH );
	}

	/**
	 * Whether $value counts as a Remote manifest reference: an absolute
	 * `https` URI of at most MAX_REMOTE_MANIFEST_URI_LENGTH bytes. Anything
	 * else (free text, `http`, too long) is treated as absent (ADR 0010).
	 *
	 * @param string $value Untrusted value, such as an XMP `dcterms:provenance`.
	 */
	public static function is_remote_manifest_uri( string $value ): bool {
		return strlen( $value ) <= self::MAX_REMOTE_MANIFEST_URI_LENGTH && 1 === preg_match( self::REMOTE_MANIFEST_URI, $value );
	}
}
