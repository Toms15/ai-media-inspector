<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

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

		$result = new DetectionResult( Status::Edited, array( $xmp, $c2pa ), 'Adobe Firefly', $date, true, SignatureState::Untrusted, '1.0.0' );

		$this->assertSame( Status::Edited, $result->status );
		$this->assertSame( array( $xmp, $c2pa ), $result->signals );
		$this->assertSame( 'Adobe Firefly', $result->tool );
		$this->assertSame( $date, $result->creation_date );
		$this->assertTrue( $result->c2pa_present );
		$this->assertSame( SignatureState::Untrusted, $result->signature_state );
		$this->assertSame( '1.0.0', $result->detector_version );
		$this->assertNull( $result->error );
	}

	public function test_strings_are_bounded(): void {
		$long   = str_repeat( 'x', 2000 );
		$result = new DetectionResult( Status::Error, array(), $long, null, false, SignatureState::Unsigned, $long, $long );

		$this->assertSame( DetectionResult::MAX_TOOL_LENGTH, strlen( (string) $result->tool ) );
		$this->assertSame( DetectionResult::MAX_DETECTOR_VERSION_LENGTH, strlen( $result->detector_version ) );
		$this->assertSame( DetectionResult::MAX_ERROR_LENGTH, strlen( (string) $result->error ) );
	}

	/**
	 * Each case: C2PA present, signature state.
	 *
	 * @return array<string, array{bool, SignatureState}>
	 */
	public static function inconsistent_signatures(): array {
		return array(
			'no manifest but signed' => array( false, SignatureState::Valid ),
			'manifest but unsigned'  => array( true, SignatureState::Unsigned ),
		);
	}

	/**
	 * `unsigned` means exactly "no C2PA manifest".
	 *
	 * @dataProvider inconsistent_signatures
	 *
	 * @param bool           $c2pa_present Whether a manifest is present.
	 * @param SignatureState $signature    Signature state claimed.
	 */
	public function test_signature_state_must_match_c2pa_presence( bool $c2pa_present, SignatureState $signature ): void {
		$this->expectException( InvalidArgumentException::class );

		new DetectionResult( Status::NoMarker, array(), null, null, $c2pa_present, $signature, '1.0.0' );
	}

	public function test_only_a_present_manifest_can_be_unreadable(): void {
		$this->expectException( InvalidArgumentException::class );

		new DetectionResult( Status::NoMarker, array(), null, null, false, SignatureState::Unsigned, '1.0.0', null, false );
	}
}
