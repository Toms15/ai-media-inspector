<?php
/**
 * Signature check value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * What a Signature verifier concluded about a file's C2PA manifest: the
 * Signature state of the active manifest, whether an ingredient's manifest
 * failed on its own, the failure codes for the technical details and the
 * verifier's version (ADR 0015). It reads no Signals.
 */
final class SignatureCheck {

	/**
	 * Most failure codes kept.
	 */
	public const MAX_FAILURES = 8;

	/**
	 * Longest failure code kept, in bytes; a longer one is dropped.
	 */
	public const MAX_CODE_LENGTH = 64;

	/**
	 * Longest verifier version kept, in bytes.
	 */
	public const MAX_VERIFIER_VERSION_LENGTH = 32;

	/**
	 * A C2PA status code: dotted words such as `assertion.dataHash.mismatch`.
	 */
	private const CODE = '/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D';

	/**
	 * Failure codes reported by the verifier, filtered and capped (see codes()).
	 *
	 * @var list<string>
	 */
	public readonly array $failures;

	/**
	 * Name and version of the verifier, cut to MAX_VERIFIER_VERSION_LENGTH;
	 * null when the check is assumed (a corpus case), not run.
	 *
	 * @var string|null
	 */
	public readonly ?string $verifier_version;

	/**
	 * Builds a check.
	 *
	 * @param SignatureState $state              `valid`, `untrusted` or `invalid`, judged on the active manifest alone.
	 * @param bool           $ingredient_failure Whether a non-tolerated failure sits only in an ingredient's manifest.
	 * @param string[]       $failures           Failure codes, untrusted.
	 * @param string|null    $verifier_version   Name and version of the verifier, untrusted.
	 *
	 * @throws InvalidArgumentException When the state is not a verified one, or an invalid manifest comes with an ingredient failure.
	 */
	public function __construct(
		public readonly SignatureState $state,
		public readonly bool $ingredient_failure = false,
		array $failures = array(),
		?string $verifier_version = null,
	) {
		if ( ! self::is_verified( $state ) ) {
			throw new InvalidArgumentException( 'A signature check gives "valid", "untrusted" or "invalid".' );
		}

		if ( $ingredient_failure && SignatureState::Invalid === $state ) {
			throw new InvalidArgumentException( 'An ingredient failure is recorded only beside an active manifest that validates.' );
		}

		$this->failures         = self::codes( $failures );
		$this->verifier_version = null === $verifier_version || '' === $verifier_version ? null : BoundedText::cut( $verifier_version, self::MAX_VERIFIER_VERSION_LENGTH );
	}

	/**
	 * Whether a Signature state is one only a Signature verifier gives.
	 *
	 * @param SignatureState $state Signature state.
	 */
	public static function is_verified( SignatureState $state ): bool {
		return SignatureState::Valid === $state || SignatureState::Untrusted === $state || SignatureState::Invalid === $state;
	}

	/**
	 * Distinct status codes from untrusted values, in order: anything that is
	 * not a string shaped like a C2PA code, or longer than MAX_CODE_LENGTH,
	 * is dropped; at most MAX_FAILURES are kept.
	 *
	 * @param array<mixed> $values Untrusted values.
	 * @return list<string>
	 */
	public static function codes( array $values ): array {
		$codes = array();
		foreach ( $values as $value ) {
			if ( count( $codes ) >= self::MAX_FAILURES ) {
				break;
			}

			if ( is_string( $value ) && strlen( $value ) <= self::MAX_CODE_LENGTH && 1 === preg_match( self::CODE, $value ) && ! in_array( $value, $codes, true ) ) {
				$codes[] = $value;
			}
		}

		return $codes;
	}
}
