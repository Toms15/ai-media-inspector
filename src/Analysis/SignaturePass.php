<?php
/**
 * The Signature verifier pass of one attachment.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Analysis;

use Imprinta\Detection\SignatureVerifier;
use Imprinta\Domain\Analysis;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\SignatureState;
use Imprinta\Storage\AnalysisData;
use Imprinta\Storage\AnalysisRepository;
use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Signature verifier on the file an Analysis read and stores what
 * it says (ADR 0015). After an upload the pass is asked for through a single
 * WP-Cron event, which is only a best-effort trigger: the pass therefore
 * keeps its own state in post meta (pending, running since, done, failed,
 * skipped), and the Library scan picks up a pass left pending or running too
 * long (ADR 0006). A pass that fails changes nothing but its own state: the
 * Signature state stays `not_verified`. A check that crashes PHP twice on the
 * same file and Rules version is tried again only when a person asks.
 */
final class SignaturePass {

	/**
	 * The WP-Cron event that asks for one attachment's pass.
	 */
	public const HOOK = 'imprinta_verify_signature';

	/**
	 * Post meta holding the pass state, as JSON `{"state": ..., "at": ...}`,
	 * with `attempts` and the `subject` they were made on once one started,
	 * and the `reason` when they ran out.
	 */
	public const META = AnalysisRepository::SIGNATURE_PASS;

	public const PENDING = 'pending';
	public const RUNNING = 'running';
	public const DONE    = 'done';
	public const FAILED  = 'failed';
	public const SKIPPED = 'skipped';

	/**
	 * Seconds after which a scan or WP-Cron picks up by itself a pass still
	 * marked running, whose request died or timed out: well past the
	 * verifier's own time limit. OVERLAP_TTL says when it counts as crashed.
	 */
	public const RUNNING_TTL = 300;

	/**
	 * Attempts at most on one file and Analysis when each one crashes: the
	 * first and one retry, since a crash can be transient.
	 */
	public const MAX_ATTEMPTS = 2;

	/**
	 * Seconds during which a running attempt may still be under way when
	 * another request asks for the pass: well past the verifier's own 10 s
	 * limit. Shorter than RUNNING_TTL, so that a scan of all images started
	 * soon after a crash still counts it.
	 */
	public const OVERLAP_TTL = 60;

	/**
	 * Reason of a pass that failed because every attempt crashed.
	 */
	public const CRASHED_TWICE = 'crashed twice';

	/**
	 * Builds the pass.
	 *
	 * @param AnalysisRepository $repository Stored Analyses.
	 * @param Closure            $verifier   The configured verifier, or null when none is, read at run time.
	 * @param Closure            $clock      Current Unix time.
	 *
	 * @phpstan-param Closure(): ?SignatureVerifier $verifier
	 * @phpstan-param Closure(): int $clock
	 */
	public function __construct(
		private readonly AnalysisRepository $repository,
		private readonly Closure $verifier,
		private readonly Closure $clock,
	) {}

	/**
	 * The pass with the verifier configured by `IMPRINTA_C2PATOOL_PATH`.
	 *
	 * @param AnalysisRepository $repository Stored Analyses.
	 */
	public static function create( AnalysisRepository $repository ): self {
		return new self( $repository, static fn(): ?SignatureVerifier => DetectorFactory::signature_verifier(), static fn(): int => time() );
	}

	/**
	 * Whether a Signature verifier is configured.
	 */
	public function available(): bool {
		return null !== ( $this->verifier )();
	}

	/**
	 * Asks for the pass on $analysis in a single WP-Cron event, when a
	 * verifier is configured and the file embeds a manifest store; otherwise
	 * forgets any earlier pass state.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param Analysis $analysis      The Analysis just stored.
	 */
	public function schedule( int $attachment_id, Analysis $analysis ): void {
		if ( $analysis->file_changed ) {
			$this->file_changed( $attachment_id, $analysis );
			return;
		}

		if ( ! self::checkable( $analysis ) || ! $this->available() ) {
			$this->clear( $attachment_id );
			return;
		}

		$attempts = $this->crashes( $attachment_id, $analysis );
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$this->give_up( $attachment_id, $analysis );
			return;
		}

