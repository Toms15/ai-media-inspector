<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\ScanJob;
use AiMediaInspector\Domain\ScanScope;
use AiMediaInspector\Domain\ScanState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Scan\ScanConflict;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\OneOffRunStore;
use AiMediaInspector\Storage\ScanJobStore;
use AiMediaInspector\Storage\ScanLock;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use RuntimeException;
use WP_REST_Request;
use WP_UnitTestCase;

use const AiMediaInspector\PLUGIN_FILE;

/**
 * The Library scan: ID cursor, lock expiry, resume, a bad file, the counts
 * page, the CSV export and the REST permissions (#9, ADR 0013).
 */
final class LibraryScanTest extends WP_UnitTestCase {

	use UploadsImages;

	/**
	 * The scanner's clock, moved by the tests.
	 *
	 * @var int
	 */
	private int $now = 2_000_000_000;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		delete_option( ScanJobStore::OPTION );
		delete_option( OneOffRunStore::OPTION );
		( new ScanLock( fn(): int => $this->now ) )->clear();
	}

	public function tear_down(): void {
		$this->remove_uploads();
		parent::tear_down();
	}

	public function test_nothing_is_scanned_on_activation(): void {
		$this->assertFalse( has_action( 'activate_' . plugin_basename( PLUGIN_FILE ) ) );
		$this->assertNull( $this->scanner()->current() );
	}

	public function test_batches_follow_the_id_cursor_and_the_pending_scope(): void {
		$fresh   = $this->upload( 'fresh.jpg' );
		$never   = $this->upload( 'never.jpg' );
		$changed = $this->upload( 'changed.jpg' );
		$gone    = $this->upload( 'gone.jpg' );
		$last    = $this->upload( 'last.jpg' );
		self::factory()->attachment->create_object(
			array(
				'file'           => 'doc.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);

		foreach ( AnalysisCodec::KEYS as $key ) {
			delete_post_meta( max( 1, $never ), $key );
		}
		file_put_contents( (string) get_attached_file( $changed ), self::jpeg( 'trainedAlgorithmicMedia' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The file changes behind WordPress.

		$scanner = $this->scanner();
		$this->assertSame( array( $fresh, $never ), $scanner->ids_after( ScanScope::Pending, 0, 2 ), 'Images only, ascending.' );
		$this->assertSame( array( $changed, $gone ), $scanner->ids_after( ScanScope::Pending, $never, 2 ), 'The next page starts after the cursor.' );

		$job = $scanner->start( ScanScope::Pending, 'a' );
		$this->assertSame( 5, $job->total );

		$job = $scanner->run_batch( 'a', 2 );
		$this->assertSame( $never, $job->cursor );
		$this->assertSame( array( 2, 1, 1 ), array( $job->examined, $job->analysed, $job->skipped ), 'The up-to-date image is skipped.' );

		// An image removed ahead of the cursor shifts nothing: no image is examined twice or missed.
		wp_delete_attachment( $gone, true );
		$job = $scanner->run_batch( 'a', 2 );
		$this->assertSame( $last, $job->cursor );
		$this->assertSame( ScanState::Running, $job->state, 'A full page may not be the last.' );

		$job = $scanner->run_batch( 'a', 2 );
		$this->assertSame( ScanState::Completed, $job->state );
		$this->assertSame( array( 4, 2, 2, 0 ), array( $job->examined, $job->analysed, $job->skipped, $job->failed ) );
		$this->assertSame( Status::Generated, ( new AnalysisRepository() )->detected_status( $changed ), 'The changed file was analysed again.' );
		$this->assertSame(
			array(
				'no_marker' => 1,
				'generated' => 1,
			),
			$job->counts
		);
	}

	public function test_the_errors_scope_takes_only_images_whose_analysis_failed(): void {
		$this->upload( 'fine.jpg' );
		$broken = $this->upload( 'broken.jpg', self::CORRUPT );
		$this->assertSame( Status::Error, ( new AnalysisRepository() )->detected_status( $broken ) );

		$scanner = $this->scanner();
		$this->assertSame( 1, $scanner->count( ScanScope::Errors ) );
		$this->assertSame( array( $broken ), $scanner->ids_after( ScanScope::Errors, 0, 10 ) );
		$this->assertSame( 2, $scanner->count( ScanScope::All ) );
	}

	public function test_the_earlier_rules_scope_takes_lower_or_missing_rules_versions_and_changes_no_manual_choice(): void {
		$repository = new AnalysisRepository();
		$current    = $this->upload( 'current.jpg' );
		$older      = $this->upload( 'older.jpg' );
		$unknown    = $this->upload( 'unknown.jpg' );
		$empty      = $this->upload( 'empty.jpg' );
		$garbled    = $this->upload( 'garbled.jpg' );
		$newer      = $this->upload( 'newer.jpg' );
		$never      = $this->upload( 'never.jpg' );
		$rewritten  = $this->upload( 'rewritten.jpg' );
		update_post_meta( $older, AnalysisCodec::RULES_VERSION, '1.0' );
		// A Rewritten file's kept result cannot be redone (ADR 0011): not in the scope.
		update_post_meta( $rewritten, AnalysisCodec::RULES_VERSION, '1.0' );
		update_post_meta( $rewritten, AnalysisCodec::REWRITTEN, '1' );
		// max() only narrows the ID to a positive int for PHPStan; uploads always have one.
		delete_post_meta( max( 1, $unknown ), AnalysisCodec::RULES_VERSION );
		update_post_meta( $empty, AnalysisCodec::RULES_VERSION, '' );
		update_post_meta( $garbled, AnalysisCodec::RULES_VERSION, 'abc' );
		update_post_meta( $newer, AnalysisCodec::RULES_VERSION, PhpDetector::RULES_VERSION . '0' );
		foreach ( AnalysisCodec::KEYS as $key ) {
			delete_post_meta( max( 1, $never ), $key );
		}
		$repository->save_manual_choice( $older, ManualChoice::NotAi, 1 );

		$scanner = $this->scanner();
		$this->assertSame( 4, $scanner->count( ScanScope::EarlierRules ) );
		$this->assertSame( array( $older, $unknown, $empty, $garbled ), $scanner->ids_after( ScanScope::EarlierRules, 0, 10 ), 'Lower, missing, empty or unparseable, never a higher one, a Rewritten file or an image never analysed.' );
		$this->assertStringContainsString( 'Analysed with earlier detection rules: 4 images.', $this->page()->summary() );

		// Not stale (ADR 0011): the default scan leaves them as they are.
		$this->assertSame( array( $never ), iterator_to_array( $scanner->planned( ScanScope::Pending ), false ) );
		$this->assertSame( array( $older, $unknown, $empty, $garbled ), iterator_to_array( $scanner->planned( ScanScope::EarlierRules ), false ) );
		$this->assertSame( '1.0', $repository->find( $older )?->result->rules_version );

		// Pause, resume under a new holder, the lock and cancel work as for the other scopes.
		$job = $scanner->start( ScanScope::EarlierRules, 'tab-a' );
		$this->assertSame( 4, $job->total );
		$this->assertSame( $older, $scanner->run_batch( 'tab-a', 1 )->cursor );
		$scanner->pause( 'tab-a' );
		$scanner->resume( 'tab-b' );
		$this->assertConflict( ScanConflict::LOCKED, fn() => $scanner->run_batch( 'tab-a' ) );
		$job = $scanner->run_batch( 'tab-b' );
		$this->assertSame( array( ScanState::Completed, 4, 4 ), array( $job->state, $job->examined, $job->analysed ) );
		$this->assertFalse( $scanner->held_by_other( null ), 'A finished scan releases the lock.' );

		$this->assertSame( PhpDetector::RULES_VERSION, $repository->find( $older )->result->rules_version );
		$this->assertSame( PhpDetector::RULES_VERSION, $repository->find( $unknown )?->result->rules_version );
		$this->assertSame( ManualChoice::NotAi, $repository->manual_choice( $older )->choice, 'A Manual choice is never changed.' );
		$this->assertSame( 0, $scanner->count( ScanScope::EarlierRules ) );
		$this->assertStringNotContainsString( 'earlier detection rules', $this->page()->summary(), 'No sentence when there is nothing to rescan.' );

		$scanner->start( ScanScope::EarlierRules, 'tab-b' );
		$this->assertSame( ScanState::Cancelled, $scanner->cancel()->state );
		$this->assertFalse( $scanner->held_by_other( null ), 'Cancelling clears the lock.' );
	}

	public function test_the_lock_keeps_a_second_holder_out_until_it_expires(): void {
		$this->upload( 'one.jpg' );
		$this->upload( 'two.jpg' );
		$scanner = $this->scanner();
		$scanner->start( ScanScope::All, 'tab-a' );

		$this->assertConflict( ScanConflict::ACTIVE, fn() => $scanner->start( ScanScope::All, 'tab-b' ) );
		$this->assertConflict( ScanConflict::LOCKED, fn() => $scanner->run_batch( 'tab-b' ) );
		$this->assertConflict( ScanConflict::LOCKED, fn() => $scanner->resume( 'tab-b' ) );
		$this->assertConflict( ScanConflict::LOCKED, fn() => $scanner->pause( 'tab-b' ) );
		$this->assertTrue( $scanner->held_by_other( 'tab-b' ) );
		$this->assertFalse( $scanner->held_by_other( 'tab-a' ) );

		$scanner->run_batch( 'tab-a', 1 );
		$this->now += LibraryScanner::LOCK_TTL - 1;
		$this->assertConflict( ScanConflict::LOCKED, fn() => $scanner->run_batch( 'tab-b' ), 'Each batch refreshes the lock.' );

		// The holder went away (page closed): once the lock expires the scan can be taken over.
		$this->now += 2;
		$this->assertFalse( $scanner->held_by_other( 'tab-b' ) );
		$job = $scanner->resume( 'tab-b' );
		$this->assertSame( ScanState::Running, $job->state );
		$this->assertConflict( ScanConflict::LOCKED, fn() => $scanner->run_batch( 'tab-a' ) );
		$this->assertSame( ScanState::Completed, $scanner->run_batch( 'tab-b' )->state );
		$this->assertFalse( $scanner->held_by_other( null ), 'A finished scan releases the lock.' );
	}

	public function test_a_paused_scan_resumes_from_its_cursor_after_the_page_is_closed(): void {
		$ids = array( $this->upload( 'a.jpg' ), $this->upload( 'b.jpg' ), $this->upload( 'c.jpg' ) );
		$this->scanner()->start( ScanScope::All, 'tab-a' );
		$this->scanner()->run_batch( 'tab-a', 1 );
		$paused = $this->scanner()->pause( 'tab-a' );
		$this->assertSame( ScanState::Paused, $paused->state );
		$this->assertFalse( $this->scanner()->held_by_other( 'tab-b' ), 'Pausing releases the lock.' );

		// A new request (the page opened again) finds the job as it was left.
		$scanner = $this->scanner();
		$job     = $scanner->current();
		$this->assertNotNull( $job );
		$this->assertSame( array( ScanState::Paused, $ids[0], 1 ), array( $job->state, $job->cursor, $job->examined ) );
		$this->assertConflict( ScanConflict::STATE, fn() => $scanner->run_batch( 'tab-b' ), 'A paused scan runs no batch.' );

		$scanner->resume( 'tab-b' );
		$job = $scanner->run_batch( 'tab-b' );
		$this->assertSame( ScanState::Completed, $job->state );
		$this->assertSame( array( 3, 3, $ids[2] ), array( $job->examined, $job->analysed, $job->cursor ), 'Each image examined once.' );

		$scanner->start( ScanScope::All, 'tab-b' );
		$cancelled = $scanner->cancel();
		$this->assertSame( ScanState::Cancelled, $cancelled->state );
		$this->assertFalse( $scanner->held_by_other( null ), 'Cancelling clears the lock.' );
		$this->assertConflict( ScanConflict::STATE, fn() => $scanner->resume( 'tab-b' ) );
	}

	public function test_two_batches_with_the_same_token_count_each_image_once(): void {
		$ids = array( $this->upload( 'one.jpg' ), $this->upload( 'two.jpg' ), $this->upload( 'three.jpg' ) );
		$this->scanner()->start( ScanScope::All, 'tab' );

		// While the first batch analyses its image, a second request with the
		// same token (a reloaded or duplicated tab) runs from the same cursor
		// and saves first, further on.
		$nested = null;
		$race   = function ( $file ) use ( &$nested ) {
			if ( null === $nested ) {
				$nested = false;
				$nested = $this->scanner()->run_batch( 'tab', 2 );
			}
			return $file;
		};
		add_filter( 'get_attached_file', $race );
		$outer = $this->scanner()->run_batch( 'tab', 1 );
		remove_filter( 'get_attached_file', $race );

		$this->assertInstanceOf( ScanJob::class, $nested );
		$this->assertSame( array( 2, $ids[1] ), array( $nested->examined, $nested->cursor ) );
		$this->assertSame( array( 2, 2, $ids[1] ), array( $outer->examined, $outer->analysed, $outer->cursor ), 'The batch whose starting point moved is dropped, without an exception.' );

		$job = $this->scanner()->run_batch( 'tab' );
		$this->assertSame( ScanState::Completed, $job->state );
		$this->assertSame( array( 3, 3, $ids[2] ), array( $job->examined, $job->analysed, $job->cursor ), 'Each image counted once.' );
	}

	public function test_a_pause_during_a_batch_keeps_its_work_and_the_pause(): void {
		$ids = array( $this->upload( 'one.jpg' ), $this->upload( 'two.jpg' ) );
		$this->scanner()->start( ScanScope::All, 'tab' );

		// Pause is pressed in another request while the batch analyses its image.
		$paused = null;
		$read   = array();
		$pause  = function ( $file, $id ) use ( &$paused, &$read ) {
			$read[ $id ] = $id;
			if ( null === $paused ) {
				$paused = false;
				$paused = $this->scanner()->pause( 'tab' );
			}
			return $file;
		};
		add_filter( 'get_attached_file', $pause, 10, 2 );
		$job = $this->scanner()->run_batch( 'tab', 2 );
		remove_filter( 'get_attached_file', $pause );

		$this->assertInstanceOf( ScanJob::class, $paused );
		$this->assertSame( array( ScanState::Paused, 0 ), array( $paused->state, $paused->cursor ) );
		$this->assertSame( array( ScanState::Paused, $ids[0], 1, 1 ), array( $job->state, $job->cursor, $job->examined, $job->analysed ), 'The batch is saved once, and the scan stays paused.' );
		$this->assertSame( array( $ids[0] ), array_values( $read ), 'The pause ends the batch: the second image is not examined.' );
		$this->assertEquals( $job, $this->scanner()->current() );

		// A batch saves just before the pause writes: the pause, read before
		// that save, is retried and never writes the cursor back.
		$stale = null;
		$this->scanner()->resume( 'tab' );
		$race = function ( $sql ) use ( &$stale ) {
			if ( null === $stale && str_starts_with( (string) $sql, 'UPDATE' ) && str_contains( (string) $sql, ScanJobStore::OPTION ) ) {
				$stale = false;
				$stale = $this->scanner()->run_batch( 'tab', 1 );
			}
			return $sql;
		};
		add_filter( 'query', $race );
		$after = $this->scanner()->pause( 'tab' );
		remove_filter( 'query', $race );

		$this->assertInstanceOf( ScanJob::class, $stale );
		$this->assertSame( $ids[1], $stale->cursor );

		$this->assertSame( array( ScanState::Paused, $ids[1], 2 ), array( $after->state, $after->cursor, $after->examined ) );
	}

	public function test_a_start_or_resume_that_fails_releases_the_lock(): void {
		$this->upload( 'one.jpg' );
		$fail = static function (): void {
			throw new RuntimeException( 'Database gone.' );
		};
		add_action( 'add_option_' . ScanJobStore::OPTION, $fail );

		try {
			$this->scanner()->start( ScanScope::All, 'tab-a' );
			$this->fail( 'The start should have failed.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Database gone.', $error->getMessage() );
		} finally {
			remove_action( 'add_option_' . ScanJobStore::OPTION, $fail );
		}

		$this->assertFalse( $this->scanner()->held_by_other( 'tab-b' ), 'The next attempt is not kept out.' );

		// The scan is cancelled elsewhere right after the resume took the lock.
		delete_option( ScanJobStore::OPTION ); // The hook above throws once the job row is written.
		$this->scanner()->start( ScanScope::All, 'tab-a' );
		$this->scanner()->pause( 'tab-a' );
		$cancel = function ( $sql ) {
			if ( str_starts_with( (string) $sql, 'INSERT IGNORE' ) && str_contains( (string) $sql, ScanLock::OPTION ) ) {
				$job = ( new ScanJobStore() )->get();
				$this->assertNotNull( $job );
				( new ScanJobStore() )->save( $job->cancel( $this->now ) );
			}
			return $sql;
		};
		add_filter( 'query', $cancel );
		$this->assertConflict( ScanConflict::STATE, fn() => $this->scanner()->resume( 'tab-a' ) );
		remove_filter( 'query', $cancel );

		$this->assertFalse( $this->scanner()->held_by_other( 'tab-b' ), 'A failed resume releases the lock it took.' );
	}

	public function test_one_bad_file_never_stops_the_scan(): void {
		$first   = $this->upload( 'first.jpg' );
		$corrupt = $this->upload( 'corrupt.jpg', self::CORRUPT );
		$throws  = $this->upload( 'throws.jpg' );
		$after   = $this->upload( 'after.jpg' );

		// Something around the Analysis (a filter, say) throws for one image.
		$explode = static function ( $file, $id ) use ( $throws ) {
			if ( $throws === $id ) {
				throw new RuntimeException( 'Broken storage plugin.' );
			}
			return $file;
		};
		add_filter( 'get_attached_file', $explode, 10, 2 );

		$this->scanner()->start( ScanScope::All, 'a' );
		$job = $this->scanner()->run_batch( 'a' );
		remove_filter( 'get_attached_file', $explode );

		$this->assertSame( ScanState::Completed, $job->state );
		$this->assertSame( array( 4, 3, 1, $after ), array( $job->examined, $job->analysed, $job->failed, $job->cursor ) );
		$this->assertSame( Status::Error, ( new AnalysisRepository() )->detected_status( $corrupt ) );
		$this->assertSame( Status::NoMarker, ( new AnalysisRepository() )->detected_status( $first ) );
		$this->assertSame( Status::NoMarker, ( new AnalysisRepository() )->detected_status( $after ) );
	}

	public function test_an_image_that_crashed_a_batch_is_failed_and_passed_over_in_every_scope(): void {
		foreach ( ScanScope::cases() as $scope ) {
			$ids = array( $this->upload( 'one.jpg' ), $this->upload( 'two.jpg' ), $this->upload( 'three.jpg' ) );
			foreach ( $ids as $id ) {
				update_post_meta( $id, AnalysisCodec::RULES_VERSION, '1.0' );
				if ( ScanScope::Errors === $scope ) {
					update_post_meta( $id, AnalysisCodec::STATUS, Status::Error->value );
				} elseif ( ScanScope::Pending === $scope ) {
					delete_post_meta( max( 1, $id ), AnalysisCodec::STATUS );
				}
			}

			$this->scanner()->start( $scope, 'tab' );
			$this->crash_on( $ids[1] );
			$left = $this->scanner()->current();
			$this->assertSame( array( $ids[0], $ids[1], 1 ), array( $left?->cursor, $left?->in_progress, $left?->analysed ), 'The work before the crash is saved.' );

			$this->scanner()->resume( 'tab' );
			$job = $this->scanner()->run_batch( 'tab' );
			$this->assertSame(
				array( ScanState::Completed, 3, 2, 1, $ids[2] ),
				array( $job->state, $job->examined, $job->analysed, $job->failed, $job->cursor ),
				$scope->value
			);
			foreach ( $ids as $id ) {
				wp_delete_attachment( $id, true );
			}
		}
	}

	public function test_a_batch_nobody_resumed_passes_the_image_over_once_the_lock_would_have_expired(): void {
		$ids = array( $this->upload( 'one.jpg' ), $this->upload( 'two.jpg' ) );
		$this->scanner()->start( ScanScope::All, 'tab' );
		$this->crash_on( $ids[0] );

		// Until then it may be under way in a duplicated tab.
		$this->now += LibraryScanner::LOCK_TTL + 1;
		$job        = $this->scanner()->run_batch( 'tab' );
		$this->assertSame( array( ScanState::Completed, 2, 1, 1 ), array( $job->state, $job->examined, $job->analysed, $job->failed ) );
	}

	public function test_a_pause_or_cancel_while_a_batch_takes_the_lock_leaves_it_free(): void {
		$id = $this->upload( 'one.jpg' );
		foreach ( array( 'pause', 'cancel' ) as $change ) {
			$this->scanner()->start( ScanScope::All, 'tab' );
			$this->crash_on( $id );
			$this->now += LibraryScanner::LOCK_TTL + 1;

			$meanwhile = function ( $sql ) use ( $change ) {
				if ( str_starts_with( (string) $sql, 'INSERT IGNORE' ) && str_contains( (string) $sql, ScanLock::OPTION ) ) {
					$job = ( new ScanJobStore() )->get();
					$this->assertNotNull( $job );
					( new ScanJobStore() )->save( 'pause' === $change ? $job->pause( $this->now ) : $job->cancel( $this->now ) );
				}
				return $sql;
			};
			add_filter( 'query', $meanwhile );
			$this->assertConflict( ScanConflict::STATE, fn() => $this->scanner()->run_batch( 'tab' ), $change );
			remove_filter( 'query', $meanwhile );

			$this->assertFalse( $this->scanner()->held_by_other( 'other' ), $change );
			if ( 'pause' === $change ) {
				$this->scanner()->cancel();
			}
		}
	}

	public function test_a_one_off_run_passes_over_every_image_that_crashed_the_runs_before_it(): void {
		$ids   = array( $this->upload( 'one.jpg' ), $this->upload( 'two.jpg' ), $this->upload( 'three.jpg' ) );
		$store = new OneOffRunStore();

		// The first run died on one image, the second on another.
		$store->save( $ids[1], array( $ids[0] ) );
		$job = $this->scanner()->run_ids( $ids, ScanScope::All, 'cli' );
		$this->assertSame( array( ScanState::Completed, 3, 1, 2 ), array( $job->state, $job->examined, $job->analysed, $job->failed ) );
		$this->assertSame( array(), $store->crashed(), 'A run that ends forgets them.' );

		// Each image is stored as in progress while it is analysed.
		$seen  = array();
		$watch = static function ( $file, $id ) use ( $store, &$seen ) {
			$seen[ $id ] = $store->crashed();
			return $file;
		};
		add_filter( 'get_attached_file', $watch, 10, 2 );
		$job = $this->scanner()->run_ids( $ids, ScanScope::All, 'cli' );
		remove_filter( 'get_attached_file', $watch );
		$this->assertSame( array( 3, 0 ), array( $job->analysed, $job->failed ) );
		$this->assertSame( array_map( static fn( int $id ): array => array( $id ), $ids ), array_values( $seen ) );
	}

	public function test_counts_link_to_the_filtered_library_and_read_the_effective_status(): void {
		$declared = $this->upload( 'declared.jpg' );
		$plain    = $this->upload( 'plain.jpg' );
		( new AnalysisRepository() )->save_manual_choice( $declared, ManualChoice::Generated, 1 );
		update_post_meta( $plain, AnalysisCodec::RULES_VERSION, '1.0' );

		$html = $this->page()->summary();

		// Escaped HTML and translations with quotes or brackets reach the script as valid JSON.
		$quoted = static fn( string $text ): string => str_starts_with( $text, 'Analysed with earlier' ) ? 'Analizzate con "regole" <vecchie>: %s.' : $text;
		add_filter( 'ngettext', $quoted );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		ob_start();
		$this->page()->render();
		$rendered = (string) ob_get_clean();
		$this->assertSame( 1, preg_match( '/data-aimi-state="([^"]*)"/', $rendered, $match ) );
		$attribute = $match[1] ?? '';
		$state     = json_decode( html_entity_decode( $attribute, ENT_QUOTES | ENT_HTML5 ), true );
		$this->assertIsArray( $state );
		$this->assertStringContainsString( 'Analizzate con &quot;regole&quot; &lt;vecchie&gt;: 1.', (string) $state['summary'] );
		$this->assertSame( $this->page()->summary(), $state['summary'] );
		remove_filter( 'ngettext', $quoted );

		$this->assertMatchesRegularExpression( '#<a href="[^"]*upload\.php\?mode=list&\#038;post_mime_type=image&\#038;aimi_status=generated">Generated with AI</a></th><td>1</td>#', $html );
		$this->assertMatchesRegularExpression( '#aimi_status=no_marker">No marker found</a></th><td>1</td>#', $html );
		$this->assertMatchesRegularExpression( '#aimi_status=not_scanned">Not analysed yet</a></th><td>0</td>#', $html );
	}

	public function test_the_page_opens_with_what_needs_attention(): void {
		$list = 'upload.php?mode=list&#038;post_mime_type=image&#038;aimi_status=';

		// No marker found, or a person's choice: nothing waits, and nothing is called clear.
		$ids = array();
		foreach ( range( 1, 6 ) as $number ) {
			$ids[] = $this->upload( "image-{$number}.jpg" );
		}
		( new AnalysisRepository() )->save_manual_choice( $ids[5], ManualChoice::NotAi, 1 );
		update_post_meta( $ids[5], AnalysisCodec::STATUS, Status::Review->value );
		$this->assertStringStartsWith(
			'<div class="aimi-scan__attention" data-aimi-attention><h2 tabindex="-1">What needs attention</h2><p>No image waiting for review</p></div><h2>Images by status</h2>',
			$this->page()->summary()
		);

		// Only entries with images are listed.
		update_post_meta( $ids[0], AnalysisCodec::STATUS, Status::Review->value );
		update_post_meta( $ids[1], AnalysisCodec::STATUS, Status::Review->value );
		$this->assertSame( array( $list . 'review' => '2 images to review' ), $this->attention() );

		update_post_meta( $ids[2], AnalysisCodec::STATUS, Status::Error->value );
		// max() only tells PHPStan that the ID is positive, as delete_post_meta() asks.
		delete_post_meta( max( 1, $ids[3] ), AnalysisCodec::STATUS );
		update_post_meta( $ids[4], AnalysisCodec::RULES_VERSION, '1.0' );
		$scope = 'upload.php?page=aimi-scan&#038;aimi_scope=earlier-rules#aimi-library-scan';
		$this->assertSame(
			array(
				$list . 'review'      => '2 images to review',
				$list . 'error'       => '1 image whose analysis ended with an error',
				$list . 'not_scanned' => '1 image never analysed',
				$scope                => '1 image analysed with earlier detection rules: go to the library scan',
			),
			$this->attention()
		);

		// The last link selects its scan scope; an unknown one leaves the default.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		foreach ( array(
			'earlier-rules' => 'earlier-rules',
			'nonsense'      => 'pending',
		) as $asked => $selected ) {
			$_GET['aimi_scope'] = $asked;
			ob_start();
			$this->page()->render();
			$html = (string) ob_get_clean();
			unset( $_GET['aimi_scope'] );

			$this->assertSame( 1, preg_match_all( '#name="aimi-scope" value="([^"]+)" checked=#', $html, $checked ) );
			$this->assertSame( array( $selected ), $checked[1] );
			$this->assertStringContainsString( '<h2 id="aimi-library-scan" tabindex="-1">Library scan</h2>', $html );
		}
	}

	public function test_the_csv_export_neutralises_formulas_in_untrusted_text(): void {
		$id = $this->upload( 'report.jpg' );
		update_post_meta( $id, '_wp_attached_file', '=HYPERLINK("http://evil.test","x").jpg' );
		// A name a filter added, and a stored version no detector wrote.
		update_post_meta( $id, AnalysisCodec::AI_TOOLS, '["=cmd|calc"]' );
		update_post_meta( $id, AnalysisCodec::RULES_VERSION, '1.1+1' );
		$minus = $this->upload( 'minus.jpg' );
		update_post_meta( $minus, AnalysisCodec::RULES_VERSION, '-1' );
		$pdf = self::factory()->attachment->create_object(
			array(
				'file'           => 'doc.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);

		$out = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$this->assertIsResource( $out );
		$this->page()->report( $out );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream above.

		$lines = explode( "\r\n", substr( $csv, 3 ) );
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );
		$this->assertSame( '"ID","File","Status","Status code","Manual choice","Detected status","Analysed at (UTC)","Error","IPTC","C2PA","Signature","AI tool","Deciding signal","Confidence","Rules version"', $lines[0] );
		$this->assertStringStartsWith( $id . ',"\'=HYPERLINK(""http://evil.test"",""x"").jpg","No marker found","no_marker","auto","no_marker",', $lines[1] );
		$this->assertStringEndsWith( ',"\'=cmd|calc","","","1.1+1"', $lines[1] );
		$this->assertStringEndsWith( ',"\'-1"', $lines[2] );
		$this->assertStringNotContainsString( (string) $pdf . ',', $csv, 'Images only.' );
		$this->assertSame( array( '' ), array_slice( $lines, 3 ) );
	}

	public function test_scan_routes_need_manage_options_and_a_valid_token(): void {
		$this->upload( 'route.jpg' );
		$routes = array( '/scan', '/scan/batch', '/scan/pause', '/scan/resume', '/scan/cancel' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( 'GET', '/scan' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( $routes as $route ) {
			$this->assertSame( 403, $this->rest( 'POST', $route, array( 'token' => str_repeat( 'a', 32 ) ) )->get_status(), $route );
		}
		$this->assertNull( $this->scanner()->current(), 'Nothing started.' );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			add_user_to_blog( get_current_blog_id(), $admin, 'administrator' );
		}
		wp_set_current_user( $admin );

		$this->assertSame( 400, $this->rest( 'POST', '/scan', array( 'scope' => 'everything' ) )->get_status() );
		$started = $this->rest( 'POST', '/scan' );
		$this->assertSame( 200, $started->get_status() );
		$data = $started->get_data();
		$this->assertSame( array( 'running', true ), array( $data['state'], $data['active'] ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{32}$/', $data['token'] );
		$this->assertSame( 'pending', $data['job']['scope'] );

		$this->assertSame( 409, $this->rest( 'POST', '/scan' )->get_status(), 'One active scan at a time.' );
		$this->assertSame( 400, $this->rest( 'POST', '/scan/batch', array( 'token' => 'short' ) )->get_status() );
		$this->assertSame(
			400,
			$this->rest(
				'POST',
				'/scan/batch',
				array(
					'token' => $data['token'],
					'limit' => 500,
				)
			)->get_status()
		);
		$this->assertSame( 409, $this->rest( 'POST', '/scan/batch', array( 'token' => str_repeat( 'b', 32 ) ) )->get_status(), 'Another holder.' );

		$batch = $this->rest( 'POST', '/scan/batch', array( 'token' => $data['token'] ) )->get_data();
		$this->assertSame( 'completed', $batch['state'] );
		$this->assertStringContainsString( 'Scan complete.', $batch['message'] );
		$this->assertStringContainsString( 'Final report', $batch['html'] );
		$this->assertIsString( $batch['summary'] );
	}

	/**
	 * Asserts that $call throws a ScanConflict for $reason.
	 *
	 * @param string   $reason  Expected reason.
	 * @param callable $call    Scanner call.
	 * @param string   $message Assertion message.
	 */
	private function assertConflict( string $reason, callable $call, string $message = '' ): void {
		try {
			$call();
		} catch ( ScanConflict $conflict ) {
			$this->assertSame( $reason, $conflict->reason, $message );
			return;
		}

		$this->fail( 'No conflict. ' . $message );
	}

	/**
	 * Leaves the job as a batch that dies while it analyses $id leaves it:
	 * the job is copied during that Analysis and put back after the batch.
	 *
	 * @param int $id Attachment ID.
	 */
	private function crash_on( int $id ): void {
		$left = null;
		$copy = static function ( $file, $asked ) use ( $id, &$left ) {
			$job = ( new ScanJobStore() )->get();
			if ( $id === $asked && $id === $job?->in_progress ) {
				$left = $job;
			}
			return $file;
		};
		add_filter( 'get_attached_file', $copy, 10, 2 );
		$this->scanner()->run_batch( 'tab', 2 );
		remove_filter( 'get_attached_file', $copy, 10 );

		$this->assertInstanceOf( ScanJob::class, $left, 'The image was in progress while it was analysed.' );
		( new ScanJobStore() )->save( $left );
		( new ScanLock( fn(): int => $this->now ) )->acquire( 'tab', LibraryScanner::LOCK_TTL );
	}

	/**
	 * A scanner on the test clock, as a new request would build it.
	 */
	private function scanner(): LibraryScanner {
		$clock = fn(): int => $this->now;

		return new LibraryScanner( Analyzer::create(), new AnalysisRepository(), new ScanJobStore(), new ScanLock( $clock ), $clock );
	}

	/**
	 * The entries that need attention: link text by URL, without the admin's address.
	 *
	 * @return array<string, string>
	 */
	private function attention(): array {
		$block = (string) strstr( $this->page()->summary(), '</div>', true );
		preg_match_all( '#<li><a href="[^"]*/wp-admin/([^"]+)">([^<]+)</a></li>#', $block, $links );

		return array_combine( $links[1], $links[2] );
	}

	/**
	 * The scan page on the test clock.
	 */
	private function page(): ScanPage {
		return new ScanPage( $this->scanner(), new AnalysisRepository() );
	}

	/**
	 * Dispatches a REST request to the scan routes.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function rest( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/aimi/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}
}
