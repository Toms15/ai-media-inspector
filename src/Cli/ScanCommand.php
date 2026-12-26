<?php
/**
 * `wp imprinta scan`.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Cli;

use Imprinta\Admin\ScanPage;
use Imprinta\Admin\Wording;
use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\ScanJob;
use Imprinta\Domain\ScanScope;
use Imprinta\Domain\ScanState;
use Imprinta\Scan\LibraryScanner;
use Imprinta\Scan\ScanConflict;
use Imprinta\Storage\AnalysisRepository;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Library scan from WP-CLI through the same service as the admin
 * page, under its own lock token (ADR 0013).
 */
final class ScanCommand {

	/**
	 * Builds the command.
	 *
	 * @param LibraryScanner     $scanner    The Library scan service.
	 * @param AnalysisRepository $repository Stored Analyses, for the dry run.
	 * @param Output             $output     Where it writes.
	 * @param int                $batch      Images per batch (1 to LibraryScanner::MAX_BATCH).
	 */
	public function __construct(
		private readonly LibraryScanner $scanner,
		private readonly AnalysisRepository $repository,
		private readonly Output $output,
		private readonly int $batch = LibraryScanner::MAX_BATCH,
	) {}

	/**
	 * Analyses the images of the Media Library, as Media > AI analysis does.
	 *
	 * "No marker found" never means "not AI": only a person can declare that.
	 * A Manual choice is never changed by a scan.
	 *
	 * ## OPTIONS
	 *
	 * [--scope=<scope>]
	 * : Which images to analyse.
	 * ---
	 * default: pending
	 * options:
	 *   - pending
	 *   - errors
	 *   - earlier-rules
	 *   - all
	 * ---
	 *
	 * [--ids=<ids>]
	 * : Only these image attachments, as a comma-separated list of IDs. Runs once, outside the page's scan; --scope still applies.
	 *
	 * [--dry-run]
	 * : List the images that would be analysed. Analyses and saves nothing, and takes no lock.
	 *
	 * ## EXAMPLES
	 *
	 *     wp imprinta scan
	 *     wp imprinta scan --scope=all
	 *     wp imprinta scan --scope=earlier-rules --dry-run
	 *     wp imprinta scan --ids=12,15 --scope=all
	 *     wp imprinta scan --dry-run --url=https://example.com/site-2/
	 *
	 * @param string[]             $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Options.
	 *
	 * @phpstan-param list<string> $args
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$code = $this->run( $assoc_args );
		if ( 0 !== $code ) {
			$this->output->halt( $code );
		}
	}

	/**
	 * Runs the command; returns the exit code.
	 *
	 * @param array<string, mixed> $assoc_args Options.
	 */
	private function run( array $assoc_args ): int {
		$raw   = $assoc_args['scope'] ?? ScanScope::Pending->value;
		$scope = is_string( $raw ) ? ScanScope::tryFrom( $raw ) : null;
		if ( null === $scope ) {
			$this->output->error( __( 'Unknown --scope. Use pending, errors, earlier-rules or all.', 'imprinta-ai-image-provenance' ) );

			return 1;
		}

		$ids = null;
		if ( array_key_exists( 'ids', $assoc_args ) ) {
			$ids = $this->ids( $assoc_args['ids'] );
			if ( null === $ids ) {
				return 1;
			}
		}

		if ( self::flag( $assoc_args['dry-run'] ?? false ) ) {
			return $this->dry_run( $scope, $ids );
		}

		$token = LibraryScanner::token();

		try {
			$job = null === $ids ? $this->scan( $scope, $token ) : $this->scanner->run_ids( $ids, $scope, $token, $this->ticker(), $this->batch );
		} catch ( ScanConflict $conflict ) {
			$this->output->progress_finish();
			$this->output->error( self::conflict( $conflict->reason ) );

			return 1;
		} catch ( Throwable $error ) {
			$this->output->progress_finish();
			$this->output->error(
				sprintf(
					/* translators: %s: error message. */
					__( 'The scan stopped: %s', 'imprinta-ai-image-provenance' ),
					self::printable( $error->getMessage() )
				)
			);
			if ( null === $ids && ScanState::Paused === $this->scanner->current()?->state ) {
				$this->output->line( __( 'The scan is paused: resume it in Media > AI analysis.', 'imprinta-ai-image-provenance' ) );
			}

			return 1;
		} finally {
			// Every exit path, an error included, leaves the lock free.
			$this->scanner->release( $token );
		}

		$this->output->progress_finish();

		return $this->report( $job );
	}

