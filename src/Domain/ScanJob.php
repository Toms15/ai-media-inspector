<?php
/**
 * State of a Library scan.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

use DomainException;

defined( 'ABSPATH' ) || exit;

/**
 * One Library scan: its scope, where it stands, the ID cursor (the last
 * attachment ID examined) and what it has counted so far. Immutable: every
 * step returns a new job, which the caller stores (ADR 0013).
 */
final class ScanJob {

	/**
	 * Builds a job. Counts are keyed by Effective status value.
	 *
	 * @param string             $id         Random job ID: a stale batch never writes into a newer job.
	 * @param ScanScope          $scope      Which images it analyses.
	 * @param ScanState          $state      Where it stands.
	 * @param int                $cursor     Last attachment ID examined; the next batch starts after it.
	 * @param int                $total      Images in scope when the scan started.
	 * @param int                $examined   Images looked at.
	 * @param int                $analysed   Images analysed.
	 * @param int                $skipped    Images skipped because their Analysis was up to date.
	 * @param int                $failed     Images that could not be processed at all.
	 * @param array<string, int> $counts     Analysed images per Effective status after their Analysis.
	 * @param int                $started_at Unix time the scan started.
	 * @param int                $updated_at Unix time of the last change.
	 * @param int                $in_progress       Attachment being analysed now, or 0: one that is still here after its batch died crashed it (ADR 0006).
	 * @param int                $in_progress_since Unix time its analysis started.
	 */
	public function __construct(
		public readonly string $id,
		public readonly ScanScope $scope,
		public readonly ScanState $state,
		public readonly int $cursor = 0,
		public readonly int $total = 0,
		public readonly int $examined = 0,
		public readonly int $analysed = 0,
		public readonly int $skipped = 0,
		public readonly int $failed = 0,
		public readonly array $counts = array(),
		public readonly int $started_at = 0,
		public readonly int $updated_at = 0,
		public readonly int $in_progress = 0,
		public readonly int $in_progress_since = 0,
	) {}

	/**
	 * A new running scan.
	 *
	 * @param string    $id    Random job ID.
	 * @param ScanScope $scope Which images it analyses.
	 * @param int       $total Images in scope now.
	 * @param int       $now   Unix time.
	 */
	public static function start( string $id, ScanScope $scope, int $total, int $now ): self {
		return new self( $id, $scope, ScanState::Running, 0, max( 0, $total ), started_at: $now, updated_at: $now );
	}

	/**
	 * Whether the scan is running or paused.
	 */
	public function is_active(): bool {
		return ScanState::Running === $this->state || ScanState::Paused === $this->state;
	}

	/**
	 * Percentage examined, 0–100. Images uploaded during the scan may push
	 * the examined count past the total; the percentage never passes 100.
	 */
	public function progress(): int {
		if ( ScanState::Completed === $this->state ) {
			return 100;
		}

		if ( $this->total < 1 ) {
			return 0;
		}

		return min( 100, intdiv( $this->examined * 100, $this->total ) );
	}

	/**
	 * The job after one batch. A paused job keeps its state: a batch that
	 * was already running when the scan was paused still records its work.
	 * No image is in progress any more.
	 *
	 * @param int                $cursor   Last attachment ID examined.
	 * @param int                $examined Images looked at in the batch.
	 * @param int                $analysed Images analysed in the batch.
	 * @param int                $skipped  Images skipped as up to date.
	 * @param int                $failed   Images that could not be processed.
	 * @param array<string, int> $counts   Analysed images per Effective status.
	 * @param bool               $done     Whether no image is left after $cursor.
	 * @param int                $now      Unix time.
	 *
	 * @throws DomainException When the job is not active, or the cursor would go back.
	 */
	public function with_batch( int $cursor, int $examined, int $analysed, int $skipped, int $failed, array $counts, bool $done, int $now ): self {
		if ( ! $this->is_active() ) {
			throw new DomainException( 'Only an active scan records a batch.' );
		}

		if ( $cursor < $this->cursor ) {
			throw new DomainException( 'The cursor never goes back.' );
		}

		$merged = $this->counts;
		foreach ( $counts as $status => $count ) {
			$merged[ $status ] = ( $merged[ $status ] ?? 0 ) + max( 0, $count );
		}

		return new self(
			$this->id,
			$this->scope,
			$done ? ScanState::Completed : $this->state,
			$cursor,
			$this->total,
			$this->examined + max( 0, $examined ),
			$this->analysed + max( 0, $analysed ),
			$this->skipped + max( 0, $skipped ),
			$this->failed + max( 0, $failed ),
			$merged,
			$this->started_at,
			$now,
		);
	}

	/**
	 * The job with an image about to be analysed. If it was already in
	 * progress (a second batch from the same cursor), it keeps its start.
	 *
	 * @param int $attachment_id Attachment ID, after the cursor.
	 * @param int $since         Unix time its analysis started.
	 */
	public function working_on( int $attachment_id, int $since ): self {
		return new self( $this->id, $this->scope, $this->state, $this->cursor, $this->total, $this->examined, $this->analysed, $this->skipped, $this->failed, $this->counts, $this->started_at, $this->updated_at, $attachment_id, $since );
	}

