<?php
/**
 * Runs Library scans in batches.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Scan;

use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\ScanJob;
use AiMediaInspector\Domain\ScanScope;
use AiMediaInspector\Domain\ScanState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\OneOffRunStore;
use AiMediaInspector\Storage\ScanJobStore;
use AiMediaInspector\Storage\ScanLock;
use Closure;
use DomainException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The Library scan service, shared by the admin page (through REST) and
 * WP-CLI: each caller holds the lock under its own token and calls
 * `run_batch()` until the job is no longer running. Images are paged by an
 * ID cursor, never by offset, so images added or removed during the scan
 * never shift the pages. One image that fails never stops the scan
 * (ADR 0013), nor does one that kills the process: it is stored as in
 * progress before its Analysis, and a scan that finds it there later
 * passes it over (ADR 0006).
 *
 * @phpstan-type Tally array{cursor: int, examined: int, analysed: int, skipped: int, failed: int, counts: array<string, int>}
 */
final class LibraryScanner {

	/**
	 * Seconds the lock lasts without a batch: how long a closed page keeps
	 * the scan from being resumed elsewhere.
	 */
	public const LOCK_TTL = 120;

	/**
	 * Images examined per batch by default, and at most.
	 */
	public const BATCH_SIZE = 10;
	public const MAX_BATCH  = 50;

	/**
	 * Seconds after which a batch stops early, well within the lock's life
	 * and PHP's usual time limit.
	 */
	public const TIME_BUDGET = 20.0;

	/**
	 * Attachment statuses the scan and the counts take, as the Media Library
	 * list shows them. The SQL below spells the same list.
	 */
	public const POST_STATUSES = array( 'inherit', 'private' );

	/**
	 * Nothing examined yet.
	 */
	private const NOTHING = array(
		'cursor'   => 0,
		'examined' => 0,
		'analysed' => 0,
		'skipped'  => 0,
		'failed'   => 0,
		'counts'   => array(),
	);

	/**
	 * Stored Rules versions not lower than the current one, once read.
	 *
	 * @var non-empty-list<string>|null
	 */
	private ?array $current_rules = null;

	/**
	 * Builds the scanner.
	 *
	 * @param Analyzer           $analyzer   Runs and stores Analyses.
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 * @param ScanJobStore       $jobs       Where the job is kept.
	 * @param ScanLock           $lock       Lock against two scans at once.
	 * @param Closure            $clock      Current Unix time.
	 * @param OneOffRunStore     $runs       Images that crashed a one-off run.
	 *
	 * @phpstan-param Closure(): int $clock
	 */
	public function __construct(
		private readonly Analyzer $analyzer,
		private readonly AnalysisRepository $repository,
		private readonly ScanJobStore $jobs,
		private readonly ScanLock $lock,
		private readonly Closure $clock,
		private readonly OneOffRunStore $runs = new OneOffRunStore(),
	) {}

	/**
	 * The scanner on the wall clock.
	 *
	 * @param Analyzer           $analyzer   Runs and stores Analyses.
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 */
	public static function create( Analyzer $analyzer, AnalysisRepository $repository ): self {
		$clock = static fn(): int => time();

		return new self( $analyzer, $repository, new ScanJobStore(), new ScanLock( $clock ), $clock );
	}

	/**
	 * A new random holder token: 32 letters and digits.
	 */
	public static function token(): string {
		return wp_generate_password( 32, false, false );
	}

	/**
	 * The current or last job, or null when no scan was ever started.
	 */
	public function current(): ?ScanJob {
		return $this->jobs->get();
	}

	/**
	 * Whether a holder other than $token drives the scan now.
	 *
	 * @param string|null $token Caller's token, if it has one.
	 */
	public function held_by_other( ?string $token ): bool {
		return $this->lock->held_by_other( $token );
	}

	/**
	 * Releases the lock if $token holds it: a caller that stops for any
	 * reason (WP-CLI on an error) never keeps the next scan out.
	 *
	 * @param string $token Holder token.
	 */
	public function release( string $token ): void {
		$this->lock->release( $token );
	}

