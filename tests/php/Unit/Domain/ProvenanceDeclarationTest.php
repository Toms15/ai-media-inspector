<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\ProvenanceDeclaration as Declaration;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * What IPTC and C2PA each say (#55, ADR 0017).
 */
final class ProvenanceDeclarationTest extends TestCase {

	/**
	 * Each case: Digital Source Type in XMP or in a PNG property chunk, if any, and what IPTC says.
	 *
	 * @return array<string, array{?string, Declaration}>
	 */
	public static function iptc(): array {
		return array(
			'generated'       => array( 'trainedAlgorithmicMedia', Declaration::DeclaresAi ),
			'edited'          => array( 'compositeWithTrainedAlgorithmicMedia', Declaration::DeclaresAi ),
			'only for review' => array( 'composite', Declaration::AsksForReview ),
			'camera'          => array( 'digitalCapture', Declaration::Present ),
			'absent'          => array( null, Declaration::Absent ),
		);
	}

	/**
	 * A Digital Source Type in the C2PA manifest never counts as IPTC.
	 *
	 * @dataProvider iptc
	 *
	 * @param string|null $code     Digital Source Type in XMP or in a PNG property chunk.
	 * @param Declaration $expected What IPTC says.
	 */
	public function test_iptc( ?string $code, Declaration $expected ): void {
		foreach ( array( Container::Xmp, Container::PngProperty ) as $container ) {
			$signals = array( self::source( 'trainedAlgorithmicMedia', Container::C2pa ) );
			if ( null !== $code ) {
				$signals[] = self::source( $code, $container );
			}

			$this->assertSame( $expected, Declaration::iptc( self::analysis( $signals, SignatureState::Valid ) ), $container->value );
		}
	}

	/**
	 * Each case: the Analysis and what C2PA says.
	 *
	 * @return array<string, array{Analysis, Declaration}>
	 */
	public static function c2pa(): array {
		$ai        = self::source( 'trainedAlgorithmicMedia', Container::C2pa );
		$camera    = self::source( 'digitalCapture', Container::C2pa );
		$generator = new Signal( SignalKind::KnownGenerator, 'OpenAI', Container::C2pa, Confidence::Low );
		$disclosed = new Signal( SignalKind::AiDisclosure, 'modelType: c2pa.types.model', Container::C2pa, Confidence::Low );
		$valid     = SignatureState::Valid;

		return array(
			'generated'                    => array( self::analysis( array( $ai ), $valid ), Declaration::DeclaresAi ),
			'edit of a generated parent'   => array( self::analysis( array( self::source( 'trainedAlgorithmicMedia', Container::C2pa, Scope::ParentOf ) ), $valid ), Declaration::DeclaresAi ),
			'the parent fails its check'   => array( self::analysis( array( self::source( 'trainedAlgorithmicMedia', Container::C2pa, Scope::ParentOf ) ), $valid, failure: true ), Declaration::AsksForReview ),
			'unknown relationship'         => array( self::analysis( array( self::source( 'trainedAlgorithmicMedia', Container::C2pa, Scope::Ingredient ) ), $valid ), Declaration::AsksForReview ),
			'invalid signature'            => array( self::analysis( array( $ai ), SignatureState::Invalid ), Declaration::AsksForReview ),
			'camera'                       => array( self::analysis( array( $camera ), $valid ), Declaration::Present ),
			'camera with an ai disclosure' => array( self::analysis( array( $camera, $disclosed ), $valid ), Declaration::Disclosure ),
			'an ai disclosure alone'       => array( self::analysis( array( $disclosed ), $valid ), Declaration::Disclosure ),
			'generated and disclosed'      => array( self::analysis( array( $ai, $disclosed ), $valid ), Declaration::DeclaresAi ),
			'a generator name only'        => array( self::analysis( array( $generator ), $valid ), Declaration::Present ),
			'iptc is not c2pa'             => array( self::analysis( array( self::source( 'trainedAlgorithmicMedia', Container::Xmp ) ), $valid ), Declaration::Present ),
			'unreadable'                   => array( self::analysis( array(), SignatureState::NotVerified, false ), Declaration::Unreadable ),
			'unreadable, active one reads' => array( self::analysis( array( $ai ), SignatureState::NotVerified, false ), Declaration::DeclaresAi ),
			'absent'                       => array( self::analysis( array(), SignatureState::Unsigned ), Declaration::Absent ),
		);
	}

	/**
	 * What C2PA says.
	 *
	 * @dataProvider c2pa
	 *
	 * @param Analysis    $analysis Analysis.
	 * @param Declaration $expected What C2PA says.
	 */
	public function test_c2pa( Analysis $analysis, Declaration $expected ): void {
		$this->assertSame( $expected, Declaration::c2pa( $analysis ) );
	}

	public function test_a_remote_reference_is_neither_read_nor_absent(): void {
		$result = new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::RemoteReference, SignatureState::NotVerified, '1.0.0', null, true, 'https://example.com/m' );

		$this->assertSame( Declaration::Remote, Declaration::c2pa( new Analysis( $result, null, null, new DateTimeImmutable() ) ) );
	}

	public function test_nothing_is_absent_in_a_file_not_read_in_full(): void {
		$result = new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '1.0.0' );
		foreach ( array(
			new Analysis( $result, null, null, new DateTimeImmutable(), processed_only: true ),
			new Analysis( $result->with_status( Status::Error, 'Damaged.' ), null, null, new DateTimeImmutable() ),
		) as $analysis ) {
			$this->assertSame( Declaration::Unknown, Declaration::iptc( $analysis ) );
			$this->assertSame( Declaration::Unknown, Declaration::c2pa( $analysis ) );
		}
	}

	/**
	 * A Digital Source Type Signal.
	 *
	 * @param string    $code      IPTC code.
	 * @param Container $container Where it was read.
	 * @param Scope     $scope     Active manifest or ingredient.
	 */
	private static function source( string $code, Container $container, Scope $scope = Scope::Active ): Signal {
		return new Signal( SignalKind::DigitalSourceType, 'http://cv.iptc.org/newscodes/digitalsourcetype/' . $code, $container, Confidence::High, $scope );
	}

	/**
	 * An Analysis of a file read in full; its status plays no part.
	 *
	 * @param Signal[]       $signals   Signals.
	 * @param SignatureState $signature Unsigned for no C2PA, otherwise an embedded store.
	 * @param bool           $readable  Whether the store was readable.
	 * @param bool           $failure   Whether an ingredient's manifest failed verification.
	 */
	private static function analysis( array $signals, SignatureState $signature, bool $readable = true, bool $failure = false ): Analysis {
		$presence = SignatureState::Unsigned === $signature ? C2paPresence::None : C2paPresence::Embedded;

		return new Analysis( new DetectionResult( Status::Review, $signals, null, null, $presence, $signature, '1.0.0', null, $readable, ingredient_failure: $failure ), null, null, new DateTimeImmutable() );
	}
}
