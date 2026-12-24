<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use PHPUnit\Framework\TestCase;

/**
 * Decisions 1, 10 and 11 in #1.
 */
final class StatusDerivationTest extends TestCase {

	private const GENERATED = 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';
	private const EDITED    = 'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia';
	private const COMPOSITE = 'http://cv.iptc.org/newscodes/digitalsourcetype/composite';
	private const CAMERA    = 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture';

	/**
	 * Each case: signals, signature state, expected status, expected confidence.
	 *
	 * @return array<string, array{list<Signal>, SignatureState, Status, ?Confidence}>
	 */
	public static function cases(): array {
		$unsigned = SignatureState::Unsigned;
		$valid    = SignatureState::Valid;

		return array(
			// Single sources.
			'no signal'                         => array( array(), $unsigned, Status::NoMarker, null ),
			'xmp generated'                     => array( array( self::xmp( self::GENERATED ) ), $unsigned, Status::Generated, Confidence::High ),
			'xmp edited'                        => array( array( self::xmp( self::EDITED ) ), $unsigned, Status::Edited, Confidence::High ),
			'iptc generated'                    => array( array( self::dst( self::GENERATED, Container::Iptc ) ), $unsigned, Status::Generated, Confidence::High ),
			'png property, medium at most'      => array( array( self::dst( self::GENERATED, Container::PngProperty ) ), $unsigned, Status::Generated, Confidence::Medium ),
			'xmp non-AI value'                  => array( array( self::xmp( self::CAMERA ) ), $unsigned, Status::NoMarker, null ),
			'xmp unreadable value'              => array( array( self::xmp( 'garbage' ) ), $unsigned, Status::NoMarker, null ),
			'png parameters, medium at most'    => array( array( self::png_parameters() ), $unsigned, Status::Generated, Confidence::Medium ),
			'known generator only'              => array( array( self::known_generator() ), $unsigned, Status::Review, Confidence::Low ),

			// C2PA presence alone changes nothing, whatever the signature says.
			'c2pa alone, not verified'          => array( array(), SignatureState::NotVerified, Status::NoMarker, null ),
			'c2pa alone, valid'                 => array( array(), $valid, Status::NoMarker, null ),
			'camera c2pa, valid'                => array( array( self::c2pa( self::CAMERA ) ), $valid, Status::NoMarker, null ),

			// Precedence: C2PA active DST > XMP/IPTC DST > generation parameters (PNG or EXIF) > known generator.
			'c2pa beats xmp'                    => array( array( self::xmp( self::GENERATED ), self::c2pa( self::EDITED ) ), $valid, Status::Edited, Confidence::High ),
			'xmp beats png parameters'          => array( array( self::png_parameters(), self::xmp( self::EDITED ) ), $unsigned, Status::Edited, Confidence::High ),
			'png parameters beat generator'     => array( array( self::known_generator(), self::png_parameters() ), $unsigned, Status::Generated, Confidence::Medium ),
			'xmp review beats png parameters'   => array( array( self::png_parameters(), self::xmp( self::COMPOSITE ) ), $unsigned, Status::Review, Confidence::High ),
			'non-AI c2pa does not mask xmp'     => array( array( self::c2pa( self::CAMERA ), self::xmp( self::GENERATED ) ), $valid, Status::Generated, Confidence::High ),
			'strongest within one source'       => array( array( self::xmp( self::COMPOSITE ), self::xmp( self::GENERATED ) ), $unsigned, Status::Generated, Confidence::High ),

			// Ingredients (decision 10).
			'parentOf inherits, medium'         => array( array( self::c2pa( self::GENERATED, Scope::ParentOf ) ), $valid, Status::Generated, Confidence::Medium ),
			'parentOf edited inherits'          => array( array( self::c2pa( self::EDITED, Scope::ParentOf ) ), $valid, Status::Edited, Confidence::Medium ),
			'componentOf is edited'             => array( array( self::c2pa( self::GENERATED, Scope::ComponentOf ) ), $valid, Status::Edited, Confidence::Medium ),
			'componentOf maybe-AI stays review' => array( array( self::c2pa( self::COMPOSITE, Scope::ComponentOf ) ), $valid, Status::Review, Confidence::Low ),
			'undistinguishable is review'       => array( array( self::c2pa( self::GENERATED, Scope::Ingredient ) ), $valid, Status::Review, Confidence::Low ),
			'active c2pa beats ingredient'      => array( array( self::c2pa( self::GENERATED, Scope::ParentOf ), self::c2pa( self::EDITED ) ), $valid, Status::Edited, Confidence::High ),
			'xmp beats ingredient'              => array( array( self::c2pa( self::GENERATED, Scope::ParentOf ), self::xmp( self::EDITED ) ), $valid, Status::Edited, Confidence::High ),
			'png parameters beat ingredient'    => array( array( self::c2pa( self::GENERATED, Scope::Ingredient ), self::png_parameters() ), $valid, Status::Generated, Confidence::Medium ),
			'exif parameters rank as png ones'  => array( array( self::c2pa( self::GENERATED, Scope::Ingredient ), self::known_generator(), self::exif_parameters() ), $valid, Status::Generated, Confidence::Medium ),
			'xmp beats exif parameters'         => array( array( self::exif_parameters(), self::xmp( self::EDITED ) ), $unsigned, Status::Edited, Confidence::High ),
			'ingredient beats generator'        => array( array( self::known_generator(), self::c2pa( self::GENERATED, Scope::ParentOf ) ), $valid, Status::Generated, Confidence::Medium ),

			// IPTC AI fields (ADR 0016): below ingredients, above a known generator; information alone is no Marker.
			'iptc ai field is review'           => array( array( self::iptc_ai( SignalKind::IptcAiField ) ), $unsigned, Status::Review, Confidence::Low ),
			'iptc ai information alone'         => array( array( self::iptc_ai( SignalKind::IptcAiInformation ) ), $unsigned, Status::NoMarker, null ),
			'ingredient beats iptc ai field'    => array( array( self::iptc_ai( SignalKind::IptcAiField ), self::c2pa( self::GENERATED, Scope::ParentOf ) ), $valid, Status::Generated, Confidence::Medium ),

			// AIGC label (ADR 0016): the certain one is in RuleCatalogueTest's ladder; an uncertain one ranks with the IPTC AI fields.
			'aigc label generated, medium'      => array( array( self::aigc( 'generated' ) ), $unsigned, Status::Generated, Confidence::Medium ),
			'aigc label uncertain is review'    => array( array( self::aigc( 'uncertain' ) ), $unsigned, Status::Review, Confidence::Low ),
			'aigc label of no known value'      => array( array( self::aigc( '1' ) ), $unsigned, Status::Review, Confidence::Low ),
			'parameters beat uncertain aigc'    => array( array( self::aigc( 'uncertain' ), self::png_parameters() ), $unsigned, Status::Generated, Confidence::Medium ),
			'ingredient beats uncertain aigc'   => array( array( self::aigc( 'uncertain' ), self::c2pa( self::GENERATED, Scope::ParentOf ) ), $valid, Status::Generated, Confidence::Medium ),

			// An AI mention in free text (ADR 0016): review at most, whatever it reports; the ladder is in RuleCatalogueTest.
			'ai mention is review, low'         => array( array( new Signal( SignalKind::AiMention, 'Midjourney', Container::Xmp, Confidence::High, field: 'title' ) ), $unsigned, Status::Review, Confidence::Low ),

			// Signature (decision 11): only a verified invalid signature stops C2PA winning.
			'untrusted c2pa still wins'         => array( array( self::xmp( self::GENERATED ), self::c2pa( self::EDITED ) ), SignatureState::Untrusted, Status::Edited, Confidence::High ),
			'not verified c2pa still wins'      => array( array( self::xmp( self::GENERATED ), self::c2pa( self::EDITED ) ), SignatureState::NotVerified, Status::Edited, Confidence::High ),
			'invalid c2pa is review'            => array( array( self::c2pa( self::GENERATED ) ), SignatureState::Invalid, Status::Review, Confidence::Low ),
			'invalid camera c2pa is review'     => array( array( self::c2pa( self::CAMERA ) ), SignatureState::Invalid, Status::Review, Confidence::Low ),
			'invalid c2pa ingredient is review' => array( array( self::c2pa( self::GENERATED, Scope::ParentOf ) ), SignatureState::Invalid, Status::Review, Confidence::Low ),
			'invalid c2pa, xmp still counts'    => array( array( self::c2pa( self::EDITED ), self::xmp( self::GENERATED ) ), SignatureState::Invalid, Status::Generated, Confidence::High ),
			'invalid c2pa, generator is review' => array( array( self::known_generator() ), SignatureState::Invalid, Status::Review, Confidence::Low ),
		);
	}