	/**
	 * Runs the stored job to its end: the scan the page shows, so the page
	 * sees its progress and can cancel it.
	 *
	 * @param ScanScope $scope Scope.
	 * @param string    $token Holder token.
	 *
	 * @throws ScanConflict When a scan is active, or another holder has the lock.
	 * @throws Throwable When a batch fails; the job is paused first when possible.
	 */
	private function scan( ScanScope $scope, string $token ): ScanJob {
		$job = $this->scanner->start( $scope, $token );
		$this->output->progress_start( self::label( $scope ), $job->total );

		try {
			while ( ScanState::Running === $job->state ) {
				$before = $job->examined;
				$job    = $this->scanner->run_batch( $token, $this->batch );
				$this->output->progress_tick( $job->examined - $before );
				$this->output->between_batches();
			}
		} catch ( ScanConflict $conflict ) {
			// Cancelled on the page between two batches: report it with its counts.
			$current = $this->scanner->current();
			if ( ScanConflict::STATE === $conflict->reason && null !== $current && $current->id === $job->id && ScanState::Cancelled === $current->state ) {
				return $current;
			}
			$this->pause_quietly( $token );
			throw $conflict;
		} catch ( Throwable $error ) {
			$this->pause_quietly( $token );
			throw $error;
		}

		return $job;
	}

