<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Admin\AnalysisPanel;
use Imprinta\Analysis\Analyzer;
use Imprinta\Analysis\DetectorFactory;
use Imprinta\Analysis\SignaturePass;
use Imprinta\Analysis\UploadHooks;
use Imprinta\Detection\Detector;
use Imprinta\Detection\PhpDetector;
use Imprinta\Detection\SignatureVerifier;
use Imprinta\Domain\ScanScope;
use Imprinta\Domain\SignatureCheck;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\Status;
use Imprinta\Metadata\MarkerWriting;
use Imprinta\Rest\AnalysisController;
use Imprinta\Scan\LibraryScanner;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\ManualChoices;
use Imprinta\Storage\ScanJobStore;
use Imprinta\Storage\ScanLock;
use Imprinta\Storage\SettingsStore;
use Imprinta\Tests\Fixtures\C2paFixtures as C;
use Imprinta\Tests\Fixtures\FixtureFactory as F;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The Signature verifier pass inside WordPress (#12, ADR 0006, ADR 0015):
 * one WP-Cron event after the upload, skipped when the file changed, its
 * own state in post meta, resumed and run inline by the Library scan.
 */
final class SignaturePassTest extends WP_UnitTestCase {

	use RecordsSaves;
	use UploadsImages;

	/**
	 * The pass's clock, moved by the tests.
	 *
	 * @var int
	 */
	private int $now = 2_000_000_000;

	/**
	 * Calls the fake verifier received.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * What the fake verifier answers; null for a failed check.
	 *
	 * @var SignatureCheck|null
	 */
	private ?SignatureCheck $answer = null;

	/**
	 * Run by the fake verifier while it checks, to change things meanwhile.
	 *
	 * @var callable|null
	 */
	private $during = null;

	public function set_up(): void {
		parent::set_up();
		delete_option( ScanJobStore::OPTION );
		( new ScanLock( fn(): int => $this->now ) )->clear();
		_set_cron_array( array() );
	}

	public function tear_down(): void {
		$this->remove_uploads();
		parent::tear_down();
	}

	public function test_without_a_configured_binary_no_pass_is_asked_for(): void {
		$this->assertFalse( defined( DetectorFactory::C2PATOOL_CONSTANT ), 'The test environment configures no c2patool.' );
		$this->assertNull( DetectorFactory::signature_verifier() );

		$id = $this->upload( 'signed.jpg', self::signed() );

		$this->assertSame( SignatureState::NotVerified, ( new AnalysisRepository() )->find( $id )?->result->signature_state );
		$this->assertSame( '', get_post_meta( $id, SignaturePass::META, true ) );
		$this->assertFalse( wp_next_scheduled( SignaturePass::HOOK, array( $id ) ) );
		$this->assertNotFalse( has_action( SignaturePass::HOOK ), 'The plugin listens to the event.' );
	}

	public function test_an_upload_asks_for_one_cron_event_that_stores_the_signature_and_an_ingredient_failure(): void {
		$id           = $this->upload( 'signed.jpg', self::signed() );
		$this->answer = new SignatureCheck( SignatureState::Untrusted, true, array( 'signingCredential.untrusted', 'claimSignature.mismatch' ), 'c2patool 0.29.1' );
		$analyzer     = $this->analyzer();

		( new UploadHooks( $analyzer ) )->on_add_attachment( $id );

		$this->assertSame( SignaturePass::PENDING, $this->pass()->state( $id )['state'] ?? null );
		$this->assertNotFalse( wp_next_scheduled( SignaturePass::HOOK, array( $id ) ) );
		$this->assertSame( 0, $this->calls, 'The upload never waits for the verifier.' );

		$saves = $this->record_saves();
		$analyzer->verify_signature( $id );
		$analyzer->verify_signature( $id ); // Already done: nothing changes.

		$this->assertCount( 1, $saves, 'Other plugins are told of the check.' );
		[ , $now, $earlier ] = $saves->getArrayCopy()[0];
		$this->assertSame( array( 'untrusted', true, 'c2patool 0.29.1' ), array( $now['signature_state'], $now['ingredient_failure'], $now['versions']['verifier'] ) );
		$this->assertSame( 'not_verified', $earlier['signature_state'] ?? null );

		$result = ( new AnalysisRepository() )->find( $id )?->result;
		$this->assertSame( SignaturePass::DONE, $this->pass()->state( $id )['state'] ?? null );
		$this->assertSame( SignatureState::Untrusted, $result?->signature_state );
		$this->assertTrue( $result->ingredient_failure );
		$this->assertSame( Status::Generated, $result->status, 'The active manifest still decides.' );
		$this->assertSame( 'c2patool 0.29.1', $result->verifier_version );
		$this->assertSame( \Imprinta\VERSION, $result->detector_version );

		$html = ( new AnalysisPanel( new AnalysisRepository() ) )->summary( $id );
		$this->assertStringContainsString( 'Signature checked by c2patool 0.29.1, configured not to use the network.', $html );
		$this->assertStringContainsString( 'Ingredient failure', $html );
		$this->assertStringContainsString( 'claimSignature.mismatch', $html );
		$this->assertStringNotContainsString( 'offline', $html );
	}

	public function test_the_pass_is_skipped_when_the_file_changed_and_a_failed_check_changes_nothing(): void {
		$changed  = $this->upload( 'changed.jpg', self::signed() );
		$failing  = $this->upload( 'failing.jpg', self::signed() );
		$analyzer = $this->analyzer();
		$analyzer->analyse( $changed, upload: true );
		$analyzer->analyse( $failing, upload: true );
		file_put_contents( (string) get_attached_file( $changed ), self::signed() . 'more' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The file changes behind WordPress.

		$analyzer->verify_signature( $changed );
		$analyzer->verify_signature( $failing );

		$this->assertSame( SignaturePass::SKIPPED, $this->pass()->state( $changed )['state'] ?? null );
		$this->assertSame( 1, $this->calls, 'Only the unchanged file is checked.' );
		$this->assertSame( SignaturePass::FAILED, $this->pass()->state( $failing )['state'] ?? null );
		$result = ( new AnalysisRepository() )->find( $failing )?->result;
		$this->assertSame( SignatureState::NotVerified, $result?->signature_state );
		$this->assertSame( Status::Generated, $result->status );
		$this->assertNull( $result->verifier_version );
	}

	public function test_a_check_of_an_analysis_replaced_meanwhile_leaves_the_new_pass_alone(): void {
		$failed   = $this->upload( 'failed.jpg', self::signed() );
		$passed   = $this->upload( 'passed.jpg', self::signed() );
		$analyzer = $this->analyzer();
		$analyzer->analyse( $failed, upload: true );
		$analyzer->analyse( $passed, upload: true );

		// The file is rewritten and analysed again while the verifier runs.
		$this->during = function ( string $path ) use ( $analyzer, $failed, $passed ): void {
			file_put_contents( $path, self::signed() . 'replaced' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The file changes behind WordPress.
			$analyzer->analyse( get_attached_file( $failed ) === $path ? $failed : $passed );
		};

		$analyzer->verify_signature( $failed );
		$this->answer = new SignatureCheck( SignatureState::Invalid, false, array(), 'c2patool 0.29.1' );
		$analyzer->verify_signature( $passed );

		foreach ( array( $failed, $passed ) as $id ) {
			$this->assertSame( SignaturePass::SKIPPED, $this->pass()->state( $id )['state'] ?? null, 'The new Analysis keeps its own pass, skipped since the file was changed.' );
			$this->assertSame( SignatureState::NotVerified, ( new AnalysisRepository() )->find( $id )?->result->signature_state, 'The old check is not stored on the new Analysis.' );
		}
	}

	public function test_the_library_scan_resumes_a_pass_left_pending_or_running_and_runs_it_inline(): void {
		$pending  = $this->upload( 'pending.jpg', self::signed() );
		$running  = $this->upload( 'running.jpg', self::signed() );
		$fresh    = $this->upload( 'fresh.jpg', self::signed() );
		$analyzer = $this->analyzer();
		foreach ( array( $pending, $running, $fresh ) as $id ) {
			$analyzer->analyse( $id, upload: true );
		}

		// Started before the clock moved: the request died while running.
		$this->answer = new SignatureCheck( SignatureState::Invalid, false, array( 'assertion.dataHash.mismatch' ), 'c2patool 0.29.1' );
		update_post_meta(
			$running,
			SignaturePass::META,
			(string) wp_json_encode(
				array(
					'state' => SignaturePass::RUNNING,
					'at'    => $this->now - SignaturePass::RUNNING_TTL - 1,
				)
			)
		);
		update_post_meta(
			$fresh,
			SignaturePass::META,
			(string) wp_json_encode(
				array(
					'state' => SignaturePass::RUNNING,
					'at'    => $this->now,
				)
			)
		);

		$scanner = $this->scanner( $analyzer );
		$this->assertSame( array( $pending, $running ), iterator_to_array( $scanner->planned( ScanScope::Pending ), false ) );

		$saves = $this->record_saves();
		$scanner->run_ids( array( $pending, $running, $fresh ), ScanScope::Pending, LibraryScanner::token() );
		$told = array_map( static fn( array $save ): array => array( $save[0], $save[1]['signature_state'] ), $saves->getArrayCopy() );
		$this->assertSame( array( array( $pending, 'invalid' ), array( $running, 'invalid' ) ), $told, 'The Analysis and its check are told once, together.' );

		$this->assertSame( 2, $this->calls );
		foreach ( array( $pending, $running ) as $id ) {
			$result = ( new AnalysisRepository() )->find( $id )?->result;
			$this->assertSame( SignatureState::Invalid, $result?->signature_state );
			$this->assertSame( Status::Review, $result->status, 'An invalid signature stops C2PA winning (ADR 0007).' );
			$this->assertSame( SignaturePass::DONE, $this->pass()->state( $id )['state'] ?? null );
		}
	}

	public function test_a_check_that_crashed_twice_runs_again_only_when_asked_or_when_the_file_changes(): void {
		$id           = $this->upload( 'signed.jpg', self::signed() );
		$analyzer     = $this->analyzer();
		$this->answer = new SignatureCheck( SignatureState::Untrusted, false, array(), 'c2patool 0.29.1' );
		$analyzer->analyse( $id, upload: true );

		// Each check leaves the state a crash leaves: running, never ended.
		$left         = '';
		$this->during = static function () use ( $id, &$left ): void {
			$left = (string) get_post_meta( $id, SignaturePass::META, true );
		};
		foreach ( array( 1, 2 ) as $attempt ) {
			$this->scanner( $analyzer )->run_ids( array( $id ), ScanScope::Pending, LibraryScanner::token() );
			$this->assertSame( $attempt, $this->calls );
			update_post_meta( $id, SignaturePass::META, $left );
			$state = $this->pass()->state( $id );
			$this->assertSame( array( SignaturePass::RUNNING, $attempt ), array( $state['state'] ?? null, $state['attempts'] ?? null ) );
			$this->now += SignaturePass::RUNNING_TTL + 1;
		}
		$line = 'Signature check stopped twice and was not retried';
		$this->assertStringNotContainsString( $line, ( new AnalysisPanel( new AnalysisRepository() ) )->summary( $id ) );

		// The third pick fails the pass; no later scan starts it again.
		foreach ( array( ScanScope::Pending, ScanScope::All ) as $scope ) {
			$job = $this->scanner( $analyzer )->run_ids( array( $id ), $scope, LibraryScanner::token() );
			$this->assertSame( array( 1, 0 ), array( $job->analysed, $job->failed ) );
			$this->assertSame( 2, $this->calls );
			$state = $this->pass()->state( $id );
			$this->assertSame( array( SignaturePass::FAILED, SignaturePass::CRASHED_TWICE ), array( $state['state'] ?? null, $state['reason'] ?? null ) );
			$this->assertFalse( $analyzer->signature_pending( $id ) );
		}
		$result = ( new AnalysisRepository() )->find( $id )?->result;
		$this->assertSame( array( SignatureState::NotVerified, Status::Generated ), array( $result?->signature_state, $result?->status ) );
		$this->assertStringContainsString( $line, ( new AnalysisPanel( new AnalysisRepository() ) )->summary( $id ) );

		// "Analyse again" on the image resets the count and runs the check.
		$given_up     = (string) get_post_meta( $id, SignaturePass::META, true );
		$repository   = new AnalysisRepository();
		$request      = new WP_REST_Request( 'POST' );
		$this->during = function () use ( $id ): void {
			$this->assertSame( 1, $this->pass()->state( $id )['attempts'] ?? null );
		};
		$request->set_param( 'id', $id );
		( new AnalysisController( $analyzer, $repository, new ManualChoices( $repository ), new AnalysisPanel( $repository ), new MarkerWriting( $analyzer, $repository, new SettingsStore() ) ) )->rescan( $request );
		$this->assertSame( 3, $this->calls );
		$this->assertSame( SignaturePass::DONE, $this->pass()->state( $id )['state'] ?? null );
		$this->assertSame( SignatureState::Untrusted, $repository->find( $id )?->result->signature_state );
		update_post_meta( $id, SignaturePass::META, $given_up );

		// Another file: the count starts again.
		file_put_contents( (string) get_attached_file( $id ), self::signed() . 'other' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The file changes behind WordPress.
		$analyzer->analyse( $id, verify: true, fresh: true );
		$this->assertSame( 4, $this->calls );
		$this->assertSame( SignaturePass::DONE, $this->pass()->state( $id )['state'] ?? null );
		$this->assertStringNotContainsString( $line, ( new AnalysisPanel( new AnalysisRepository() ) )->summary( $id ) );
	}

	public function test_checks_that_overlap_use_no_attempt(): void {
		$id           = $this->upload( 'signed.jpg', self::signed() );
		$analyzer     = $this->analyzer();
		$this->answer = new SignatureCheck( SignatureState::Untrusted, false, array(), 'c2patool 0.29.1' );

		// While a check runs, two more requests analyse the same file.
		$attempts     = array();
		$this->during = function () use ( $id, $analyzer, &$attempts ): void {
			$attempts[] = $this->pass()->state( $id )['attempts'] ?? null;
			if ( count( $attempts ) % 3 > 0 ) {
				$this->now += 5;
				$analyzer->analyse( $id, verify: true );
			}
		};

		// With no crash before, then with one: a running attempt counts as a crash only past the time it may overlap.
		foreach ( array(
			array( SignaturePass::OVERLAP_TTL, 1 ),
			array( SignaturePass::OVERLAP_TTL + 1, 2 ),
		) as list( $age, $expected ) ) {
			$analyzer->analyse( $id, verify: true );
			$this->assertSame( SignaturePass::DONE, $this->pass()->state( $id )['state'] ?? null );
			$subject = ( new AnalysisRepository() )->find( $id )?->fingerprint?->hash . '|' . PhpDetector::RULES_VERSION;
			update_post_meta(
				$id,
				SignaturePass::META,
				(string) wp_json_encode(
					array(
						'state'    => SignaturePass::RUNNING,
						'at'       => $this->now - $age,
						'attempts' => 1,
						'subject'  => $subject,
					)
				)
			);
			$attempts = array();
			$analyzer->analyse( $id, verify: true );

			$this->assertSame( array( $expected, $expected, $expected ), $attempts );
			$this->assertSame( SignaturePass::DONE, $this->pass()->state( $id )['state'] ?? null );
			$this->assertSame( SignatureState::Untrusted, ( new AnalysisRepository() )->find( $id )?->result->signature_state );
			$attempts = array();
		}
	}

	/**
	 * A tiny JPEG with an embedded C2PA store declaring trainedAlgorithmicMedia.
	 */
	private static function signed(): string {
		$frame = F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" );

		return F::jpeg( ...array_merge( C::jpeg_segments( C::store_with( F::DST_URI . 'trainedAlgorithmicMedia' ) ), array( $frame ) ) );
	}

	/**
	 * The pass with the fake verifier, on the test clock.
	 */
	private function pass(): SignaturePass {
		$verifier = new class( $this ) implements SignatureVerifier {
			/**
			 * Builds the fake.
			 *
			 * @param SignaturePassTest $test The test, which holds the answer.
			 */
			public function __construct( private readonly SignaturePassTest $test ) {}

			/**
			 * The test's answer.
			 *
			 * @param string $file_path File to check.
			 */
			public function verify( string $file_path ): ?SignatureCheck {
				return $this->test->answer( $file_path );
			}
		};

		return new SignaturePass( new AnalysisRepository(), static fn(): SignatureVerifier => $verifier, fn(): int => $this->now );
	}

	/**
	 * Counts a call of the fake verifier and gives the test's answer.
	 *
	 * @param string $file_path File to check.
	 */
	public function answer( string $file_path ): ?SignatureCheck {
		$this->assertFileExists( $file_path );
		++$this->calls;
		if ( null !== $this->during ) {
			( $this->during )( $file_path );
		}

		return $this->answer;
	}

	/**
	 * An analyzer with the PHP detector and the fake verifier.
	 */
	private function analyzer(): Analyzer {
		$repository = new AnalysisRepository();

		return new Analyzer( $repository, static fn(): Detector => DetectorFactory::php_detector(), $this->pass() );
	}

	/**
	 * A scanner with $analyzer on the test clock.
	 *
	 * @param Analyzer $analyzer Analyzer.
	 */
	private function scanner( Analyzer $analyzer ): LibraryScanner {
		$clock = fn(): int => $this->now;

		return new LibraryScanner( $analyzer, new AnalysisRepository(), new ScanJobStore(), new ScanLock( $clock ), $clock );
	}
}