	/**
	 * Status and confidence drawn from the signals.
	 *
	 * @dataProvider cases
	 *
	 * @param Signal[]        $signals    Signals found.
	 * @param SignatureState  $signature  Signature state of the C2PA manifest.
	 * @param Status          $status     Expected status.
	 * @param Confidence|null $confidence Expected confidence.
	 */
	public function test_derives_status_from_signals( array $signals, SignatureState $signature, Status $status, ?Confidence $confidence ): void {
		$verdict = StatusDerivation::derive( $signals, $signature );

		$this->assertSame( $status, $verdict->status );
		$this->assertSame( $confidence, $verdict->confidence );
	}

	public function test_names_the_deciding_signal(): void {
		$winner = self::c2pa( self::EDITED );

		$this->assertSame( $winner, StatusDerivation::derive( array( self::xmp( self::GENERATED ), $winner ), SignatureState::Valid )->signal );

		// Both give review: the IPTC AI field ranks above the known generator.
		$iptc = self::iptc_ai( SignalKind::IptcAiField );
		$this->assertSame( $iptc, StatusDerivation::derive( array( self::known_generator(), $iptc ), SignatureState::Unsigned )->signal );
		$aigc = self::aigc( 'uncertain' );
		$this->assertSame( $aigc, StatusDerivation::derive( array( self::known_generator(), $aigc ), SignatureState::Unsigned )->signal );
		$this->assertNull( StatusDerivation::derive( array(), SignatureState::Unsigned )->signal );
	}

