<?php
/**
 * The Signals of a Detection result, grouped by their part in the status.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The groups of the technical details (ADR 0017): the deciding Signal, the
 * other AI Signals, and the rest. Every Signal is in exactly one group, in
 * the order of the result: by precedence once stored.
 */
final class SignalGroups {

	/**
	 * Builds the groups.
	 *
	 * @param Signal|null $deciding    The Signal that decided the status, if one did.
	 * @param Signal[]    $traces      The other AI Signals that do not conflict with the status.
	 * @param array[]     $information Every other Signal, each with why it is there.
	 * @param bool        $confirmed   Whether $traces are Confirmations: a Digital Source Type in IPTC or C2PA already gives the status, `generated` or `edited`.
	 *
	 * @phpstan-param list<array{Signal, InformationReason}> $information
	 */
	private function __construct(
		public readonly ?Signal $deciding,
		public readonly array $traces,
		public readonly array $information,
		public readonly bool $confirmed,
	) {}

	/**
	 * Groups the Signals of a Detection result. An AI Signal conflicts when
	 * the status is `generated` and it gives `edited`, or the reverse; one
	 * that only asks for a Review agrees with both. When the Signals no
	 * longer give the status (an `error`, a file changed since), none decides,
	 * confirms or conflicts.
	 *
	 * @param DetectionResult $result Detection result.
	 */
	public static function of( DetectionResult $result ): self {
		$verdict     = $result->verdict();
		$deciding    = $verdict?->signal;
		$definite    = self::definite( $verdict?->status );
		$traces      = array();
		$information = array();

		foreach ( $result->signals as $signal ) {
			if ( $signal === $deciding ) {
				continue;
			}

			$reason = self::reason( $signal, $result, $definite );
			if ( null === $reason ) {
				$traces[] = $signal;
			} else {
				$information[] = array( $signal, $reason );
			}
		}

		$source_types = array_filter( $result->signals, static fn( Signal $s ): bool => SignalKind::DigitalSourceType === $s->kind );
		$confirmed    = null !== $definite && StatusDerivation::derive( $source_types, $result->signature_state, $result->ingredient_failure )->status === $definite;

		return new self( $deciding, $traces, $information, $confirmed );
	}

	/**
	 * Why a Signal is only other information, or null when it is an AI Signal
	 * that counts and does not conflict.
	 *
	 * @param Signal          $signal   Signal that did not decide.
	 * @param DetectionResult $result   Its Detection result.
	 * @param Status|null     $definite The Detected status when its Signals give it and it is `generated` or `edited`.
	 */
	private static function reason( Signal $signal, DetectionResult $result, ?Status $definite ): ?InformationReason {
		if ( ! RuleCatalogue::rule( $signal->kind )->decides() ) {
			return InformationReason::InformationOnly;
		}
		// Read apart from the signature: a value that is no Marker is none in an invalid manifest either.
		if ( null === StatusDerivation::indicated( $signal, SignatureState::NotVerified ) ) {
			return InformationReason::NotAMarker;
		}

		$indicated = StatusDerivation::indicated( $signal, $result->signature_state, $result->ingredient_failure );
		if ( null === $indicated ) {
			return InformationReason::InvalidSignature;
		}

		return null !== $definite && null !== self::definite( $indicated ) && $indicated !== $definite ? InformationReason::Conflict : null;
	}

	/**
	 * $status when it is `generated` or `edited`, otherwise null.
	 *
	 * @param Status|null $status Status.
	 */
	private static function definite( ?Status $status ): ?Status {
		return Status::Generated === $status || Status::Edited === $status ? $status : null;
	}
}
