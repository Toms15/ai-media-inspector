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
	 * Most AI tools kept, the first in byte order: more than the built-in
	 * lists name.
	 */
	public const MAX_AI_TOOLS = 32;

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
	 * Failure codes the Signature verifier reported, for the technical
	 * details (SignatureCheck::codes()); empty unless a verifier ran.
	 *
	 * @var list<string>
	 */
	public readonly array $signature_failures;

	/**
	 * Name and version of the Signature verifier that set the Signature
	 * state, beside the detector version; null when none did.
	 *
	 * @var string|null
	 */
	public readonly ?string $verifier_version;

	/**
	 * Whether the file's XMP carries a Digital Source Type, whatever its
	 * value: the metadata is there, which is no declaration of AI. One found
	 * only inside a C2PA manifest counts as C2PA, not here (ADR 0017).
	 *
	 * @var bool
	 */
	public readonly bool $iptc_present;

	/**
	 * AI tools the metadata names, among those of the plugin's lists: each
	 * once, sorted, cut to MAX_TOOL_LENGTH, at most MAX_AI_TOOLS. Apart from
	 * $tool, the first software found, which may be an editor (ADR 0017). A
	 * name does not prove the tool was used.
	 *
	 * @var list<string>
	 */
	public readonly array $ai_tools;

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
	 * @param bool                   $ingredient_failure Whether a Signature verifier found a failure only in an ingredient's manifest (ADR 0015).
	 * @param string[]               $signature_failures Failure codes the Signature verifier reported.
	 * @param string|null            $verifier_version Name and version of the Signature verifier, when one set the state.
	 * @param SkippedText[]          $skipped_text     Free-text fields that could not be read, for the technical details (ADR 0016).
	 * @param bool|null              $iptc_present     Whether the XMP or a PNG property chunk carries a Digital Source Type, as stored; null to tell from $signals.
	 * @param string[]               $ai_tools         AI tools named in the metadata, as the plugin's lists name them.
	 *
	 * @throws InvalidArgumentException When the signature state, readability or URI contradicts C2PA presence, the URI is not a valid reference, or verifier details come without a verified state.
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
		public readonly bool $ingredient_failure = false,
		array $signature_failures = array(),
		?string $verifier_version = null,
		public readonly array $skipped_text = array(),
		?bool $iptc_present = null,
		array $ai_tools = array(),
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

		$verified = SignatureCheck::is_verified( $signature_state );
		if ( $verified && C2paPresence::Embedded !== $c2pa_presence ) {
			throw new InvalidArgumentException( 'Only an embedded C2PA manifest store can be verified.' );
		}

		if ( $ingredient_failure && ( ! $verified || SignatureState::Invalid === $signature_state ) ) {
			throw new InvalidArgumentException( 'An ingredient failure is recorded only beside an active manifest that validates.' );
		}

		$verifier_version = null === $verifier_version || '' === $verifier_version ? null : $verifier_version;
		if ( ! $verified && ( null !== $verifier_version || array() !== $signature_failures ) ) {
			throw new InvalidArgumentException( 'Verifier details come only with a verified signature state.' );
		}

		$this->signature_failures = SignatureCheck::codes( $signature_failures );
		$this->verifier_version   = null === $verifier_version ? null : BoundedText::cut( $verifier_version, SignatureCheck::MAX_VERIFIER_VERSION_LENGTH );

		$this->iptc_present = $iptc_present ?? self::has_iptc( $signals );

		$ai_tools = array_unique( array_map( static fn( string $name ): string => BoundedText::cut( $name, self::MAX_TOOL_LENGTH ), $ai_tools ) );
		sort( $ai_tools, SORT_STRING );
		$this->ai_tools = array_slice( $ai_tools, 0, self::MAX_AI_TOOLS );

		$this->tool             = null === $tool ? null : BoundedText::cut( $tool, self::MAX_TOOL_LENGTH );
		$this->detector_version = BoundedText::cut( $detector_version, self::MAX_DETECTOR_VERSION_LENGTH );
		$this->error            = null === $error ? null : BoundedText::cut( $error, self::MAX_ERROR_LENGTH );
		$this->rules_version    = null === $rules_version || '' === $rules_version ? null : BoundedText::cut( $rules_version, self::MAX_RULES_VERSION_LENGTH );
	}

	/**
	 * This result with the Signature state a Signature verifier set (ADR
	 * 0015): the Signals stay as they are, and the status is drawn again from
	 * them, since an `invalid` manifest or an ingredient failure changes what
	 * they may give (ADR 0007). An `error` or `unsupported` status stays, and
	 * so does the error of a partial read. Without an embedded store there is
	 * nothing to verify: the result comes back unchanged.
	 *
	 * @param SignatureCheck $check What the verifier concluded.
	 */
	public function verified( SignatureCheck $check ): self {
		if ( C2paPresence::Embedded !== $this->c2pa_presence ) {
			return $this;
		}

		$status = $this->status;
		if ( Status::Error !== $status && Status::Unsupported !== $status ) {
			$status = StatusDerivation::derive( $this->signals, $check->state, $check->ingredient_failure )->status;
			// A partial read never ends in no_marker (ADR 0008).
			if ( Status::NoMarker === $status && null !== $this->error ) {
				$status = Status::Error;
			}
		}

		return new self(
			$status,
			$this->signals,
			$this->tool,
			$this->creation_date,
			$this->c2pa_presence,
			$check->state,
			$this->detector_version,
			$this->error,
			$this->c2pa_readable,
			$this->remote_manifest_uri,
			$this->rules_version,
			$check->ingredient_failure,
			$check->failures,
			$check->verifier_version,
			$this->skipped_text,
			$this->iptc_present,
			$this->ai_tools,
		);
	}

	/**
	 * What decided the status: the deciding Signal, if one did, and how far
	 * to rely on it; null when the Signals no longer give the status, as with
	 * an `error` or a result sent to review because the file changed.
	 */
	public function verdict(): ?Verdict {
		$verdict = StatusDerivation::derive( $this->signals, $this->signature_state, $this->ingredient_failure );

		return $verdict->status === $this->status ? $verdict : null;
	}

	/**
	 * Whether the status comes from an AI Marker in the file.
	 */
	public function has_marker(): bool {
		return in_array( $this->status, array( Status::Generated, Status::Edited, Status::Review ), true );
	}

	/**
	 * This result with another status and error, everything else unchanged.
	 *
	 * @param Status      $status Detected status.
	 * @param string|null $error  Error, as in the constructor.
	 */
	public function with_status( Status $status, ?string $error ): self {
		return new self(
			$status,
			$this->signals,
			$this->tool,
			$this->creation_date,
			$this->c2pa_presence,
			$this->signature_state,
			$this->detector_version,
			$error,
			$this->c2pa_readable,
			$this->remote_manifest_uri,
			$this->rules_version,
			$this->ingredient_failure,
			$this->signature_failures,
			$this->verifier_version,
			$this->skipped_text,
			$this->iptc_present,
			$this->ai_tools,
		);
	}

	/**
	 * Whether a Digital Source Type was read from XMP or a PNG property chunk.
	 *
	 * @param Signal[] $signals Signals found.
	 */
	private static function has_iptc( array $signals ): bool {
		foreach ( $signals as $signal ) {
			if ( SignalKind::DigitalSourceType === $signal->kind && in_array( $signal->container, Container::IPTC_SOURCES, true ) ) {
				return true;
			}
		}

		return false;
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