	public function test_invalid_signature_keeps_the_deciding_signal_outside_c2pa(): void {
		$xmp     = self::xmp( self::COMPOSITE );
		$verdict = StatusDerivation::derive( array( self::c2pa( self::GENERATED ), $xmp ), SignatureState::Invalid );

		$this->assertSame( Status::Review, $verdict->status );
		$this->assertSame( Confidence::Low, $verdict->confidence );
		$this->assertSame( $xmp, $verdict->signal );
		$this->assertNull( StatusDerivation::derive( array( self::c2pa( self::GENERATED ) ), SignatureState::Invalid )->signal );
	}

	/**
	 * A DST signal in XMP.
	 *
	 * @param string $value DST value.
	 */
	private static function xmp( string $value ): Signal {
		return self::dst( $value, Container::Xmp );
	}

	/**
	 * A DST signal in a C2PA manifest.
	 *
	 * @param string $value DST value.
	 * @param Scope  $scope Active manifest or ingredient.
	 */
	private static function c2pa( string $value, Scope $scope = Scope::Active ): Signal {
		return self::dst( $value, Container::C2pa, $scope );
	}

	/**
	 * A DST signal, as a detector would report it.
	 *
	 * @param string    $value     DST value.
	 * @param Container $container Where it was read.
	 * @param Scope     $scope     Active or ingredient.
	 */
	private static function dst( string $value, Container $container, Scope $scope = Scope::Active ): Signal {
		return new Signal( SignalKind::DigitalSourceType, $value, $container, Confidence::High, $scope );
	}

	/**
	 * PNG generation parameters, over-confidently reported.
	 */
	private static function png_parameters(): Signal {
		return new Signal( SignalKind::GenerationParameters, 'parameters', Container::PngText, Confidence::High );
	}

	/**
	 * EXIF generation parameters, over-confidently reported.
	 */
	private static function exif_parameters(): Signal {
		return new Signal( SignalKind::GenerationParameters, 'UserComment', Container::Exif, Confidence::High );
	}

	/**
	 * An IPTC AI field in XMP.
	 *
	 * @param SignalKind $kind IptcAiField or IptcAiInformation.
	 */
	private static function iptc_ai( SignalKind $kind ): Signal {
		return new Signal( $kind, 'AISystemUsed', Container::Xmp, Confidence::Low );
	}

	/**
	 * An AIGC label, over-confidently reported.
	 *
	 * @param string $says What it says.
	 */
	private static function aigc( string $says ): Signal {
		return new Signal( SignalKind::AigcLabel, $says, Container::Xmp, Confidence::High );
	}

	/**
	 * A known generator name in EXIF Software.
	 */
	private static function known_generator(): Signal {
		return new Signal( SignalKind::KnownGenerator, 'Midjourney', Container::Exif, Confidence::High );
	}
}