	/**
	 * The job past the image that was in progress when its batch died,
	 * counted as failed; the same job when there is none (ADR 0006).
	 *
	 * @param int $now Unix time.
	 *
	 * @throws DomainException When the job is not active.
	 */
	public function pass_over( int $now ): self {
		return 0 === $this->in_progress ? $this : $this->with_batch( $this->in_progress, 1, 0, 0, 1, array(), false, $now );
	}

	/**
	 * The job paused.
	 *
	 * @param int $now Unix time.
	 *
	 * @throws DomainException When the job is not running.
	 */
	public function pause( int $now ): self {
		return $this->move( ScanState::Running, ScanState::Paused, $now );
	}

	/**
	 * The job running again. A running job whose page was closed resumes
	 * too: it keeps its state and only changes hands (ADR 0013). An image
	 * still in progress crashed the scan, and is passed over.
	 *
	 * @param int $now Unix time.
	 *
	 * @throws DomainException When the job is not active.
	 */
	public function resume( int $now ): self {
		if ( ! $this->is_active() ) {
			throw new DomainException( 'Only an active scan resumes.' );
		}

		return $this->pass_over( $now )->with_state( ScanState::Running, $now );
	}

	/**
	 * The job cancelled. What was analysed stays analysed.
	 *
	 * @param int $now Unix time.
	 *
	 * @throws DomainException When the job is not active.
	 */
	public function cancel( int $now ): self {
		if ( ! $this->is_active() ) {
			throw new DomainException( 'Only an active scan is cancelled.' );
		}

		return $this->with_state( ScanState::Cancelled, $now );
	}

	/**
	 * The job as stored (an option value).
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'                => $this->id,
			'scope'             => $this->scope->value,
			'state'             => $this->state->value,
			'cursor'            => $this->cursor,
			'total'             => $this->total,
			'examined'          => $this->examined,
			'analysed'          => $this->analysed,
			'skipped'           => $this->skipped,
			'failed'            => $this->failed,
			'counts'            => $this->counts,
			'started_at'        => $this->started_at,
			'updated_at'        => $this->updated_at,
			'in_progress'       => $this->in_progress,
			'in_progress_since' => $this->in_progress_since,
		);
	}

	/**
	 * A job from its stored array, or null when the value is not a valid job.
	 * Unknown count keys and negative numbers are dropped.
	 *
	 * @param mixed $data Stored value.
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) || ! is_string( $data['id'] ?? null ) || '' === $data['id'] ) {
			return null;
		}

		$scope = ScanScope::tryFrom( is_string( $data['scope'] ?? null ) ? $data['scope'] : '' );
		$state = ScanState::tryFrom( is_string( $data['state'] ?? null ) ? $data['state'] : '' );
		if ( null === $scope || null === $state ) {
			return null;
		}

		$int = static fn( string $key ): int => isset( $data[ $key ] ) && is_int( $data[ $key ] ) ? max( 0, $data[ $key ] ) : 0;

		$counts = array();
		if ( is_array( $data['counts'] ?? null ) ) {
			foreach ( $data['counts'] as $status => $count ) {
				if ( is_string( $status ) && null !== EffectiveStatus::tryFrom( $status ) && is_int( $count ) && $count > 0 ) {
					$counts[ $status ] = $count;
				}
			}
		}

		// Always after the cursor; anything else is not an image in progress.
		$in_progress = $int( 'in_progress' ) > $int( 'cursor' ) ? $int( 'in_progress' ) : 0;

		return new self(
			$data['id'],
			$scope,
			$state,
			$int( 'cursor' ),
			$int( 'total' ),
			$int( 'examined' ),
			$int( 'analysed' ),
			$int( 'skipped' ),
			$int( 'failed' ),
			$counts,
			$int( 'started_at' ),
			$int( 'updated_at' ),
			$in_progress,
			0 === $in_progress ? 0 : $int( 'in_progress_since' ),
		);
	}

	/**
	 * The job moved from $from to $to.
	 *
	 * @param ScanState $from Required state.
	 * @param ScanState $to   New state.
	 * @param int       $now  Unix time.
	 *
	 * @throws DomainException When the job is not in $from.
	 */
	private function move( ScanState $from, ScanState $to, int $now ): self {
		if ( $from !== $this->state ) {
			throw new DomainException( 'The scan is not in the state this change needs.' );
		}

		return $this->with_state( $to, $now );
	}

	/**
	 * The same job in another state.
	 *
	 * @param ScanState $state New state.
	 * @param int       $now   Unix time.
	 */
	private function with_state( ScanState $state, int $now ): self {
		return new self( $this->id, $this->scope, $state, $this->cursor, $this->total, $this->examined, $this->analysed, $this->skipped, $this->failed, $this->counts, $this->started_at, $now, $this->in_progress, $this->in_progress_since );
	}
}
