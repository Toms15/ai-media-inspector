<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalGroups;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use PHPUnit\Framework\TestCase;

/**
 * The groups of the technical details (#55, ADR 0017).
 */
final class SignalGroupsTest extends TestCase {

	private const NAMESPACE = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

	/**
	 * Each case: Signals by name in the order found, signature state, the
	 * deciding one, the other AI ones, other information with its reason,
	 * whether the others are Confirmations, and any ingredient failure.
	 *
	 * @return array<string, array{list<string>, SignatureState, ?string, list<string>, array<string, string>, bool, 6?: bool}>
	 */
	public static function cases(): array {
		$none  = SignatureState::Unsigned;
		$valid = SignatureState::Valid;
		$wrong = SignatureState::Invalid;

		return array(
			'nothing'                             => array( array(), $none, null, array(), array(), false ),
			'information alone'                   => array(
				array( 'xmp capture', 'watermark' ),
				$valid,
				null,
				array(),
				array(
					'xmp capture' => 'not_a_marker',
					'watermark'   => 'information_only',
				),
				false,
			),
			'iptc generated, confirmed'           => array( array( 'generator', 'xmp generated', 'parameters', 'watermark' ), $valid, 'xmp generated', array( 'generator', 'parameters' ), array( 'watermark' => 'information_only' ), true ),
			'c2pa generated, confirmed'           => array( array( 'xmp generated', 'c2pa generated' ), $valid, 'c2pa generated', array( 'xmp generated' ), array(), true ),
			'c2pa ingredient gives the status'    => array( array( 'mention', 'parent generated' ), $valid, 'parent generated', array( 'mention' ), array(), true ),
			'parameters decide, other traces'     => array( array( 'parameters', 'mention', 'xmp capture' ), $none, 'parameters', array( 'mention' ), array( 'xmp capture' => 'not_a_marker' ), false ),
			'parameters decide, c2pa agrees'      => array( array( 'parameters', 'parent generated' ), $valid, 'parameters', array( 'parent generated' ), array(), true ),
			'edited conflicts with generated'     => array( array( 'xmp edited', 'c2pa generated', 'generator' ), $valid, 'c2pa generated', array( 'generator' ), array( 'xmp edited' => 'conflict' ), true ),
			'generated conflicts with edited'     => array( array( 'xmp edited', 'parameters' ), $none, 'xmp edited', array(), array( 'parameters' => 'conflict' ), true ),
			'review decides, nothing confirms it' => array( array( 'xmp composite', 'parameters' ), $none, 'xmp composite', array( 'parameters' ), array(), false ),
			'invalid signature does not count'    => array( array( 'c2pa generated', 'xmp generated' ), $wrong, 'xmp generated', array(), array( 'c2pa generated' => 'invalid_signature' ), true ),
			'invalid signature alone'             => array(
				array( 'c2pa generated', 'c2pa capture' ),
				$wrong,
				null,
				array(),
				array(
					'c2pa generated' => 'invalid_signature',
					'c2pa capture'   => 'not_a_marker',
				),
				false,
			),
			'ingredient failure, review at most'  => array( array( 'parameters', 'component generated', 'parent generated' ), $valid, 'parameters', array( 'component generated', 'parent generated' ), array(), false, true ),
		);
	}

	/**
	 * Every Signal is in one group, in the order found.
	 *
	 * @dataProvider cases
	 *
	 * @param string[]       $names       Signals found.
	 * @param SignatureState $signature   Signature state.
	 * @param string|null    $deciding    The deciding one.
	 * @param string[]       $traces      Other AI Signals.
	 * @param string[]       $information Reasons of the other information, by Signal.
	 * @param bool           $confirmed   Whether $traces are Confirmations.
	 * @param bool           $failure     Whether an ingredient's manifest failed verification.
	 */
	public function test_groups_the_signals( array $names, SignatureState $signature, ?string $deciding, array $traces, array $information, bool $confirmed, bool $failure = false ): void {
		$signals = array_combine( $names, array_map( self::signal( ... ), $names ) );
		$groups  = SignalGroups::of( self::result( StatusDerivation::derive( $signals, $signature, $failure )->status, array_values( $signals ), $signature, $failure ) );
		$name    = static fn( Signal $signal ): string => (string) array_search( $signal, $signals, true );

		$this->assertSame( $deciding, null === $groups->deciding ? null : $name( $groups->deciding ) );
		$this->assertSame( $traces, array_map( $name, $groups->traces ) );
		$this->assertSame( $information, array_combine( array_map( $name, array_column( $groups->information, 0 ) ), array_column( array_column( $groups->information, 1 ), 'value' ) ) );
		$this->assertSame( $confirmed, $groups->confirmed );
	}

	public function test_nothing_decides_or_confirms_when_the_signals_no_longer_give_the_status(): void {
		$signals = array( self::signal( 'xmp generated' ), self::signal( 'xmp edited' ), self::signal( 'xmp capture' ) );

		$groups = SignalGroups::of( self::result( Status::Review, $signals, SignatureState::Unsigned ) );

		$this->assertNull( $groups->deciding );
		$this->assertFalse( $groups->confirmed );
		$this->assertSame( array( $signals[0], $signals[1] ), $groups->traces );
		$this->assertSame( array( $signals[2] ), array_column( $groups->information, 0 ) );
	}

	/**
	 * A Detection result with these Signals.
	 *
	 * @param Status         $status    Detected status.
	 * @param Signal[]       $signals   Signals.
	 * @param SignatureState $signature Signature state.
	 * @param bool           $failure   Whether an ingredient's manifest failed verification.
	 */
	private static function result( Status $status, array $signals, SignatureState $signature, bool $failure = false ): DetectionResult {
		$presence = SignatureState::Unsigned === $signature ? C2paPresence::None : C2paPresence::Embedded;

		return new DetectionResult( $status, $signals, null, null, $presence, $signature, '1.0.0', ingredient_failure: $failure );
	}

	/**
	 * A Signal by its name in cases().
	 *
	 * @param string $name Name.
	 */
	private static function signal( string $name ): Signal {
		$source = static fn( string $code, Container $container, Scope $scope = Scope::Active ): Signal => new Signal( SignalKind::DigitalSourceType, self::NAMESPACE . $code, $container, Confidence::High, $scope );

		return match ( $name ) {
			'xmp generated'    => $source( 'trainedAlgorithmicMedia', Container::Xmp ),
			'xmp edited'       => $source( 'compositeWithTrainedAlgorithmicMedia', Container::Xmp ),
			'xmp composite'    => $source( 'composite', Container::Xmp ),
			'xmp capture'      => $source( 'digitalCapture', Container::Xmp ),
			'c2pa generated'   => $source( 'trainedAlgorithmicMedia', Container::C2pa ),
			'c2pa capture'     => $source( 'digitalCapture', Container::C2pa ),
			'component generated' => $source( 'trainedAlgorithmicMedia', Container::C2pa, Scope::ComponentOf ),
			'parent generated' => $source( 'trainedAlgorithmicMedia', Container::C2pa, Scope::ParentOf ),
			'parameters'       => new Signal( SignalKind::GenerationParameters, 'parameters', Container::PngText, Confidence::Medium ),
			'generator'        => new Signal( SignalKind::KnownGenerator, 'Midjourney', Container::Exif, Confidence::Low ),
			'watermark'        => new Signal( SignalKind::DeclaredWatermark, '', Container::C2pa, Confidence::Low ),
			default            => new Signal( SignalKind::AiMention, 'AI generated', Container::Xmp, Confidence::Low, field: 'title' ),
		};
	}
}
