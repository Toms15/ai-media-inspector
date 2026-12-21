<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureCheck;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Detection result value object.
 */
final class DetectionResultTest extends TestCase {

	public function test_keeps_every_signal_even_when_they_conflict(): void {
		$xmp  = new Signal( SignalKind::DigitalSourceType, 'trainedAlgorithmicMedia', Container::Xmp, Confidence::High );
		$c2pa = new Signal( SignalKind::DigitalSourceType, 'compositeWithTrainedAlgorithmicMedia', Container::C2pa, Confidence::High );
		$date = new DateTimeImmutable( '2026-12-01T10:00:00Z' );

		$result = new DetectionResult( Status::Edited, array( $xmp, $c2pa ), 'Adobe Firefly', $date, C2paPresence::Embedded, SignatureState::Untrusted, '1.0.0' );

		$this->assertSame( Status::Edited, $result->status );
		$this->assertSame( array( $xmp, $c2pa ), $result->signals );
		$this->assertSame( 'Adobe Firefly', $result->tool );
		$this->assertSame( $date, $result->creation_date );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
		$this->assertSame( SignatureState::Untrusted, $result->signature_state );
		$this->assertSame( '1.0.0', $result->detector_version );
		$this->assertNull( $result->error );
	}

	public function test_the_deciding_signal_is_told_only_while_it_gives_the_status(): void {
		$weak   = new Signal( SignalKind::KnownGenerator, 'Midjourney', Container::Exif, Confidence::Low );
		$strong = new Signal( SignalKind::GenerationParameters, 'parameters', Container::PngText, Confidence::Medium );
		$result = new DetectionResult( Status::Generated, array( $weak, $strong ), null, null, C2paPresence::None, SignatureState::Unsigned, '1.0.0' );

		$this->assertSame( $strong, $result->verdict()?->signal );
		$this->assertSame( Confidence::Medium, $result->verdict()->confidence );
		$this->assertNull( $result->with_status( Status::Error, 'Gone.' )->verdict() );
	}

	public function test_strings_are_bounded(): void {
		$long   = str_repeat( 'x', 2000 );
		$result = new DetectionResult( Status::Error, array(), $long, null, C2paPresence::None, SignatureState::Unsigned, $long, $long );

		$this->assertSame( DetectionResult::MAX_TOOL_LENGTH, strlen( (string) $result->tool ) );
		$this->assertSame( DetectionResult::MAX_DETECTOR_VERSION_LENGTH, strlen( $result->detector_version ) );
		$this->assertSame( DetectionResult::MAX_ERROR_LENGTH, strlen( (string) $result->error ) );
	}

	/**
	 * Each case: a Remote manifest URI that must be kept.
	 *
	 * @return array<string, array{string}>
	 */
	public static function remote_references(): array {
		return array(
			'adobe manifest'    => array( 'https://cai-manifests.adobe.com/manifests/urn-c2pa-0d3f5e2a-6b1c-4f7e-9a8d-2c4b6e8f0a1b-adobe' ),
			'exactly 255 bytes' => array( 'https://example.com/' . str_repeat( 'a', 235 ) ),
		);
	}

	/**
	 * A real Adobe reference and one of exactly the maximum length are kept.
	 *
	 * @dataProvider remote_references
	 *
	 * @param string $uri Remote manifest URI.
	 */
	public function test_keeps_a_remote_manifest_reference( string $uri ): void {
		$result = new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::RemoteReference, SignatureState::NotVerified, '1.0.0', null, true, $uri );