	/**
	 * Starts a scan held by $token.
	 *
	 * @param ScanScope $scope Which images to analyse.
	 * @param string    $token Holder token.
	 *
	 * @throws ScanConflict When a scan is active, or another holder has the lock.
	 * @throws Throwable When counting or storing the new job fails; the lock is released first.
	 */
	public function start( ScanScope $scope, string $token ): ScanJob {
		if ( true === $this->current()?->is_active() ) {
			throw ScanConflict::active();
		}

		if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
			throw ScanConflict::locked();
		}

		try {
			$job = ScanJob::start( self::token(), $scope, $this->count( $scope ), ( $this->clock )() );
			$this->jobs->save( $job );
		} catch ( Throwable $error ) {
			// A start that failed must not keep the next attempt out for LOCK_TTL.
			$this->lock->release( $token );
			throw $error;
		}

		return $job;
	}

	/**
	 * Resumes a paused scan, or takes over a running one whose holder went
	 * away (its lock expired), from where its cursor stands. An image still
	 * in progress crashed the scan: it counts as failed and is passed over
	 * (ADR 0006).
	 *
	 * @param string $token New holder token.
	 *
	 * @throws ScanConflict When no scan is active, or another holder has the lock.
	 * @throws Throwable When the job cannot be resumed after the lock was taken; the lock is released first.
	 */
	public function resume( string $token ): ScanJob {
		$this->active();
		if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
			throw ScanConflict::locked();
		}

		$now = ( $this->clock )();

		try {
			return $this->change( static fn( ScanJob $current ): ScanJob => $current->resume( $now ) );
		} catch ( Throwable $error ) {
			// Cancelled or completed meanwhile: do not keep the next attempt out for LOCK_TTL.
			$this->lock->release( $token );
			throw $error;
		}
	}

	/**
	 * Pauses the running scan and releases the lock. Only the holder may,
	 * or anyone once the lock expired.
	 *
	 * @param string $token Holder token.
	 *
	 * @throws ScanConflict When the scan is not running, or another holder has the lock.
	 */
	public function pause( string $token ): ScanJob {
		$this->active();
		if ( $this->lock->held_by_other( $token ) ) {
			throw ScanConflict::locked();
		}

		$now = ( $this->clock )();
		$job = $this->change( static fn( ScanJob $current ): ScanJob => $current->pause( $now ) );
		$this->lock->release( $token );

		return $job;
	}

	/**
	 * Cancels the active scan, whoever holds it, and clears the lock: a
	 * stuck scan can always be stopped. What was analysed stays.
	 *
	 * @throws ScanConflict When no scan is active.
	 */
	public function cancel(): ScanJob {
		$now = ( $this->clock )();
		$job = $this->change( static fn( ScanJob $current ): ScanJob => $current->cancel( $now ) );
		$this->lock->clear();

		return $job;
	}

	/**
	 * Examines the next images after the cursor and analyses those in
	 * scope, until $limit images or the time budget. An image that throws
	 * is counted as failed and passed over. Before each Analysis the job is
	 * saved with that image in progress and the work done so far, so an
	 * image that kills the process is known afterwards (ADR 0006). The job
	 * is read again before it is saved: a scan cancelled meanwhile stays
	 * cancelled, a paused one keeps the work done and stays paused; both end
	 * the batch.
	 *
	 * @param string $token Holder token.
	 * @param int    $limit Images to examine at most (1 to MAX_BATCH).
	 *
	 * @throws ScanConflict When the scan is not running, or another holder has the lock.
	 * @throws Throwable When the job cannot be changed after the lock was taken; the lock is released first.
	 */
	public function run_batch( string $token, int $limit = self::BATCH_SIZE ): ScanJob {
		$job = $this->active();
		if ( ScanState::Running !== $job->state ) {
			throw ScanConflict::state();
		}

		if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
			throw ScanConflict::locked();
		}

		if ( $this->is_abandoned( $job ) ) {
			$now = ( $this->clock )();
			try {
				$job = $this->change( fn( ScanJob $current ): ScanJob => $this->is_abandoned( $current ) ? $current->pass_over( $now ) : $current );
				if ( ScanState::Running !== $job->state ) {
					throw ScanConflict::state();
				}
			} catch ( Throwable $error ) {
				// Paused or cancelled meanwhile: do not keep the next holder out for LOCK_TTL.
				$this->lock->release( $token );
				throw $error;
			}
		}

		$limit = max( 1, min( self::MAX_BATCH, $limit ) );
		$ids   = $this->ids_after( $job->scope, $job->cursor, $limit );
		$tally = $this->examine(
			$job->scope,
			$ids,
			self::TIME_BUDGET,
			function ( int $id, array $tally ) use ( &$job, $token ): bool {
				[ $job, $goes_on ] = $this->record( $job, $tally, $token, $id );

				return $goes_on;
			}
		);

		if ( null === $tally ) {
			return $job;
		}

		$finished = array() === $ids || end( $ids ) === $tally['cursor'];

		return $this->record( $job, $tally, $token, null, $finished && count( $ids ) < $limit )[0];
	}

	/**
	 * Whether the image in progress was left by a batch that died, seen from
	 * a batch that nobody resumed: a younger one may be under way in a second
	 * request with the same token (a reloaded or duplicated tab).
	 *
	 * @param ScanJob $job Stored job.
	 */
	private function is_abandoned( ScanJob $job ): bool {
		return $job->in_progress > 0 && ( $this->clock )() - $job->in_progress_since > self::LOCK_TTL;
	}

	/**
	 * Saves what a batch did since it last saved, and the image it analyses
	 * next. Only over the job as this batch left it: the same token may run
	 * two batches at once (a reloaded or duplicated tab), and an expired lock
	 * may have changed hands. When the cursor moved, the batch is dropped;
	 * the Analyses it stored stay, they are idempotent.
	 *
	 * @param ScanJob  $job   Job as this batch last read or saved it.
	 * @param array    $tally What it did since.
	 * @param string   $token Holder token.
	 * @param int|null $next  Image about to be analysed, or null at the end of the batch.
	 * @param bool     $done  Whether no image is left.
	 *
	 * @phpstan-param Tally $tally
	 * @return array{ScanJob, bool} The job as stored now, and whether the batch goes on.
	 */
	private function record( ScanJob $job, array $tally, string $token, ?int $next, bool $done = false ): array {
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$fresh = $this->jobs->get();
			if ( null === $fresh || $fresh->id !== $job->id || ! $fresh->is_active() ) {
				$this->lock->release( $token );

				return array( $fresh ?? $job, false );
			}

			if ( $fresh->cursor !== $job->cursor || $this->lock->held_by_other( $token ) ) {
				return array( $fresh, false );
			}

			$now = ( $this->clock )();
			try {
				$saved = self::add( $fresh, $tally, $done, $now );
			} catch ( DomainException ) {
				return array( $fresh, false );
			}

			$running = ScanState::Running === $saved->state;
			if ( null !== $next && $running ) {
				$saved = $saved->working_on( $next, $fresh->in_progress === $next ? $fresh->in_progress_since : $now );
			}

			// A pause or another write in between: read again and retry.
			if ( $this->jobs->replace( $fresh, $saved ) ) {
				if ( ! $running ) {
					$this->lock->release( $token );
				}

				return array( $saved, $running );
			}
		}

		return array( $this->jobs->get() ?? $job, false );
	}

	/**
	 * $job with $tally added.
	 *
	 * @param ScanJob $job   Job.
	 * @param array   $tally What was done since it was saved.
	 * @param bool    $done  Whether no image is left.
	 * @param int     $now   Unix time.
	 *
	 * @phpstan-param Tally $tally
	 */
	private static function add( ScanJob $job, array $tally, bool $done, int $now ): ScanJob {
		return $job->with_batch( max( $job->cursor, $tally['cursor'] ), $tally['examined'], $tally['analysed'], $tally['skipped'], $tally['failed'], $tally['counts'], $done, $now );
	}

	/**
	 * Analyses the listed images in $scope once, outside the stored job: a
	 * one-off run (`wp aimi scan --ids`) that leaves the page's job and its
	 * report alone. It holds the lock under $token like any scan, refreshes
	 * it every batch and always releases it. IDs that are not image
	 * attachments in $scope are left out; one image that fails never stops
	 * the run (ADR 0013). An image that killed an earlier one-off run is
	 * counted as failed and not analysed, until a run ends (ADR 0006).
	 *
	 * @param int[]         $ids      Attachment IDs.
	 * @param ScanScope     $scope    Which of them to analyse.
	 * @param string        $token    Holder token.
	 * @param callable|null $progress Called with the tally after each batch.
	 * @param int           $batch    Images per batch, between two lock refreshes (1 to MAX_BATCH).
	 *
	 * @phpstan-param list<int> $ids
	 * @return ScanJob The run's counters, completed and not stored.
	 *
	 * @phpstan-param callable(ScanJob): void|null $progress
	 *
	 * @throws ScanConflict When a scan is active, or another holder has the lock.
	 * @throws Throwable When something outside any one image fails; the lock is released first.
	 */
	public function run_ids( array $ids, ScanScope $scope, string $token, ?callable $progress = null, int $batch = self::BATCH_SIZE ): ScanJob {
		if ( true === $this->current()?->is_active() ) {
			throw ScanConflict::active();
		}

		if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
			throw ScanConflict::locked();
		}

		try {
			// Checked again under the lock: a job started in between keeps this run out by construction.
			if ( true === $this->jobs->get()?->is_active() ) {
				throw ScanConflict::active();
			}

			$targets = $this->ids_in( $scope, $ids );
			$passed  = $this->runs->crashed();
			$crashed = count( array_intersect( $targets, $passed ) );
			$job     = ScanJob::start( self::token(), $scope, count( $targets ), ( $this->clock )() )
				->with_batch( 0, $crashed, 0, 0, $crashed, array(), false, ( $this->clock )() );

			try {
				$job = $this->run_chunks( $job, array_values( array_diff( $targets, $passed ) ), $passed, $token, $progress, max( 1, min( self::MAX_BATCH, $batch ) ) );
			} catch ( Throwable $error ) {
				// Stopped, not crashed: no image is in progress. Another holder's record is left alone.
				if ( ! $this->lock->held_by_other( $token ) ) {
					$this->runs->save( 0, $passed );
				}
				throw $error;
			}

			if ( ! $this->lock->held_by_other( $token ) ) {
				$this->runs->clear();
			}

			return $job->with_batch( $job->cursor, 0, 0, 0, 0, array(), true, ( $this->clock )() );
		} finally {
			$this->lock->release( $token );
		}
	}

	/**
	 * Analyses the images of a one-off run, chunk by chunk. Each is stored
	 * as in progress first, and the lock refreshed with it.
	 *
	 * @param ScanJob       $job      The run's counters so far.
	 * @param int[]         $targets  Attachment IDs, ascending.
	 * @param int[]         $passed   Images that crashed earlier runs.
	 * @param string        $token    Holder token.
	 * @param callable|null $progress Called with the tally after each chunk.
	 * @param int           $size     Images per chunk.
	 *
	 * @phpstan-param list<int> $targets
	 * @phpstan-param list<int> $passed
	 * @phpstan-param callable(ScanJob): void|null $progress
	 * @phpstan-param int<1, max> $size
	 *
	 * @throws ScanConflict When another holder took the lock.
	 */
	private function run_chunks( ScanJob $job, array $targets, array $passed, string $token, ?callable $progress, int $size ): ScanJob {
		foreach ( array_chunk( $targets, $size ) as $chunk ) {
			if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
				throw ScanConflict::locked();
			}

			$tally = $this->examine(
				$job->scope,
				$chunk,
				INF,
				function ( int $id, array $tally ) use ( &$job, $passed, $token ): bool {
					if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
						throw ScanConflict::locked();
					}
					$job = self::add( $job, $tally, false, ( $this->clock )() );
					$this->runs->save( $id, $passed );

					return true;
				}
			);

			// Only now: the calls above have moved the job.
			$job = self::add( $job, $tally ?? self::NOTHING, false, ( $this->clock )() );
			if ( null !== $progress ) {
				$progress( $job );
			}
		}

		return $job;
	}

	/**
	 * The images a scan in $scope would analyse now, in ID order: every one
	 * in scope, less those whose Analysis is up to date for "pending". Reads
	 * only; for a dry run.
	 *
	 * @param ScanScope  $scope Scope.
	 * @param int[]|null $ids   Only among these IDs; null for the whole library.
	 *
	 * @phpstan-param list<int>|null $ids
	 * @return \Generator<int, int>
	 */
	public function planned( ScanScope $scope, ?array $ids = null ): \Generator {
		$pages = null === $ids ? null : array_chunk( $this->ids_in( $scope, $ids ), self::MAX_BATCH );
		$page  = 0;
		$after = 0;

		do {
			$batch = null === $pages ? $this->ids_after( $scope, $after, self::MAX_BATCH ) : ( $pages[ $page++ ] ?? array() );
			foreach ( $batch as $id ) {
				if ( ScanScope::Pending !== $scope || $this->needs_analysis( $id ) ) {
					yield $id;
				}
			}
			$after = (int) end( $batch );
		} while ( array() !== $batch );
	}

	/**
	 * The image attachments in $scope among $ids, ascending and unique:
	 * what `--ids` may name, and what a one-off run takes.
	 *
	 * @param ScanScope $scope Scope.
	 * @param int[]     $ids   Attachment IDs.
	 *
	 * @phpstan-param list<int> $ids
	 * @return list<int>
	 */
	public function ids_in( ScanScope $scope, array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		sort( $ids );

		[ $args, $current ] = $this->filters( $scope );
		$rules              = implode( ',', array_fill( 0, count( $current ), '%s' ) );

		$found = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $rules and $in are one placeholder per value, filled by the spreads below; read once.
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND p.post_status IN ('inherit', 'private') AND ( %d = 0 OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s) ) AND ( %d = 0 OR ( EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = '1') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value IN ({$rules})) ) ) AND p.ID IN ({$in}) ORDER BY p.ID ASC",
					...array_merge( $args, $current, $chunk )
				)
			);
			// phpcs:enable
			$found = array_merge( $found, array_values( array_map( 'intval', $rows ) ) );
		}

		return $found;
	}

	/**
	 * Images in scope now.
	 *
	 * @param ScanScope $scope Scope.
	 */
	public function count( ScanScope $scope ): int {
		global $wpdb;

		[ $args, $current ] = $this->filters( $scope );
		$rules              = implode( ',', array_fill( 0, count( $current ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $rules is one placeholder per value, filled by the spread; a count over posts and post meta, nothing to cache between batches.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND p.post_status IN ('inherit', 'private') AND ( %d = 0 OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s) ) AND ( %d = 0 OR ( EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = '1') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value IN ({$rules})) ) )",
				...array_merge( $args, $current )
			)
		);
		// phpcs:enable

		return $count;
	}

	/**
	 * IDs of the images in scope after $cursor, ascending.
	 *
	 * @param ScanScope $scope  Scope.
	 * @param int       $cursor Last ID already examined.
	 * @param int       $limit  How many at most.
	 * @return list<int>
	 */
	public function ids_after( ScanScope $scope, int $cursor, int $limit ): array {
		global $wpdb;

		[ $args, $current ] = $this->filters( $scope );
		$rules              = implode( ',', array_fill( 0, count( $current ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $rules is one placeholder per value, filled by the spread; keyset paging by ID, each page is read once.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND p.post_status IN ('inherit', 'private') AND ( %d = 0 OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s) ) AND ( %d = 0 OR ( EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = '1') AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value IN ({$rules})) ) ) AND p.ID > %d ORDER BY p.ID ASC LIMIT %d",
				...array_merge( $args, $current, array( max( 0, $cursor ), max( 1, $limit ) ) )
			)
		);
		// phpcs:enable

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Analyses $ids in $scope, in order, until they run out or $budget
	 * seconds pass: the loop every scan shares. An image that throws is
	 * counted as failed and passed over.
	 *
	 * @param ScanScope $scope  Scope.
	 * @param int[]     $ids    Attachment IDs, ascending.
	 * @param float     $budget Seconds after which it stops early.
	 * @param Closure   $before Called before each Analysis with the image and what was done since the last call, to save both; false ends the loop.
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-param Closure(int, Tally): bool $before
	 * @phpstan-return Tally|null
	 * @return array|null What was done since $before was last called, or null when it ended the loop.
	 */
	private function examine( ScanScope $scope, array $ids, float $budget, Closure $before ): ?array {
		$started = microtime( true );
		$tally   = self::NOTHING;

		foreach ( $ids as $id ) {
			try {
				$outcome = ScanScope::Pending !== $scope || $this->needs_analysis( $id ) ? 'analysed' : 'skipped';
			} catch ( Throwable ) {
				$outcome = 'failed';
			}

			if ( 'analysed' === $outcome ) {
				if ( ! $before( $id, $tally ) ) {
					return null;
				}
				$tally = self::NOTHING;

				try {
					$this->analyzer->analyse( $id, verify: true );
					$tally['counts'][ $this->repository->effective_status( $id )->value ] = 1;
				} catch ( Throwable ) {
					$outcome = 'failed';
				}
			}

			$tally['cursor'] = $id;
			++$tally['examined'];
			++$tally[ $outcome ];

			if ( microtime( true ) - $started > $budget ) {
				break;
			}
		}

		return $tally;
	}

	/**
	 * Whether the scope "never analysed or stale" takes this image: so does
	 * a Signature verifier pass left pending or running too long by WP-Cron
	 * (ADR 0006), which the scan then runs inline.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function needs_analysis( int $attachment_id ): bool {
		return null === $this->repository->find( $attachment_id ) || $this->analyzer->is_stale( $attachment_id ) || $this->analyzer->signature_pending( $attachment_id );
	}

	/**
	 * Applies $change to the active job and saves it with a compare-and-swap,
	 * reading the job again when a batch saved in between: a pause, resume
	 * or cancel never writes back a stale copy that would move the cursor
	 * back (ADR 0013).
	 *
	 * @param callable $change Builds the new job from the stored one.
	 *
	 * @phpstan-param callable(ScanJob): ScanJob $change
	 *
	 * @throws ScanConflict When no scan is active, the change does not fit its state, or the job keeps changing.
	 */
	private function change( callable $change ): ScanJob {
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$job = $this->active();
			try {
				$next = $change( $job );
			} catch ( DomainException ) {
				throw ScanConflict::state();
			}

			if ( $this->jobs->replace( $job, $next ) ) {
				return $next;
			}
		}

		throw ScanConflict::state();
	}

	/**
	 * The active job.
	 *
	 * @throws ScanConflict When there is none.
	 */
	private function active(): ScanJob {
		$job = $this->current();
		if ( null === $job || ! $job->is_active() ) {
			throw ScanConflict::state();
		}

		return $job;
	}

	/**
	 * Query values of image attachments (inherit or private) in $scope: the
	 * MIME pattern; whether only `error` Analyses count, with that meta key
	 * and value; whether only Earlier-rules analyses count (an Analysis
	 * whose Rules version is lower than the current one, or missing,
	 * ADR 0017), with the status, Rewritten file and Rules version keys: a
	 * Rewritten file's kept result is not one, it cannot be redone
	 * (ADR 0011). Then the Rules versions that are not earlier, one
	 * placeholder each.
	 *
	 * @param ScanScope $scope Scope.
	 * @return array{list<int|string>, non-empty-list<string>}
	 */
	private function filters( ScanScope $scope ): array {
		global $wpdb;

		$earlier = ScanScope::EarlierRules === $scope;

		return array(
			array(
				$wpdb->esc_like( 'image/' ) . '%',
				ScanScope::Errors === $scope ? 1 : 0,
				AnalysisCodec::STATUS,
				Status::Error->value,
				$earlier ? 1 : 0,
				AnalysisCodec::STATUS,
				AnalysisCodec::REWRITTEN,
				AnalysisCodec::RULES_VERSION,
			),
			$earlier ? $this->current_rules() : array( PhpDetector::RULES_VERSION ),
		);
	}

	/**
	 * The stored Rules versions that are not earlier, read once per scanner:
	 * a scan only ever writes the current version, so the set cannot lose a
	 * member meanwhile.
	 *
	 * @return non-empty-list<string>
	 */
	private function current_rules(): array {
		$this->current_rules ??= $this->repository->current_rules();

		return $this->current_rules;
	}
}
