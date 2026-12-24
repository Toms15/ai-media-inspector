<?php
/**
 * Detected status derivation.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Draws the Detected status from a file's Signals (decisions 1, 10 and 11
 * in #1). Pure: it never drops or changes a Signal.
 *
 * Sources, from the highest: Digital Source Type in the C2PA active manifest,
 * Digital Source Type in XMP/IPTC, then in a PNG property chunk, a certain AIGC label, generation parameters
 * (PNG or EXIF), C2PA ingredients, IPTC AI fields and an uncertain AIGC label, known generator, AI mention in free text (ADR 0016). Only Signals that indicate AI take part; the highest source
 * among them decides, and within one source the strongest status wins
 * (generated > edited > review). A C2PA manifest with no AI Signal changes
 * nothing. The rules, and why, are in docs/adr/0007-status-derivation-rules.md.
 */
final class StatusDerivation {

	private const SOURCE_C2PA_ACTIVE = 9;
	private const SOURCE_METADATA    = 8;
	private const SOURCE_PROPERTY    = 7;
	private const SOURCE_AIGC        = 6;
	private const SOURCE_PARAMETERS  = 5;
	private const SOURCE_INGREDIENT  = 4;
	private const SOURCE_IPTC_AI     = 3;
	private const SOURCE_GENERATOR   = 2;
	private const SOURCE_MENTION     = 1;

	/**
	 * The Verdict for a file's Signals.
	 *
	 * @param Signal[]       $signals            Every Signal found in the file.
	 * @param SignatureState $signature          Signature state of its C2PA manifest.
	 * @param bool           $ingredient_failure Whether a Signature verifier found a failure only in an ingredient's manifest: every ingredient Signal then gives `review` at most (ADR 0015).
	 */
	public static function derive( array $signals, SignatureState $signature, bool $ingredient_failure = false ): Verdict {
		$invalid = SignatureState::Invalid === $signature;

		if ( $invalid ) {
			// A verified invalid signature: C2PA does not win.
			$signals = array_values(
				array_filter( $signals, static fn( Signal $s ): bool => Container::C2pa !== $s->container )
			);
		}

		// Ranked as by_precedence() does, apart from an ingredient failure: it changes what an ingredient gives, not which one decides.
		$best      = null;
		$best_rank = self::rank( null );
		foreach ( $signals as $signal ) {
			$rank = self::rank( self::indication( $signal, false ) );
			if ( $rank > $best_rank ) { // Ties keep the earlier Signal.
				$best      = self::indication( $signal, $ingredient_failure );
				$best_rank = $rank;
			}
		}

		if ( $invalid && ( null === $best || Status::Review === $best['verdict']->status ) ) {
			return new Verdict( Status::Review, Confidence::Low, $best['verdict']->signal ?? null );
		}

		return null === $best ? new Verdict( Status::NoMarker ) : $best['verdict'];
	}

	/**
	 * The status one Signal gives on its own, or null when it does not
	 * indicate AI or, from a manifest with an invalid signature, does not count.
	 *
	 * @param Signal         $signal             Signal to read.
	 * @param SignatureState $signature          Signature state of the file's C2PA manifest.
	 * @param bool           $ingredient_failure Whether an ingredient's manifest failed verification.
	 */
	public static function indicated( Signal $signal, SignatureState $signature, bool $ingredient_failure = false ): ?Status {
		if ( SignatureState::Invalid === $signature && Container::C2pa === $signal->container ) {
			return null;
		}

		return self::indication( $signal, $ingredient_failure )['verdict']->status ?? null;
	}

	/**
	 * The Signals from the one that would decide first to the weakest, those
	 * that do not indicate AI last; equal ones keep their order, so the first
	 * is the one derive() picks.
	 *
	 * @param Signal[] $signals Signals.
	 * @return list<Signal>
	 */
	public static function by_precedence( array $signals ): array {
		$ranked = array_map( static fn( Signal $s ): array => array( $s, self::rank( self::indication( $s, false ) ) ), array_values( $signals ) );
		usort( $ranked, static fn( array $a, array $b ): int => $b[1] <=> $a[1] );

		return array_column( $ranked, 0 );
	}

