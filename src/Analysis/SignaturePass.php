<?php
/**
 * The Signature verifier pass of one attachment.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Detection\SignatureVerifier;
use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Storage\AnalysisRepository;
use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Signature verifier on the file an Analysis read and stores what
 * it says (ADR 0015). After an upload the pass is asked for through a single
 * WP-Cron event, which is only a best-effort trigger: the pass therefore
 * keeps its own state in post meta (pending, running since, done, failed,
 * skipped), and the Library scan picks up a pass left pending or running too
 * long (ADR 0006). A pass that fails changes nothing but its own state: the
 * Signature state stays `not_verified`.
 */
final class SignaturePass {

	/**
	 * The WP-Cron event that asks for one attachment's pass.
	 */
	public const HOOK = 'aimi_verify_signature';

	/**
	 * Post meta holding the pass state, as JSON `{"state": ..., "at": ...}`.
	 */
	public const META = AnalysisRepository::SIGNATURE_PASS;

	public const PENDING = 'pending';
	public const RUNNING = 'running';
	public const DONE    = 'done';
	public const FAILED  = 'failed';
	public const SKIPPED = 'skipped';

	/**
	 * Seconds after which a pass still marked running is taken as dead (the
	 * request died or timed out) and may be run again: well past the
	 * verifier's own time limit.
	 */
	public const RUNNING_TTL = 300;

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
	 * The pass with the verifier configured by `AIMI_C2PATOOL_PATH`.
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

		$this->set( $attachment_id, self::PENDING );
		// A second request for the same attachment within ten minutes is merged by WordPress: the state is what counts.
		wp_schedule_single_event( ( $this->clock )(), self::HOOK, array( $attachment_id ) );
	}

	/**
	 * Runs the pass now on the file at $path, which $analysis read, and
	 * stores the Signature state unless another Analysis replaced $analysis
	 * meanwhile. Returns the Analysis as stored.
	 *
	 * @param int      $attachment_id Attachment ID.
	 * @param Analysis $analysis      The stored Analysis to verify.
	 * @param string   $path          Absolute path of the file it read.
	 */
	public function verify( int $attachment_id, Analysis $analysis, string $path ): Analysis {
		if ( $analysis->file_changed ) {
			$this->file_changed( $attachment_id, $analysis );
			return $analysis;
		}

		$verifier = ( $this->verifier )();
		if ( null === $verifier || ! self::checkable( $analysis ) ) {
			$this->clear( $attachment_id );
			return $analysis;
		}

		$this->set( $attachment_id, self::RUNNING );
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
		$this->repository->save_signature( $attachment_id, $verified->result );
		$this->set( $attachment_id, self::DONE );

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
	 * The stored pass state and when it was set, or null when none is.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{state: string, at: int}|null
	 */
	public function state( int $attachment_id ): ?array {
		$value = get_post_meta( $attachment_id, self::META, true );
		$data  = is_string( $value ) ? json_decode( $value, true, 2 ) : null;
		$known = array( self::PENDING, self::RUNNING, self::DONE, self::FAILED, self::SKIPPED );
		if ( ! is_array( $data ) || ! in_array( $data['state'] ?? null, $known, true ) || ! is_int( $data['at'] ?? null ) ) {
			return null;
		}

		return array(
			'state' => $data['state'],
			'at'    => $data['at'],
		);
	}

	/**
	 * Stores the pass state with the current time.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $state         One of the state constants.
	 */
	private function set( int $attachment_id, string $state ): void {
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