	/**
	 * Pauses the job after a failure, so the page can resume it.
	 *
	 * @param string $token Holder token.
	 */
	private function pause_quietly( string $token ): void {
		try {
			$this->scanner->pause( $token );
		} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Cancelled or taken over meanwhile: nothing to pause.
		}
	}

	/**
	 * A progress callback for a one-off run.
	 *
	 * @return callable(ScanJob): void
	 */
	private function ticker(): callable {
		$started = false;
		$done    = 0;

		return function ( ScanJob $job ) use ( &$started, &$done ): void {
			if ( ! $started ) {
				$started = true;
				$this->output->progress_start( self::label( $job->scope ), $job->total );
			}
			$this->output->progress_tick( $job->examined - $done );
			$this->output->between_batches();
			$done = $job->examined;
		};
	}

	/**
	 * Prints the final report; returns the exit code.
	 *
	 * @param ScanJob $job Job as it ended.
	 */
	private function report( ScanJob $job ): int {
		foreach ( EffectiveStatus::cases() as $status ) {
			$count = $job->counts[ $status->value ] ?? 0;
			if ( $count > 0 ) {
				$this->output->line( sprintf( '%s: %s', Wording::effective( $status ), number_format_i18n( $count ) ) );
			}
		}

		if ( ( $job->counts[ EffectiveStatus::NoMarker->value ] ?? 0 ) > 0 ) {
			$this->output->line( __( 'No marker found does not prove an image is not AI-generated. Declare it in the Media Library if you know it is.', 'imprinta-ai-image-provenance' ) );
		}

		$line = ScanPage::progress_line( $job );
		if ( ScanState::Completed === $job->state ) {
			$this->output->success( $line );

			return 0;
		}

		// Cancelled from the page, or no longer running for another reason.
		$this->output->error( $line );

		return 1;
	}

	/**
	 * Lists what a scan would analyse.
	 *
	 * @param ScanScope  $scope Scope.
	 * @param int[]|null $ids   Only these IDs, or the whole library.
	 *
	 * @phpstan-param list<int>|null $ids
	 */
	private function dry_run( ScanScope $scope, ?array $ids ): int {
		if ( true === $this->scanner->current()?->is_active() || $this->scanner->held_by_other( null ) ) {
			$this->output->warning( __( 'A scan is in progress: a real run would be refused until it ends or is cancelled.', 'imprinta-ai-image-provenance' ) );
		}

		$rows = array();
		foreach ( $this->scanner->planned( $scope, $ids ) as $id ) {
			$rows[] = array(
				'ID'     => $id,
				'file'   => self::printable( wp_basename( (string) get_attached_file( $id ) ) ),
				'status' => Wording::effective( $this->repository->effective_status( $id ) ),
			);
		}

		if ( array() !== $rows ) {
			$this->output->table( $rows, array( 'ID', 'file', 'status' ) );
		}

		$this->output->success(
			sprintf(
				/* translators: %s: number of images. */
				_n( 'Dry run: %s image would be analysed. Nothing was analysed or saved.', 'Dry run: %s images would be analysed. Nothing was analysed or saved.', count( $rows ), 'imprinta-ai-image-provenance' ),
				number_format_i18n( count( $rows ) )
			)
		);

		return 0;
	}

	/**
	 * The IDs of `--ids`, every one an image attachment of this site, or null
	 * after an error.
	 *
	 * @param mixed $raw Option value.
	 * @return list<int>|null
	 */
	private function ids( mixed $raw ): ?array {
		$ids = array();
		foreach ( explode( ',', is_string( $raw ) ? $raw : '' ) as $part ) {
			$part = trim( $part );
			if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}$/', $part ) || (string) (int) $part !== $part ) {
				$this->output->error(
					sprintf(
						/* translators: %s: the value given. */
						__( 'Invalid ID "%s": --ids takes a comma-separated list of positive integers.', 'imprinta-ai-image-provenance' ),
						mb_substr( $part, 0, 20 )
					)
				);

				return null;
			}
			$ids[] = (int) $part;
		}

		$ids     = array_values( array_unique( $ids ) );
		$missing = array_values( array_diff( $ids, $this->scanner->ids_in( ScanScope::All, $ids ) ) );
		if ( array() !== $missing ) {
			$this->output->error(
				sprintf(
					/* translators: %s: comma-separated IDs. */
					__( 'Not image attachments on this site: %s.', 'imprinta-ai-image-provenance' ),
					implode( ', ', array_slice( $missing, 0, 20 ) ) . ( count( $missing ) > 20 ? ', …' : '' )
				)
			);

			return null;
		}

		return $ids;
	}

	/**
	 * $text without control characters (C0, DEL, C1), each replaced by `?`:
	 * file names and error messages are untrusted and must not send escape
	 * sequences to the terminal.
	 *
	 * @param string $text Untrusted text.
	 */
	private static function printable( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F\x{80}-\x{9F}]/u', '?', mb_scrub( $text, 'UTF-8' ) );
	}

	/**
	 * Whether a flag option is on.
	 *
	 * @param mixed $value Option value.
	 */
	private static function flag( mixed $value ): bool {
		return true === $value || ( is_string( $value ) && ! in_array( strtolower( $value ), array( '', '0', 'false', 'no' ), true ) );
	}

	/**
	 * The progress bar's label.
	 *
	 * @param ScanScope $scope Scope.
	 */
	private static function label( ScanScope $scope ): string {
		return sprintf(
			/* translators: %s: which images (the scope). */
			__( 'Analysing: %s', 'imprinta-ai-image-provenance' ),
			Wording::scan_scope( $scope )
		);
	}

	/**
	 * Why the scan was refused.
	 *
	 * @param string $reason ScanConflict reason.
	 */
	private static function conflict( string $reason ): string {
		return match ( $reason ) {
			ScanConflict::ACTIVE => __( 'A scan is already in progress (running or paused). Resume or cancel it in Media > AI analysis first.', 'imprinta-ai-image-provenance' ),
			ScanConflict::LOCKED => __( 'The scan is being run from another window or by WP-CLI. Wait for it, or cancel it.', 'imprinta-ai-image-provenance' ),
			default              => __( 'The scan is not in a state that allows this. Check Media > AI analysis.', 'imprinta-ai-image-provenance' ),
		};
	}
}
