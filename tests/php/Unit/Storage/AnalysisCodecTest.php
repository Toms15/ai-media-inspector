<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Storage;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Domain\ProvenanceDeclaration;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalGroups;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureCheck;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\SkippedText;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Tests\Fixtures\C2paFixtures;
use AiMediaInspector\Tests\Fixtures\FixtureFactory;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Analysis to post meta and back.
 */
final class AnalysisCodecTest extends TestCase {

	private const URI = 'https://cai-manifests.adobe.com/manifests/adobe-urn-uuid-0001';

	protected function tearDown(): void {
		FixtureFactory::remove_files();
	}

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
		$this->assertCount( 32, AnalysisCodec::from_meta( $meta )->result->signals ?? array() );
		$this->assertLessThan( 16384, strlen( $meta[ AnalysisCodec::SIGNALS ] ) );
	}

	/**
	 * Signature states a verifier can set.
	 *
	 * @return array<string, array{SignatureState}>
	 */
	public static function verified_states(): array {
		return array(
			'valid'   => array( SignatureState::Valid ),
			'invalid' => array( SignatureState::Invalid ),
		);
	}

	/**
	 * The crafted file of #172: 32 Digital Source Types of no known code before
	 * the generation parameters that decide.
	 *
	 * @dataProvider verified_states
	 *
	 * @param SignatureState $state State the verifier sets.
	 */
	public function test_a_file_full_of_other_signals_keeps_its_status_after_the_signature_check( SignatureState $state ): void {
		$chunks = array_map( static fn( int $i ): string => FixtureFactory::text( 'Iptc4xmpExt:DigitalSourceType', "unknown{$i}" ), range( 1, AnalysisCodec::MAX_SIGNALS ) );
		$store  = C2paFixtures::store_with( 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture' );
		$path   = FixtureFactory::file( FixtureFactory::png( FixtureFactory::chunk( 'caBX', $store ), FixtureFactory::text( 'parameters', 'a cat' ), ...$chunks ) );
		$result = ( new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.1.0' ) )->detect( $path );
		$this->assertSame( Status::Generated, $result->status );
		$this->assertGreaterThan( AnalysisCodec::MAX_SIGNALS, count( $result->signals ) );

		$this->assertSame( Status::Generated, self::stored( $result )->result->verified( new SignatureCheck( $state ) )->status );
	}

	/**
	 * Signal lists, most of them over the cap, each with what decides placed last.
	 *
	 * @return array<string, array{list<Signal>}>
	 */
	public static function long_lists(): array {
		$type  = static fn( string $value, Container $container, Scope $scope = Scope::Active ): Signal => new Signal( SignalKind::DigitalSourceType, $value, $container, Confidence::High, $scope );
		$many  = static fn( Signal $signal ): array => array_fill( 0, AnalysisCodec::MAX_SIGNALS, $signal );
		$ai    = 'trainedAlgorithmicMedia';
		$mixed = 'compositeWithTrainedAlgorithmicMedia';

		$parameter   = new Signal( SignalKind::GenerationParameters, 'parameters', Container::PngText, Confidence::Medium );
		$unknown     = $many( $type( 'unknown', Container::PngProperty ) );
		$generators  = $many( new Signal( SignalKind::KnownGenerator, 'Midjourney', Container::PngText, Confidence::Low ) );
		$parameters  = $many( $parameter );
		$manifest    = $many( $type( $mixed, Container::C2pa ) );
		$ingredients = $many( $type( $mixed, Container::C2pa, Scope::ParentOf ) );

		return array(
			'nothing indicates AI'                      => array( array( ...$unknown, $type( 'digitalCapture', Container::C2pa ) ) ),
			'parameters after unknown source types'     => array( array( ...$unknown, $parameter ) ),
			'manifest and XMP after a full list'        => array( array( ...$unknown, ...$generators, $type( $mixed, Container::Xmp ), $type( $ai, Container::C2pa ) ) ),
			'outside C2PA after a full manifest'        => array( array( ...$manifest, ...$ingredients, $parameter ) ),
			'ingredient source type under parameters'   => array( array( ...$parameters, $type( $ai, Container::C2pa, Scope::ParentOf ) ) ),
			'property source type under the ingredient' => array( array( ...$ingredients, $type( $ai, Container::C2pa ), $type( $mixed, Container::PngProperty ), $type( $ai, Container::PngProperty ) ) ),
			'strongest of one source last'              => array( array( ...$manifest, $type( $ai, Container::C2pa ) ) ),
			'two ingredients, the stronger one last'    => array( array( $type( $mixed, Container::C2pa, Scope::ComponentOf ), $type( $ai, Container::C2pa, Scope::ParentOf ) ) ),
			'disclosure and watermark after AI Signals' => array( array( ...$parameters, new Signal( SignalKind::AiDisclosure, 'modelType: diffusion', Container::C2pa, Confidence::Low ), new Signal( SignalKind::DeclaredWatermark, 'com.example', Container::C2pa, Confidence::Low ) ) ),
		);
	}

	/**
	 * What is drawn again from the stored Signals is what the full list gives.
	 *
	 * @dataProvider long_lists
	 *
	 * @param Signal[] $signals Signals in reading order.
	 */
	public function test_the_stored_signals_give_the_same_answers_as_the_full_list( array $signals ): void {
		$full = new Analysis( new DetectionResult( StatusDerivation::derive( $signals, SignatureState::NotVerified )->status, $signals, null, null, C2paPresence::Embedded, SignatureState::NotVerified, '1.1.0' ), 'a.png', null, new DateTimeImmutable() );
		$cut  = self::stored( $full->result );
		$this->assertCount( min( count( $signals ), AnalysisCodec::MAX_SIGNALS ), $cut->result->signals );

		$checks = array(
			'not verified'       => null,
			'valid'              => new SignatureCheck( SignatureState::Valid ),
			'ingredient failure' => new SignatureCheck( SignatureState::Valid, true ),
			'invalid'            => new SignatureCheck( SignatureState::Invalid ),
		);
		foreach ( $checks as $name => $check ) {
			$this->assertEquals( self::answers( $full, $check ), self::answers( $cut, $check ), $name );
		}
	}

	public function test_signals_are_stored_in_precedence_order_and_equal_ones_in_reading_order(): void {
		$capture = new Signal( SignalKind::DigitalSourceType, 'digitalCapture', Container::Xmp, Confidence::High );
		$mention = new Signal( SignalKind::AiMention, 'AI generated', Container::Xmp, Confidence::Low, field: 'title' );
		$first   = new Signal( SignalKind::GenerationParameters, 'parameters', Container::PngText, Confidence::Medium );
		$second  = new Signal( SignalKind::GenerationParameters, 'UserComment', Container::Exif, Confidence::Medium );
		$edited  = new Signal( SignalKind::DigitalSourceType, 'compositeWithTrainedAlgorithmicMedia', Container::Xmp, Confidence::High );
		$result  = new DetectionResult( Status::Edited, array( $capture, $mention, $first, $second, $edited ), null, null, C2paPresence::None, SignatureState::Unsigned, '1.1.0' );

		$this->assertEquals( array( $edited, $first, $second, $mention, $capture ), self::stored( $result )->result->signals );
	}

	/**
	 * Everything drawn from the Signals of $analysis after $check.
	 *
	 * @param Analysis            $analysis Analysis.
	 * @param SignatureCheck|null $check    What a verifier concluded, or null when none ran.
	 * @return array<string, mixed>
	 */
	private static function answers( Analysis $analysis, ?SignatureCheck $check ): array {
		$result   = null === $check ? $analysis->result : $analysis->result->verified( $check );
		$verified = new Analysis( $result, $analysis->file, null, $analysis->analysed_at );
		$groups   = SignalGroups::of( $result );

		return array(
			'status'    => $result->status,
			'verdict'   => $result->verdict(),
			'iptc'      => ProvenanceDeclaration::iptc( $verified ),
			'c2pa'      => ProvenanceDeclaration::c2pa( $verified ),
			'deciding'  => $groups->deciding,
			'confirmed' => $groups->confirmed,
			'watermark' => in_array( SignalKind::DeclaredWatermark, array_column( $result->signals, 'kind' ), true ),
		);
	}

	/**
	 * The Analysis of $result, saved and read back.
	 *
	 * @param DetectionResult $result Result to store.
	 */
	private static function stored( DetectionResult $result ): Analysis {
		$read = AnalysisCodec::from_meta( AnalysisCodec::to_meta( new Analysis( $result, 'a.png', null, new DateTimeImmutable() ) ) );
		self::assertNotNull( $read );

		return $read;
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
