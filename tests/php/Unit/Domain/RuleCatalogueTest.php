<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Precedence;
use AiMediaInspector\Domain\RuleCatalogue;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use AiMediaInspector\Domain\StoredValue;
use PHPUnit\Framework\TestCase;

/**
 * The Rule catalogue (ADR 0019) against what the Detector does: the Signals
 * of the shared corpus and the precedence StatusDerivation applies.
 */
final class RuleCatalogueTest extends TestCase {

	private const CORPUS = __DIR__ . '/../../../corpus';

	/**
	 * The kind, container and scope of every Signal the corpus expects.
	 *
	 * @return list<Signal>
	 */
	private static function corpus_signals(): array {
		$signals = array();
		$files   = glob( self::CORPUS . '/*/*.json' );
		foreach ( false === $files ? array() : $files as $json ) {
			$case = json_decode( (string) file_get_contents( $json ), true, 8, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
			foreach ( is_array( $case ) ? $case['signals'] : array() as $s ) {
				$signals[] = new Signal( SignalKind::from( $s['kind'] ), (string) $s['value'], Container::from( $s['container'] ), Confidence::from( $s['confidence'] ), Scope::from( $s['scope'] ), $s['field'] ?? null );
			}
		}

		return $signals;
	}

	public function test_the_containers_are_exactly_those_the_detector_reads_each_kind_from(): void {
		$read = array();
		foreach ( self::corpus_signals() as $signal ) {
			$read[ $signal->kind->value ][ $signal->container->value ] = true;
		}

		foreach ( SignalKind::cases() as $kind ) {
			$declared = array_map( static fn( Container $c ): string => $c->value, RuleCatalogue::rule( $kind )->containers );
			$found    = array_keys( $read[ $kind->value ] ?? array() );
			sort( $declared );
			sort( $found );
			$this->assertSame( $declared, $found, $kind->value );
		}
	}

	public function test_each_signal_alone_gives_exactly_what_its_entry_says(): void {
		$order   = array( Confidence::Low, Confidence::Medium, Confidence::High );
		$reached = array();

		// The corpus, and the Digital Source Type codes it lacks.
		$signals = self::corpus_signals();
		foreach ( array( 'composite', 'compositeSynthetic', 'virtualRecording' ) as $code ) {
			$signals[] = new Signal( SignalKind::DigitalSourceType, 'http://cv.iptc.org/newscodes/digitalsourcetype/' . $code, Container::Xmp, Confidence::High );
		}

		foreach ( $signals as $signal ) {
			$rule    = RuleCatalogue::rule( $signal->kind );
			$verdict = StatusDerivation::derive( array( $signal ), SignatureState::NotVerified );
			$label   = $signal->kind->value . ' ' . $signal->value;

			if ( ! $rule->decides() ) {
				$this->assertNull( $rule->confidence );
				$this->assertSame( Status::NoMarker, $verdict->status, $label . ' is information only.' );
				continue;
			}

			if ( Status::NoMarker === $verdict->status ) {
				// Only a Digital Source Type value that is not a Marker, such as digitalCapture.
				$this->assertSame( SignalKind::DigitalSourceType, $signal->kind, $label );
				continue;
			}

			$this->assertContains( $verdict->status, $rule->statuses, $label );
			$this->assertNotNull( $verdict->confidence );
			$this->assertNotNull( $rule->confidence );
			$this->assertLessThanOrEqual( array_search( $rule->confidence, $order, true ), array_search( $verdict->confidence, $order, true ), $label );
			$reached[ $signal->kind->value ]['statuses'][ $verdict->status->value ]        = true;
			$reached[ $signal->kind->value ]['confidences'][ $verdict->confidence->value ] = true;
		}

		// The converse: the entry claims nothing no Signal reaches.
		foreach ( SignalKind::cases() as $kind ) {
			$rule = RuleCatalogue::rule( $kind );
			if ( ! $rule->decides() || null === $rule->confidence ) {
				continue;
			}
			foreach ( $rule->statuses as $status ) {
				$this->assertArrayHasKey( $status->value, $reached[ $kind->value ]['statuses'] ?? array(), $kind->value . ' never gives ' . $status->value );
			}
			$this->assertArrayHasKey( $rule->confidence->value, $reached[ $kind->value ]['confidences'] ?? array(), $kind->value . ' never reaches ' . $rule->confidence->value );
		}
	}

	public function test_a_name_a_mention_or_an_iptc_ai_field_never_confirms_ai(): void {
		foreach ( array( SignalKind::KnownGenerator, SignalKind::AiMention, SignalKind::IptcAiField ) as $kind ) {
			$this->assertSame( array( Status::Review ), RuleCatalogue::rule( $kind )->statuses, $kind->value );
		}
	}

	public function test_field_names_are_stored_never_their_text(): void {
		foreach ( self::corpus_signals() as $signal ) {
			if ( in_array( RuleCatalogue::rule( $signal->kind )->stored, array( StoredValue::FieldName, StoredValue::FieldNameAndTool ), true ) ) {
				$this->assertMatchesRegularExpression( '/^[A-Za-z][A-Za-z0-9_-]{0,39}$/', $signal->value, $signal->kind->value );
			}
		}
	}

	public function test_the_ladder_has_a_step_for_every_kind_that_decides_and_none_for_information(): void {
		$stepped = array_unique( array_map( static fn( Precedence $p ): string => $p->kind()->value, Precedence::cases() ) );

		foreach ( SignalKind::cases() as $kind ) {
			$this->assertSame( RuleCatalogue::rule( $kind )->decides(), in_array( $kind->value, $stepped, true ), $kind->value );
		}
	}

	public function test_each_step_of_the_ladder_outranks_every_lower_one(): void {
		$steps = Precedence::cases();

		foreach ( $steps as $high => $higher ) {
			foreach ( array_slice( $steps, $high + 1 ) as $lower ) {
				// The lower one first, so a tie could not let the higher one win.
				$winner  = self::example( $higher );
				$verdict = StatusDerivation::derive( array( self::example( $lower ), $winner ), SignatureState::NotVerified );
				$this->assertSame( $winner, $verdict->signal, $higher->value . ' over ' . $lower->value );
			}
		}
	}

	/**
	 * A Signal at one step of the ladder; the higher steps give the weaker
	 * status where they can, so only the step decides.
	 *
	 * @param Precedence $step Step.
	 */
	private static function example( Precedence $step ): Signal {
		$iptc = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

		return match ( $step ) {
			Precedence::C2paActiveSourceType => new Signal( SignalKind::DigitalSourceType, $iptc . 'composite', Container::C2pa, Confidence::High ),
			Precedence::XmpSourceType        => new Signal( SignalKind::DigitalSourceType, $iptc . 'composite', Container::Xmp, Confidence::High ),
			Precedence::PngPropertySourceType => new Signal( SignalKind::DigitalSourceType, $iptc . 'composite', Container::PngProperty, Confidence::Medium ),
			Precedence::AigcLabel            => new Signal( SignalKind::AigcLabel, 'generated', Container::Xmp, Confidence::Medium ),
			Precedence::GenerationParameters => new Signal( SignalKind::GenerationParameters, 'parameters', Container::PngText, Confidence::Medium ),
			Precedence::C2paIngredient       => new Signal( SignalKind::DigitalSourceType, $iptc . 'trainedAlgorithmicMedia', Container::C2pa, Confidence::High, Scope::Ingredient ),
			Precedence::IptcAiField          => new Signal( SignalKind::IptcAiField, 'AISystemUsed', Container::Xmp, Confidence::Low ),
			Precedence::KnownGenerator       => new Signal( SignalKind::KnownGenerator, 'Generator', Container::Exif, Confidence::Low ),
			Precedence::AiMention            => new Signal( SignalKind::AiMention, 'AI generated', Container::Xmp, Confidence::Low, field: 'description' ),
		};
	}
}
