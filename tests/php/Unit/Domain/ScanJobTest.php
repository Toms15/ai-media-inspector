<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\ScanJob;
use AiMediaInspector\Domain\ScanScope;
use AiMediaInspector\Domain\ScanState;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * The Library scan job's states, counts and stored form (ADR 0013).
 */
final class ScanJobTest extends TestCase {

	public function test_batches_add_up_and_the_last_completes_the_job(): void {
		$job = ScanJob::start( 'job', ScanScope::Pending, 3, 100 );
		$this->assertSame( ScanState::Running, $job->state );
		$this->assertSame( 0, $job->progress() );

		$job = $job->with_batch( 12, 2, 1, 1, 0, array( 'generated' => 1 ), false, 101 );
		$this->assertSame( 12, $job->cursor );
		$this->assertSame( 66, $job->progress() );
		$this->assertSame( ScanState::Running, $job->state );

		$job = $job->with_batch( 20, 1, 0, 0, 1, array(), true, 102 );
		$this->assertSame( ScanState::Completed, $job->state );
		$this->assertSame( array( 3, 1, 1, 1 ), array( $job->examined, $job->analysed, $job->skipped, $job->failed ) );
		$this->assertSame( array( 'generated' => 1 ), $job->counts );
		$this->assertSame( 100, $job->progress() );
		$this->assertFalse( $job->is_active() );
	}

	public function test_progress_never_passes_100_when_images_arrive_during_the_scan(): void {
		$job = ScanJob::start( 'job', ScanScope::All, 2, 0 )->with_batch( 9, 5, 5, 0, 0, array(), false, 1 );

		$this->assertSame( 100, $job->progress() );
		$this->assertSame( 0, ScanJob::start( 'job', ScanScope::All, 0, 0 )->progress() );
	}

	public function test_pause_resume_and_cancel_follow_the_state(): void {
		$running = ScanJob::start( 'job', ScanScope::All, 5, 0 );
		$paused  = $running->pause( 1 );
		$this->assertSame( ScanState::Paused, $paused->state );
		$this->assertTrue( $paused->is_active() );

		// A batch already under way when the scan was paused keeps its work, and the pause.
		$paused = $paused->with_batch( 4, 1, 1, 0, 0, array(), false, 2 );
		$this->assertSame( ScanState::Paused, $paused->state );
		$this->assertSame( 4, $paused->cursor );

		$this->assertSame( ScanState::Running, $paused->resume( 3 )->state );
		$this->assertSame( ScanState::Running, $running->resume( 3 )->state, 'A running scan whose page was closed is taken over.' );
		$this->assertSame( ScanState::Cancelled, $paused->cancel( 4 )->state );
		$this->assertSame( 4, $paused->cancel( 4 )->cursor );
	}

	public function test_an_image_in_progress_is_kept_by_a_pause_and_passed_over_by_a_resume(): void {
		$job  = ScanJob::start( 'job', ScanScope::All, 5, 0 )->with_batch( 4, 1, 1, 0, 0, array(), false, 1 )->working_on( 9, 2 );
		$left = $job->pause( 3 );
		$this->assertSame( array( 4, 9, 2 ), array( $left->cursor, $left->in_progress, $left->in_progress_since ) );
		$this->assertEquals( $left, ScanJob::from_array( $left->to_array() ) );

		$resumed = $left->resume( 5 );
		$this->assertSame( array( ScanState::Running, 9, 2, 1, 1, 0 ), array( $resumed->state, $resumed->cursor, $resumed->examined, $resumed->analysed, $resumed->failed, $resumed->in_progress ) );

		// The batch ended: nothing is left in progress, and a resume passes over nothing.
		$ended = $job->with_batch( 9, 1, 1, 0, 0, array(), false, 5 );
		$this->assertSame( array( 0, 2, 0 ), array( $ended->in_progress, $ended->resume( 6 )->examined, $ended->resume( 6 )->failed ) );

		// A job stored by an earlier version, or an image not after the cursor.
		$this->assertSame( 0, ScanJob::from_array( array_diff_key( $job->to_array(), array( 'in_progress' => 0 ) ) )?->in_progress );
		$this->assertSame( 0, ScanJob::from_array( array( 'in_progress' => 4 ) + $job->to_array() )?->in_progress );
	}

	/**
	 * Each case: a change that the job refuses.
	 *
	 * @return array<string, array{callable(ScanJob): ScanJob}>
	 */
	public static function refused(): array {
		return array(
			'pause a paused scan'       => array( static fn( ScanJob $job ): ScanJob => $job->pause( 1 )->pause( 2 ) ),
			'resume a cancelled scan'   => array( static fn( ScanJob $job ): ScanJob => $job->cancel( 1 )->resume( 2 ) ),
			'cancel a completed scan'   => array( static fn( ScanJob $job ): ScanJob => $job->with_batch( 1, 1, 1, 0, 0, array(), true, 1 )->cancel( 2 ) ),
			'batch on a cancelled scan' => array( static fn( ScanJob $job ): ScanJob => $job->cancel( 1 )->with_batch( 9, 1, 1, 0, 0, array(), false, 2 ) ),
			'cursor going back'         => array( static fn( ScanJob $job ): ScanJob => $job->with_batch( 9, 1, 1, 0, 0, array(), false, 1 )->with_batch( 3, 1, 1, 0, 0, array(), false, 2 ) ),
		);
	}

	/**
	 * Each refused change throws.
	 *
	 * @dataProvider refused
	 *
	 * @param callable $change Change to try.
	 *
	 * @phpstan-param callable(ScanJob): ScanJob $change
	 */
	public function test_invalid_changes_are_refused( callable $change ): void {
		$this->expectException( DomainException::class );
		$change( ScanJob::start( 'job', ScanScope::All, 5, 0 ) );
	}

	public function test_the_stored_form_round_trips_and_rejects_bad_values(): void {
		$job = ScanJob::start( 'job', ScanScope::Errors, 7, 100 )->with_batch(
			30,
			2,
			2,
			0,
			0,
			array(
				'error'     => 1,
				'no_marker' => 1,
			),
			false,
			105
		)->pause( 106 );

		$this->assertEquals( $job, ScanJob::from_array( $job->to_array() ) );

		$this->assertNull( ScanJob::from_array( 'job' ) );
		$this->assertNull( ScanJob::from_array( array( 'id' => '' ) + $job->to_array() ) );
		$this->assertNull( ScanJob::from_array( array( 'scope' => 'everything' ) + $job->to_array() ) );
		$this->assertNull( ScanJob::from_array( array( 'state' => 'stuck' ) + $job->to_array() ) );

		$tampered = ScanJob::from_array(
			array(
				'cursor' => -5,
				'total'  => '7',
				'counts' => array(
					'generated' => 2,
					'bogus'     => 3,
					'edited'    => -1,
				),
			) + $job->to_array()
		);
		$this->assertNotNull( $tampered );
		$this->assertSame( 0, $tampered->cursor );
		$this->assertSame( 0, $tampered->total );
		$this->assertSame( array( 'generated' => 2 ), $tampered->counts );
	}
}
