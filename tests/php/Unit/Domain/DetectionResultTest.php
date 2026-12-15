<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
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

	public function test_strings_are_bounded(): void {
		$long   = str_repeat( 'x', 2000 );
		$result = new DetectionResult( Status::Error, array(), $long, null, C2paPresence::None, SignatureState::Unsigned, $long, $long );

		$this->assertSame( DetectionResult::MAX_TOOL_LENGTH, strlen( (string) $result->tool ) );
		$this->assertSame( DetectionResult::MAX_DETECTOR_VERSION_LENGTH, strlen( $result->detector_version ) );
		$this->assertSame( DetectionResult::MAX_ERROR_LENGTH, strlen( (string) $result->error ) );
	}

	public function test_keeps_a_remote_manifest_reference(): void {
		$uri    = 'https://cai-manifests.example.com/manifests/urn-c2pa-1234';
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
			'nothing but signed'                => array( C2paPresence::None, SignatureState::Valid, true, null ),
			'embedded but unsigned'             => array( C2paPresence::Embedded, SignatureState::Unsigned, true, null ),
			'remote reference but unsigned'     => array( C2paPresence::RemoteReference, SignatureState::Unsigned, true, $uri ),
			'remote reference but valid'        => array( C2paPresence::RemoteReference, SignatureState::Valid, true, $uri ),
			'remote reference without its uri'  => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, null ),
			'uri without a remote reference'    => array( C2paPresence::Embedded, SignatureState::NotVerified, true, $uri ),
			'uri with nothing'                  => array( C2paPresence::None, SignatureState::Unsigned, true, $uri ),
			'unreadable without a store'        => array( C2paPresence::None, SignatureState::Unsigned, false, null ),
			'unreadable remote reference'       => array( C2paPresence::RemoteReference, SignatureState::NotVerified, false, $uri ),
			'remote reference over http'        => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'http://example.com/m' ),
			'remote reference over 255 bytes'   => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, 'https://example.com/' . str_repeat( 'a', 236 ) ),
			'remote reference with a line feed' => array( C2paPresence::RemoteReference, SignatureState::NotVerified, true, $uri . "\n" ),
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
}
