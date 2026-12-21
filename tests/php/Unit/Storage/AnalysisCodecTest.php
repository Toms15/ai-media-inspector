<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Storage;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureCheck;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\SkippedText;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisCodec;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Analysis to post meta and back.
 */
final class AnalysisCodecTest extends TestCase {

	private const URI = 'https://cai-manifests.adobe.com/manifests/adobe-urn-uuid-0001';

	/**
	 * Detection results covering each C2PA presence.
	 *
	 * @return array<string, array{DetectionResult}>
	 */
	public static function results(): array {
		$signal = new Signal( SignalKind::DigitalSourceType, 'compositeWithTrainedAlgorithmicMedia', Container::C2pa, Confidence::Medium, Scope::ParentOf );

		return array(
			'embedded, unreadable, partial read' => array( new DetectionResult( Status::Edited, array( $signal ), 'Photoshop', new DateTimeImmutable( '2026-11-30T08:15:00+01:00' ), C2paPresence::Embedded, SignatureState::NotVerified, '0.1.0', 'Partial read: damaged APP1', false, null, '1.0' ) ),
			'remote manifest reference'          => array( new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::RemoteReference, SignatureState::NotVerified, '0.1.0', null, true, self::URI ) ),
			'verified, ingredient failure'       => array( new DetectionResult( Status::Review, array( $signal ), null, null, C2paPresence::Embedded, SignatureState::Untrusted, '0.1.0', null, true, null, '1.0', true, array( 'signingCredential.untrusted', 'claimSignature.mismatch' ), 'c2patool 0.29.1' ) ),
			'AI mention, skipped text'           => array( new DetectionResult( Status::Review, array( new Signal( SignalKind::AiMention, 'AI generated', Container::Iptc, Confidence::Low, field: 'Caption' ) ), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0', skipped_text: array( new SkippedText( Container::PngText, 'Description' ) ) ) ),
			'no C2PA, error'                     => array( new DetectionResult( Status::Error, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0', 'The file is empty.' ) ),
		);
	}

	/**
	 * A stored Analysis reads back unchanged, C2PA presence included.
	 *
	 * @dataProvider results
	 *
	 * @param DetectionResult $result Result to store.
	 */
	public function test_round_trip_keeps_the_whole_analysis( DetectionResult $result ): void {
		$analysis = new Analysis( $result, '2026/12/photo.jpg', new FileFingerprint( 1234, 1765000000, str_repeat( 'ab', 32 ) ), new DateTimeImmutable( '2026-12-16T09:00:00Z' ), true );

		$read = AnalysisCodec::from_meta( AnalysisCodec::to_meta( $analysis ) );

		$this->assertNotNull( $read );
		$this->assertEquals( $result, $read->result );
		$this->assertSame( '2026/12/photo.jpg', $read->file );
		$this->assertEquals( $analysis->fingerprint, $read->fingerprint );
		$this->assertEquals( $analysis->analysed_at, $read->analysed_at );
		$this->assertTrue( $read->is_provisional() );
	}

	public function test_an_analysis_stored_without_a_rules_version_reads_back_as_unknown(): void {
		$result = new DetectionResult( Status::Generated, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0', null, true, null, '1.0' );
		$meta   = AnalysisCodec::to_meta( new Analysis( $result, 'a.jpg', null, new DateTimeImmutable() ) );
		$this->assertSame( '1.0', $meta[ AnalysisCodec::RULES_VERSION ] );

		unset( $meta[ AnalysisCodec::RULES_VERSION ] );
		$read = AnalysisCodec::from_meta( $meta );

		$this->assertNotNull( $read, 'Still a valid Analysis.' );
		$this->assertNull( $read->result->rules_version );
		$this->assertSame( Status::Generated, $read->result->status );
	}

	public function test_iptc_presence_is_stored_apart_from_the_signals(): void {
		$signal = static fn( string $value, Container $container ): Signal => new Signal( SignalKind::DigitalSourceType, $value, $container, Confidence::High );
		$stored = static function ( Signal ...$signals ): array {
			$result = new DetectionResult( Status::Review, $signals, null, null, C2paPresence::Embedded, SignatureState::NotVerified, '1.1.0' );

			return AnalysisCodec::to_meta( new Analysis( $result, 'a.jpg', null, new DateTimeImmutable() ) );
		};

		$this->assertSame( '1', $stored( $signal( 'digitalCapture', Container::Xmp ) )[ AnalysisCodec::IPTC_PRESENT ], 'Any value counts, AI or not.' );
		$this->assertSame( '0', $stored( $signal( 'trainedAlgorithmicMedia', Container::C2pa ) )[ AnalysisCodec::IPTC_PRESENT ], 'Inside a manifest it counts as C2PA only.' );
		$this->assertSame( '0', $stored( new Signal( SignalKind::KnownGenerator, 'Midjourney', Container::Xmp, Confidence::Low ) )[ AnalysisCodec::IPTC_PRESENT ] );

		// Past the cap on stored Signals the presence is still known, and stays through every copy of the result.
		$meta = $stored( ...array_fill( 0, AnalysisCodec::MAX_SIGNALS, $signal( 'digitalCapture', Container::C2pa ) ), ...array( $signal( 'digitalCapture', Container::Xmp ) ) );
		$read = AnalysisCodec::from_meta( $meta );
		$this->assertNotNull( $read );
		$this->assertTrue( $read->result->iptc_present );
		$this->assertTrue( $read->result->with_status( Status::Error, 'Missing' )->iptc_present );
		$this->assertTrue( $read->result->verified( new SignatureCheck( SignatureState::Valid ) )->iptc_present );

		// As 1.0 stored it, without the key: the Signals tell.
		$meta = $stored( $signal( 'digitalCapture', Container::Xmp ) );
		unset( $meta[ AnalysisCodec::IPTC_PRESENT ] );
		$this->assertTrue( AnalysisCodec::from_meta( $meta )?->result->iptc_present );
	}

	public function test_the_ai_tools_are_stored_apart_from_the_software_shown(): void {
		$result = new DetectionResult( Status::Review, array(), 'Photoshop', null, C2paPresence::Embedded, SignatureState::NotVerified, '1.1.0', ai_tools: array( 'Midjourney', 'DALL-E', 'Midjourney' ) );
		$stored = static fn( DetectionResult $r ): array => AnalysisCodec::to_meta( new Analysis( $r, 'a.jpg', null, new DateTimeImmutable() ) );

		$meta = $stored( $result );
		$this->assertSame( 'Photoshop', $meta[ AnalysisCodec::TOOL ] );
		$this->assertSame( '["DALL-E","Midjourney"]', $meta[ AnalysisCodec::AI_TOOLS ], 'Each once, always in the same order, so that equal sets are counted together.' );

		$read = AnalysisCodec::from_meta( $meta )?->result;
		$this->assertNotNull( $read );
		$this->assertSame( array( 'DALL-E', 'Midjourney' ), $read->ai_tools );
		$this->assertSame( $read->ai_tools, $read->with_status( Status::Error, 'Missing' )->ai_tools );
		$this->assertSame( $read->ai_tools, $read->verified( new SignatureCheck( SignatureState::Valid ) )->ai_tools );

		$none = new DetectionResult( Status::NoMarker, array(), 'GIMP', null, C2paPresence::None, SignatureState::Unsigned, '1.1.0' );
		$this->assertSame( '', $stored( $none )[ AnalysisCodec::AI_TOOLS ], 'No row for an image that names none.' );

		$many = new DetectionResult( Status::Review, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '1.1.0', ai_tools: array_map( static fn( int $i ): string => $i . str_repeat( 'x', 200 ), range( 60, 10 ) ) );
		$this->assertSame( range( 10, 41 ), array_map( 'intval', $many->ai_tools ), 'The first 32 in byte order.' );
		$this->assertSame( DetectionResult::MAX_TOOL_LENGTH, strlen( $many->ai_tools[0] ) );
	}

	public function test_the_marks_of_a_rewritten_file_round_trip_and_are_absent_from_older_meta(): void {
		$result   = new DetectionResult( Status::Generated, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '1.0.0' );
		$print    = new FileFingerprint( 1, 2, str_repeat( 'ab', 32 ) );
		$now      = new DateTimeImmutable();
		$analysis = new Analysis( $result, 'a.jpg', $print, $now );
		$review   = $analysis->to_review( 'a.webp', $print, $now );

		$kept = AnalysisCodec::from_meta( AnalysisCodec::to_meta( $analysis->kept( 'a.jpg', $print, $now ) ) );
		$this->assertSame( array( true, true, null, Status::Generated ), array( $kept?->file_changed, $kept?->rewritten, $kept?->earlier_status, $kept?->result->status ) );

		$moved = AnalysisCodec::from_meta( AnalysisCodec::to_meta( $review ) );
		$this->assertSame( array( true, Status::Generated, Status::Review ), array( $moved?->rewritten, $moved?->earlier_status, $moved?->result->status ) );
		$this->assertSame( Status::Generated, $review->to_review( 'b.webp', $print, $now )->earlier_status, 'The first result is the one kept.' );

		$own = AnalysisCodec::from_meta( AnalysisCodec::to_meta( new Analysis( $result, 'a.jpg', $print, $now, file_changed: true ) ) );
		$this->assertSame( array( true, false ), array( $own?->file_changed, $own?->rewritten ) );

		// An `error` over it keeps everything, a partial read's note included.
		$partial = $analysis->to_review( 'a.webp', $print, $now );
		$partial = new Analysis( $partial->result->with_status( Status::Review, 'Partial read: cut' ), 'a.webp', $print, $now, false, true, Status::Generated );
		$error   = AnalysisCodec::from_meta( AnalysisCodec::to_meta( $partial->failed( 'Missing', $now ) ) );
		$this->assertSame( array( Status::Error, 'Missing' ), array( $error?->result->status, $error?->result->error ) );
		$this->assertNotNull( $error );
		$this->assertSame( AnalysisCodec::to_meta( $partial ), AnalysisCodec::to_meta( $error->restored() ) );

		// As 1.0.0 stored it: without the four keys.
		$meta = AnalysisCodec::to_meta( $analysis );
		unset( $meta[ AnalysisCodec::REWRITTEN ], $meta[ AnalysisCodec::EARLIER_STATUS ], $meta[ AnalysisCodec::FILE_CHANGED ], $meta[ AnalysisCodec::HELD ] );
		$old = AnalysisCodec::from_meta( $meta );
		$this->assertSame( array( false, false, null, Status::Generated ), array( $old?->file_changed, $old?->rewritten, $old?->earlier_status, $old?->result->status ) );
	}

	public function test_stores_every_key_as_a_bounded_string_and_no_manual_choice(): void {
		$signals  = array_fill( 0, 40, new Signal( SignalKind::KnownGenerator, str_repeat( 'x', 300 ), Container::Exif, Confidence::Low ) );
		$result   = new DetectionResult( Status::Review, $signals, null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' );
		$analysis = new Analysis( $result, str_repeat( 'd/', 600 ) . 'a.jpg', null, new DateTimeImmutable() );

		$meta = AnalysisCodec::to_meta( $analysis );

		$this->assertSame( AnalysisCodec::KEYS, array_keys( $meta ) );
		$this->assertSame( array(), preg_grep( '/manual/', AnalysisCodec::KEYS ) );
		$this->assertSame( '', $meta[ AnalysisCodec::FILE ], 'A path over the cap is not stored.' );
		$this->assertSame( '', $meta[ AnalysisCodec::FILE_HASH ] );
		$this->assertCount( AnalysisCodec::MAX_SIGNALS, AnalysisCodec::from_meta( $meta )->result->signals ?? array() );
		$this->assertLessThan( 16384, strlen( $meta[ AnalysisCodec::SIGNALS ] ) );
	}

	/**
	 * Meta edits that break a Detection result invariant.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function tampered(): array {
		return array(
			'unknown status'             => array( AnalysisCodec::STATUS, 'not_ai' ),
			'not scanned is no analysis' => array( AnalysisCodec::STATUS, 'not_scanned' ),
			'no analysis date'           => array( AnalysisCodec::ANALYSED_AT, '' ),
			'http remote reference'      => array( AnalysisCodec::REMOTE_MANIFEST_URI, 'http://example.com/m' ),
			'reference shown as absent'  => array( AnalysisCodec::C2PA_PRESENCE, 'none' ),
		);
	}

	/**
	 * Tampered meta is read as no Analysis, never as a weaker one.
	 *
	 * @dataProvider tampered
	 *
	 * @param string $key   Meta key.
	 * @param string $value Tampered value.
	 */
	public function test_meta_that_breaks_the_invariants_is_no_analysis( string $key, string $value ): void {
		$result = new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::RemoteReference, SignatureState::NotVerified, '0.1.0', null, true, self::URI );
		$meta   = AnalysisCodec::to_meta( new Analysis( $result, 'a.jpg', null, new DateTimeImmutable() ) );

		$meta[ $key ] = $value;

		$this->assertNull( AnalysisCodec::from_meta( $meta ) );
	}

	public function test_skips_stored_signals_and_fingerprints_that_are_not_valid(): void {
		$result = new DetectionResult( Status::Generated, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' );
		$meta   = AnalysisCodec::to_meta( new Analysis( $result, 'a.jpg', new FileFingerprint( 1, 2, str_repeat( '0', 64 ) ), new DateTimeImmutable() ) );

		$meta[ AnalysisCodec::SIGNALS ]   = '[{"kind":"digital_source_type","value":"trainedAlgorithmicMedia","container":"xmp","confidence":"high","scope":"active"},{"kind":"prompt","value":"x","container":"xmp","confidence":"high","scope":"active"},{"value":1},"x"]';
		$meta[ AnalysisCodec::FILE_HASH ] = '../../etc/passwd';

		$read = AnalysisCodec::from_meta( $meta );

		$this->assertNotNull( $read );
		$this->assertCount( 1, $read->result->signals );
		$this->assertSame( 'trainedAlgorithmicMedia', $read->result->signals[0]->value );
		$this->assertNull( $read->fingerprint );
	}
}
