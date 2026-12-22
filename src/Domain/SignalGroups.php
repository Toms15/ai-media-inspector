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
 * the order it was found.
 */
final class SignalGroups {

	/**
	 * Builds the groups.
	 *
	 * @param Signal|null $deciding    The Signal that decided the status, if one did.
	 * @param Signal[]    $traces      The other AI Signals that do not conflict with the status.
	 * @param Signal[]    $information Signals that conflict with the status, do not count, or do not indicate AI.
	 * @param bool        $confirmed   Whether $traces are Confirmations: a Digital Source Type in IPTC or C2PA already gives the status, `generated` or `edited`.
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

			$indicated = StatusDerivation::indicated( $signal, $result->signature_state, $result->ingredient_failure );
			$conflicts = null !== $definite && null !== self::definite( $indicated ) && $indicated !== $definite;
			if ( null === $indicated || $conflicts ) {
				$information[] = $signal;
			} else {
				$traces[] = $signal;
			}
		}

		$source_types = array_filter( $result->signals, static fn( Signal $s ): bool => SignalKind::DigitalSourceType === $s->kind );
		$confirmed    = null !== $definite && StatusDerivation::derive( $source_types, $result->signature_state, $result->ingredient_failure )->status === $definite;

		return new self( $deciding, $traces, $information, $confirmed );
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