		$this->assertSame( C2paPresence::RemoteReference, $result->c2pa_presence );
		$this->assertSame( $uri, $result->remote_manifest_uri );
	}

	/**
	 * Each case: C2PA presence, signature state, readable, remote manifest URI.
	 *
	 * @return array<string, array{C2paPresence, SignatureState, bool, string|null}>
	 */
	public static function inconsistent(): array {
		$uri = 'https://example.com/m';

		return array(
			'nothing but signed'                 => array( C2paPresence::None, SignatureState::Valid, true, null ),
			'embedded but unsigned'              => array( C2paPresence::Embedded, SignatureState::Unsigned, true, null ),
			'remote reference but unsigned'      => array( C2paPresence::RemoteReference, SignatureState::Unsigned, true, $uri ),
			'remote reference but valid'         => array( C2paPresence::RemoteReference, SignatureState::Valid, true, $uri ),
			'remote reference without its uri'   => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, null ),
			'uri without a remote reference'     => array( C2paPresence::Embedded, SignatureState::NotVerified, true, $uri ),
			'uri with nothing'                   => array( C2paPresence::None, SignatureState::Unsigned, true, $uri ),
			'unreadable without a store'         => array( C2paPresence::None, SignatureState::Unsigned, false, null ),
			'unreadable remote reference'        => array( C2paPresence::RemoteReference, SignatureState::NotVerified, false, $uri ),
			'remote reference over http'         => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'http://example.com/m' ),
			'remote reference over 255 bytes'    => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'https://example.com/' . str_repeat( 'a', 236 ) ),
			'remote reference with a line feed'  => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, $uri . "\n" ),
			'remote reference to host "."'       => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'https://./m' ),
			'remote reference to host "-."'      => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'https://-./m' ),
			'remote reference to an empty label' => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'https://example..com/m' ),
			'remote reference to a hyphen edge'  => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'https://-example.com/m' ),
		);
	}

	/**
	 * `unsigned` exactly with no C2PA provenance, a URI exactly with a Remote
	 * manifest reference (never verified), unreadable only when embedded.
	 *
	 * @dataProvider inconsistent
	 *
	 * @param C2paPresence   $presence  C2PA presence claimed.
	 * @param SignatureState $signature Signature state claimed.
	 * @param bool           $readable  Readability claimed.
	 * @param string|null    $uri       Remote manifest URI claimed.
	 */
	public function test_rejects_an_inconsistent_c2pa_combination( C2paPresence $presence, SignatureState $signature, bool $readable, ?string $uri ): void {
		$this->expectException( InvalidArgumentException::class );

		new DetectionResult( Status::NoMarker, array(), null, null, $presence, $signature, '1.0.0', null, $readable, $uri );
	}

	public function test_verifier_details_come_only_with_a_verified_state(): void {
		$build = static fn( SignatureState $state, bool $ingredient, ?string $version ): DetectionResult => new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::Embedded, $state, '1.0.0', null, true, null, null, $ingredient, array(), $version );

		$this->assertTrue( $build( SignatureState::Valid, true, 'c2patool 0.29.1' )->ingredient_failure );
		foreach ( array( array( SignatureState::NotVerified, true, null ), array( SignatureState::Invalid, true, null ), array( SignatureState::NotVerified, false, 'c2patool 0.29.1' ) ) as [ $state, $ingredient, $version ] ) {
			try {
				$build( $state, $ingredient, $version );
				$this->fail( 'Accepted ' . $state->value . ( $ingredient ? ' with an ingredient failure' : ' with a verifier version' ) . '.' );
			} catch ( InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_a_check_keeps_an_error_and_leaves_a_file_without_a_store_alone(): void {
		$check  = new SignatureCheck( SignatureState::Invalid, false, array( 'assertion.dataHash.mismatch', 'not a code', str_repeat( 'a', 65 ) ), 'c2patool 0.29.1' );
		$error  = ( new DetectionResult( Status::Error, array(), null, null, C2paPresence::Embedded, SignatureState::NotVerified, '1.0.0', 'Truncated store.', false ) )->verified( $check );
		$remote = new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::RemoteReference, SignatureState::NotVerified, '1.0.0', null, true, 'https://example.com/m' );

		$this->assertSame( Status::Error, $error->status );
		$this->assertSame( SignatureState::Invalid, $error->signature_state );
		$this->assertSame( array( 'assertion.dataHash.mismatch' ), $error->signature_failures, 'Only codes are kept.' );
		$this->assertSame( 'c2patool 0.29.1', $error->verifier_version );
		$this->assertSame( $remote, $remote->verified( $check ) );
	}
}