		$this->set( $attachment_id, self::PENDING, $attempts, $analysis );
		// A second request for the same attachment within ten minutes is merged by WordPress: the state is what counts.
		wp_schedule_single_event( ( $this->clock )(), self::HOOK, array( $attachment_id ) );
	}

	/**
	 * Runs the pass now on the file at $path, which $analysis read, and
	 * stores the Signature state unless another Analysis replaced $analysis
	 * meanwhile. After MAX_ATTEMPTS that crashed, the pass fails without
	 * running. Returns the Analysis as stored. With $announce, other plugins
	 * are told of a Signature state stored.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param Analysis $analysis      The stored Analysis to verify.
	 * @param string   $path          Absolute path of the file it read.
	 * @param bool     $announce      False when the caller tells other plugins itself, once for the Analysis and its check.
	 */
	public function verify( int $attachment_id, Analysis $analysis, string $path, bool $announce = true ): Analysis {
		if ( $analysis->file_changed ) {
			$this->file_changed( $attachment_id, $analysis );
			return $analysis;
		}

		$verifier = ( $this->verifier )();
		if ( null === $verifier || ! self::checkable( $analysis ) ) {
			$this->clear( $attachment_id );
			return $analysis;
		}

		$attempts = $this->crashes( $attachment_id, $analysis );
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$this->give_up( $attachment_id, $analysis );
			return $analysis;
		}

		$this->set( $attachment_id, self::RUNNING, $attempts + 1, $analysis );
		$check = $verifier->verify( $path );

		// Another Analysis stored meanwhile has its own pass, whose state stays; this check is about an older file.
		$current = $this->repository->find( $attachment_id );
		if ( null === $current || ! self::same( $current, $analysis ) ) {
			return $current ?? $analysis;
		}

		if ( null === $check ) {
			$this->set( $attachment_id, self::FAILED );
			return $current;
		}

		$verified = new Analysis( $current->result->verified( $check ), $current->file, $current->fingerprint, $current->analysed_at, $current->processed_only );
		$data     = new AnalysisData( $this->repository );
		$earlier  = $announce ? $data->of( $attachment_id ) : null;
		$this->repository->save_signature( $attachment_id, $verified->result );
		$this->set( $attachment_id, self::DONE );
		if ( $announce ) {
			$data->announce( $attachment_id, $earlier );
		}

		return $verified;
	}

	/**
	 * Records that the pass was skipped: the file changed after it was read.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function skip( int $attachment_id ): void {
		$this->set( $attachment_id, self::SKIPPED );
	}

	/**
	 * Forgets the attempts that crashed, because a person asks for the check
	 * again. The pass is left pending, so it is not lost if the Analysis that
	 * follows crashes.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function forget_attempts( int $attachment_id ): void {
		if ( ( $this->state( $attachment_id )['attempts'] ?? 0 ) > 0 ) {
			$this->set( $attachment_id, self::PENDING );
		}
	}

	/**
	 * Forgets the pass state.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function clear( int $attachment_id ): void {
		if ( $attachment_id > 0 ) {
			delete_post_meta( $attachment_id, self::META );
		}
	}

	/**
	 * Whether the pass still has to run: pending, or running for longer than
	 * RUNNING_TTL. Never when no verifier is configured.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function needs_run( int $attachment_id ): bool {
		$state = $this->state( $attachment_id );
		if ( null === $state || ! $this->available() ) {
			return false;
		}

		return self::PENDING === $state['state']
			|| ( self::RUNNING === $state['state'] && ( $this->clock )() - $state['at'] > self::RUNNING_TTL );
	}

	/**
	 * Whether the pass was given up because every attempt crashed.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function crashed_twice( int $attachment_id ): bool {
		$state = self::read( $attachment_id );

		return null !== $state && self::FAILED === $state['state'] && self::CRASHED_TWICE === $state['reason'];
	}

	/**
	 * The stored pass state and when it was set, or null when none is.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{state: string, at: int, attempts: int, subject: string|null, reason: string|null}|null
	 */
	public function state( int $attachment_id ): ?array {
		return self::read( $attachment_id );
	}

	/**
	 * Reads the pass state. One stored before attempts were counted has one
	 * attempt while running, otherwise none, and no subject.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{state: string, at: int, attempts: int, subject: string|null, reason: string|null}|null
	 */
	private static function read( int $attachment_id ): ?array {
		$value = get_post_meta( $attachment_id, self::META, true );
		$data  = is_string( $value ) ? json_decode( $value, true, 2 ) : null;
		$known = array( self::PENDING, self::RUNNING, self::DONE, self::FAILED, self::SKIPPED );
		if ( ! is_array( $data ) || ! in_array( $data['state'] ?? null, $known, true ) || ! is_int( $data['at'] ?? null ) ) {
			return null;
		}

		return array(
			'state'    => $data['state'],
			'at'       => $data['at'],
			'attempts' => is_int( $data['attempts'] ?? null ) ? max( 0, $data['attempts'] ) : ( self::RUNNING === $data['state'] ? 1 : 0 ),
			'subject'  => is_string( $data['subject'] ?? null ) ? $data['subject'] : null,
			'reason'   => is_string( $data['reason'] ?? null ) ? $data['reason'] : null,
		);
	}

	/**
	 * Attempts on $analysis that crashed: they started and never ended. One
	 * that ended, whatever it said, one that may still be under way in
	 * another request, and those on another file or Rules version do not
	 * count.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param Analysis $analysis      Analysis about to be verified.
	 */
	private function crashes( int $attachment_id, Analysis $analysis ): int {
		$state = $this->state( $attachment_id );
		if ( null === $state || ( null !== $state['subject'] && self::subject( $analysis ) !== $state['subject'] ) ) {
			return 0;
		}

		if ( self::RUNNING === $state['state'] && ( $this->clock )() - $state['at'] <= self::OVERLAP_TTL ) {
			return max( 0, $state['attempts'] - 1 );
		}

		$open = in_array( $state['state'], array( self::PENDING, self::RUNNING ), true ) || self::CRASHED_TWICE === $state['reason'];

		return $open ? $state['attempts'] : 0;
	}

	/**
	 * What attempts are counted on: the file's content and the Rules version
	 * it was read with. Not the time of the Analysis, since the scan that
	 * retries a pass first analyses the image again.
	 *
	 * @param Analysis $analysis Analysis.
	 */
	private static function subject( Analysis $analysis ): string {
		return ( $analysis->fingerprint->hash ?? '' ) . '|' . ( $analysis->result->rules_version ?? '' );
	}

	/**
	 * Fails the pass because every attempt crashed.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param Analysis $analysis      Analysis left unverified.
	 */
	private function give_up( int $attachment_id, Analysis $analysis ): void {
		$this->set( $attachment_id, self::FAILED, self::MAX_ATTEMPTS, $analysis, self::CRASHED_TWICE );
	}

	/**
	 * Stores the pass state with the current time.
	 *
	 * @param int           $attachment_id Attachment ID.
	 * @param string        $state         One of the state constants.
	 * @param int           $attempts      Attempts started and not ended.
	 * @param Analysis|null $analysis      What they were made on; needed with $attempts.
	 * @param string|null   $reason        Why the pass failed, when it is worth telling.
	 */
	private function set( int $attachment_id, string $state, int $attempts = 0, ?Analysis $analysis = null, ?string $reason = null ): void {
		if ( $attachment_id < 1 ) {
			return;
		}

		update_post_meta(
			$attachment_id,
			self::META,
			(string) wp_json_encode(
				array(
					'state' => $state,
					'at'    => ( $this->clock )(),
				)
				+ ( $attempts > 0 && null !== $analysis ? array(
					'attempts' => $attempts,
					'subject'  => self::subject( $analysis ),
				) : array() )
				+ ( null === $reason ? array() : array( 'reason' => $reason ) )
			)
		);
	}

	/**
	 * Settles the pass of an Analysis whose file was changed after it was
	 * first read: the manifest is gone, or no longer matches the pixels, so a
	 * check now would judge the plugin that changed the file and could call a
	 * good signature `invalid`. The Signature state stays what it was: the one
	 * checked before the change, or `not_verified`, with the pass skipped.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param Analysis $analysis      Analysis of the changed file.
	 */
	private function file_changed( int $attachment_id, Analysis $analysis ): void {
		if ( ! self::checkable( $analysis ) || ! $this->available() ) {
			$this->clear( $attachment_id );
		} elseif ( SignatureState::NotVerified === $analysis->result->signature_state ) {
			$this->skip( $attachment_id );
		}
	}

	/**
	 * Whether the verifier has something to check: a local file that was
	 * read and still can be, with an embedded manifest store.
	 *
	 * @param Analysis $analysis Analysis.
	 */
	private static function checkable( Analysis $analysis ): bool {
		return null === $analysis->held && C2paPresence::Embedded === $analysis->result->c2pa_presence && null !== $analysis->fingerprint && null !== $analysis->file;
	}

	/**
	 * Whether two Analyses are the same run on the same file.
	 *
	 * @param Analysis $a One Analysis.
	 * @param Analysis $b The other.
	 */
	private static function same( Analysis $a, Analysis $b ): bool {
		return $a->analysed_at->getTimestamp() === $b->analysed_at->getTimestamp()
			&& $a->file === $b->file
			&& $a->fingerprint?->hash === $b->fingerprint?->hash;
	}
}
