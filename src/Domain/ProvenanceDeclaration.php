<?php
/**
 * What a provenance standard contributes to an image.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Whether IPTC, or C2PA, declares AI in an image, is present without
 * declaring it, or is absent (ADR 0017). Presence is the one the Provenance
 * combinations use; only `generated` or `edited`, by the rules of
 * StatusDerivation, is a declaration of AI.
 */
enum ProvenanceDeclaration: string {

	case DeclaresAi = 'declares_ai';

	/**
	 * Present, and gives `review` at most: an ambiguous value, an ingredient
	 * whose relationship cannot be told, an invalid signature.
	 */
	case AsksForReview = 'asks_for_review';

	case Present = 'present';

	/**
	 * Present, with a C2PA AI disclosure and nothing stronger. Information
	 * only: it never decides the status, but it says how AI was used, so the
	 * manifest cannot be said not to declare AI.
	 */
	case Disclosure = 'disclosure';

	/**
	 * An embedded C2PA manifest store that could not be read in full and
	 * gave no declaration of AI.
	 */
	case Unreadable = 'unreadable';

	/**
	 * Only a Remote manifest reference, which is never retrieved (ADR 0010).
	 */
	case Remote = 'remote';

	case Absent = 'absent';

	/**
	 * Not found, in a file that was not read in full; for IPTC, also when a
	 * Digital Source Type, or an XMP packet that could hold one, was skipped as
	 * unreadable.
	 */
	case Unknown = 'unknown';

	/**
	 * What the Digital Source Type in the file's XMP, or in a PNG property chunk, says.
	 * When one, or an XMP packet that could hold one, was skipped as unreadable,
	 * it is not known.
	 *
	 * @param Analysis $analysis Stored Analysis.
	 */
	public static function iptc( Analysis $analysis ): self {
		if ( ! $analysis->result->iptc_present ) {
			return $analysis->read_in_full() && ! self::source_type_skipped( $analysis->result ) ? self::Absent : self::Unknown;
		}

		return self::declared( StatusDerivation::derive( self::source_types( $analysis->result, Container::IPTC_SOURCES ), SignatureState::Unsigned ) );
	}

	/**
	 * What the file's C2PA says, ingredients included.
	 *
	 * @param Analysis $analysis Stored Analysis.
	 */
	public static function c2pa( Analysis $analysis ): self {
		$result = $analysis->result;
		if ( C2paPresence::None === $result->c2pa_presence ) {
			return $analysis->read_in_full() ? self::Absent : self::Unknown;
		}
		if ( C2paPresence::RemoteReference === $result->c2pa_presence ) {
			return self::Remote;
		}

		$declared = self::declared( StatusDerivation::derive( self::source_types( $result, array( Container::C2pa ) ), $result->signature_state, $result->ingredient_failure ) );

		if ( self::DeclaresAi !== $declared && ! $result->c2pa_readable ) {
			return self::Unreadable;
		}

		return self::Present === $declared && self::has_disclosure( $result ) ? self::Disclosure : $declared;
	}

	/**
	 * What a standard that is present says, from the Verdict of its Digital
	 * Source Types alone.
	 *
	 * @param Verdict $verdict Verdict.
	 */
	private static function declared( Verdict $verdict ): self {
		return match ( $verdict->status ) {
			Status::Generated, Status::Edited => self::DeclaresAi,
			Status::Review                    => self::AsksForReview,
			default                           => self::Present,
		};
	}

	/**
	 * Whether the C2PA manifest store holds an AI disclosure, of the file or
	 * of an ingredient.
	 *
	 * @param DetectionResult $result Detection result.
	 */
	private static function has_disclosure( DetectionResult $result ): bool {
		return in_array( SignalKind::AiDisclosure, array_column( $result->signals, 'kind' ), true );
	}

	/**
	 * Whether a Digital Source Type, or an XMP packet that could hold one, was
	 * skipped as unreadable. Only in a PNG can they be: other damaged XMP is a
	 * partial read (ADR 0008). ProvenanceQuery has the same rule in SQL.
	 *
	 * @param DetectionResult $result Detection result.
	 */
	private static function source_type_skipped( DetectionResult $result ): bool {
		foreach ( $result->skipped_text as $text ) {
			if ( in_array( array( $text->container, $text->field ), SkippedText::SOURCE_TYPE_PLACES, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The Digital Source Types read from some containers.
	 *
	 * @param DetectionResult $result     Detection result.
	 * @param Container[]     $containers Those of IPTC, or the C2PA manifest.
	 * @return list<Signal>
	 */
	private static function source_types( DetectionResult $result, array $containers ): array {
		return array_values(
			array_filter( $result->signals, static fn( Signal $s ): bool => SignalKind::DigitalSourceType === $s->kind && in_array( $s->container, $containers, true ) )
		);
	}
}
