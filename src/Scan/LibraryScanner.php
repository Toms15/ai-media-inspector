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
 * (ADR 0013).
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
	 *
	 * @phpstan-param Closure(): int $clock
	 */
	public function __construct(
		private readonly Analyzer $analyzer,
		private readonly AnalysisRepository $repository,
		private readonly ScanJobStore $jobs,
		private readonly ScanLock $lock,
		private readonly Closure $clock,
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
	 * away (its lock expired), from where its cursor stands.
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
	 * is counted as failed and passed over. The job is read again before it
	 * is saved: a scan cancelled meanwhile stays cancelled, a paused one
	 * keeps the batch's work and stays paused.
	 *
	 * @param string $token Holder token.
	 * @param int    $limit Images to examine at most (1 to MAX_BATCH).
	 *
	 * @throws ScanConflict When the scan is not running, or another holder has the lock.
	 */
	public function run_batch( string $token, int $limit = self::BATCH_SIZE ): ScanJob {
		$job = $this->active();
		if ( ScanState::Running !== $job->state ) {
			throw ScanConflict::state();
		}

		if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
			throw ScanConflict::locked();
		}

		$limit = max( 1, min( self::MAX_BATCH, $limit ) );
		$ids   = $this->ids_after( $job->scope, $job->cursor, $limit );

		[ $cursor, $examined, $analysed, $skipped, $failed, $counts ] = $this->examine( $job->scope, $ids, self::TIME_BUDGET );

		$cursor = max( $job->cursor, $cursor );

		$found = count( $ids );
		$done  = $found === $examined && $found < $limit;
		// Save only over the job this batch started from: the same token may
		// run two batches at once (a reloaded or duplicated tab), and an
		// expired lock may have changed hands. A batch whose starting point
		// moved is dropped; the Analyses it stored stay, they are idempotent.
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$fresh = $this->jobs->get();
			if ( null === $fresh || $fresh->id !== $job->id || ! $fresh->is_active() ) {
				$this->lock->release( $token );

				return $fresh ?? $job;
			}

			if ( $fresh->cursor !== $job->cursor || $this->lock->held_by_other( $token ) ) {
				return $fresh;
			}

			try {
				$next = $fresh->with_batch( $cursor, $examined, $analysed, $skipped, $failed, $counts, $done, ( $this->clock )() );
			} catch ( DomainException ) {
				return $fresh;
			}

			// A pause or another write in between: read again and retry.
			if ( $this->jobs->replace( $fresh, $next ) ) {
				if ( ScanState::Running !== $next->state ) {
					$this->lock->release( $token );
				}

				return $next;
			}
		}

		return $this->jobs->get() ?? $job;
	}

	/**
	 * Analyses the listed images in $scope once, outside the stored job: a
	 * one-off run (`wp aimi scan --ids`) that leaves the page's job and its
	 * report alone. It holds the lock under $token like any scan, refreshes
	 * it every batch and always releases it. IDs that are not image
	 * attachments in $scope are left out; one image that fails never stops
	 * the run (ADR 0013).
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
			$job     = ScanJob::start( self::token(), $scope, count( $targets ), ( $this->clock )() );

			foreach ( array_chunk( $targets, max( 1, min( self::MAX_BATCH, $batch ) ) ) as $chunk ) {
				if ( ! $this->lock->acquire( $token, self::LOCK_TTL ) ) {
					throw ScanConflict::locked();
				}

				[ $cursor, $examined, $analysed, $skipped, $failed, $counts ] = $this->examine( $scope, $chunk, INF );

				$job = $job->with_batch( $cursor, $examined, $analysed, $skipped, $failed, $counts, false, ( $this->clock )() );
				if ( null !== $progress ) {
					$progress( $job );
				}
			}

			return $job->with_batch( $job->cursor, 0, 0, 0, 0, array(), true, ( $this->clock )() );
		} finally {
			$this->lock->release( $token );
		}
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
	 *
	 * @phpstan-param list<int> $ids
	 * @return array{int, int, int, int, int, array<string, int>} Last ID examined, examined, analysed, skipped, failed, analysed per Effective status.
	 */
	private function examine( ScanScope $scope, array $ids, float $budget ): array {
		$started  = microtime( true );
		$cursor   = 0;
		$examined = 0;
		$analysed = 0;
		$skipped  = 0;
		$failed   = 0;
		$counts   = array();

		foreach ( $ids as $id ) {
			$cursor = $id;
			++$examined;

			try {
				if ( ScanScope::Pending === $scope && ! $this->needs_analysis( $id ) ) {
					++$skipped;
				} else {
					$this->analyzer->analyse( $id, verify: true );
					++$analysed;
					$status            = $this->repository->effective_status( $id )->value;
					$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + 1;
				}
			} catch ( Throwable ) {
				++$failed;
			}

			if ( microtime( true ) - $started > $budget ) {
				break;
			}
		}

		return array( $cursor, $examined, $analysed, $skipped, $failed, $counts );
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
	 * The stored Rules versions that are not lower than the current one,
	 * the current one always among them: an Analysis with any other value,
	 * or none, is an Earlier-rules analysis. Versions compare as versions,
	 * so 1.10 is above 1.9. Read once per scanner: a scan only ever writes
	 * the current version, so the set cannot lose a member meanwhile.
	 *
	 * @return non-empty-list<string>
	 */
	private function current_rules(): array {
		global $wpdb;

		if ( null !== $this->current_rules ) {
			return $this->current_rules;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Distinct values on an indexed key, read once per scanner (one request, or one WP-CLI run).
		$stored = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", AnalysisCodec::RULES_VERSION ) );

		$current = array( PhpDetector::RULES_VERSION );
		foreach ( $stored as $version ) {
			if ( is_string( $version ) && '' !== $version && PhpDetector::RULES_VERSION !== $version && version_compare( $version, PhpDetector::RULES_VERSION, '>=' ) ) {
				$current[] = $version;
			}
		}

		$this->current_rules = $current;

		return $current;
	}
}