	/**
	 * What one Signal indicates on its own, with the rank of its source, or
	 * null if it does not indicate AI.
	 *
	 * @param Signal $signal             Signal to read.
	 * @param bool   $ingredient_failure Whether an ingredient's manifest failed verification.
	 * @return array{source: int, verdict: Verdict}|null
	 */
	private static function indication( Signal $signal, bool $ingredient_failure ): ?array {
		$status = match ( $signal->kind ) {
			SignalKind::DigitalSourceType    => DigitalSourceType::classify( $signal->value ),
			SignalKind::AigcLabel            => self::aigc( $signal )->status(),
			SignalKind::GenerationParameters => Status::Generated,
			SignalKind::KnownGenerator,
			SignalKind::AiMention,
			SignalKind::IptcAiField          => Status::Review,
			SignalKind::AiDisclosure,
			SignalKind::DeclaredWatermark,
			SignalKind::IptcAiInformation    => null,
		};

		if ( null === $status ) {
			return null;
		}

		if ( Scope::Active !== $signal->scope ) {
			return self::ingredient( $signal, $status, $ingredient_failure );
		}

		[ $source, $cap ] = match ( $signal->kind ) {
			SignalKind::DigitalSourceType    => array(
				match ( $signal->container ) {
					Container::C2pa        => self::SOURCE_C2PA_ACTIVE,
					Container::PngProperty => self::SOURCE_PROPERTY,
					default                => self::SOURCE_METADATA,
				},
				Container::PngProperty === $signal->container ? Confidence::Medium : Confidence::High,
			),
			// Uncertain, it ranks low so that its review cannot hide generation parameters.
			SignalKind::AigcLabel            => array(
				AigcLabel::Generated === self::aigc( $signal ) ? self::SOURCE_AIGC : self::SOURCE_IPTC_AI,
				self::aigc( $signal )->confidence(),
			),
			SignalKind::GenerationParameters => array( self::SOURCE_PARAMETERS, Confidence::Medium ),
			SignalKind::IptcAiField          => array( self::SOURCE_IPTC_AI, Confidence::Low ),
			SignalKind::KnownGenerator       => array( self::SOURCE_GENERATOR, Confidence::Low ),
			SignalKind::AiMention            => array( self::SOURCE_MENTION, Confidence::Low ),
		};

		return array(
			'source'  => $source,
			'verdict' => new Verdict( $status, self::at_most( $signal->confidence, $cap ), $signal ),
		);
	}

	/**
	 * What an AIGC label's Signal says; a value of no known meaning is uncertain.
	 *
	 * @param Signal $signal AIGC label Signal.
	 */
	private static function aigc( Signal $signal ): AigcLabel {
		return AigcLabel::tryFrom( $signal->value ) ?? AigcLabel::Uncertain;
	}

	/**
	 * Decision 10: an AI Signal in a `parentOf` ingredient gives the parent's
	 * status, in a `componentOf` ingredient `edited`, otherwise `review`.
	 * After an ingredient failure, every ingredient gives `review` at low
	 * confidence, as Signals from an invalid manifest do (ADR 0015).
	 *
	 * @param Signal $signal             Ingredient Signal.
	 * @param Status $status             What the Signal indicates on its own.
	 * @param bool   $ingredient_failure Whether an ingredient's manifest failed verification.
	 * @return array{source: int, verdict: Verdict}
	 */
	private static function ingredient( Signal $signal, Status $status, bool $ingredient_failure ): array {
		$definite = Status::Generated === $status || Status::Edited === $status;

		[ $status, $cap ] = match ( true ) {
			$ingredient_failure                                              => array( Status::Review, Confidence::Low ),
			Scope::ParentOf === $signal->scope && Status::Review !== $status => array( $status, Confidence::Medium ),
			Scope::ComponentOf === $signal->scope && $definite               => array( Status::Edited, Confidence::Medium ),
			default                                                          => array( Status::Review, Confidence::Low ),
		};

		return array(
			'source'  => self::SOURCE_INGREDIENT,
			'verdict' => new Verdict( $status, self::at_most( $signal->confidence, $cap ), $signal ),
		);
	}

	/**
	 * The place of an indication: a higher source first, then, within one
	 * source, the stronger status. Below all the others when there is none.
	 *
	 * @param array{source: int, verdict: Verdict}|null $indication What a Signal indicates.
	 * @return array{int, int}
	 */
	private static function rank( ?array $indication ): array {
		return null === $indication ? array( 0, 0 ) : array( $indication['source'], self::strength( $indication['verdict']->status ) );
	}

	/**
	 * Ordering of AI statuses: review < edited < generated.
	 *
	 * @param Status $status Status indicated by a Signal.
	 */
	private static function strength( Status $status ): int {
		return match ( $status ) {
			Status::Generated => 3,
			Status::Edited    => 2,
			default           => 1,
		};
	}

	/**
	 * The lower of two confidences.
	 *
	 * @param Confidence $confidence Reported confidence.
	 * @param Confidence $cap        Highest confidence the rule allows.
	 */
	private static function at_most( Confidence $confidence, Confidence $cap ): Confidence {
		$order = array( Confidence::Low, Confidence::Medium, Confidence::High );

		return array_search( $confidence, $order, true ) <= array_search( $cap, $order, true ) ? $confidence : $cap;
	}
}
