<?php
/**
 * Runs and stores the Analysis of one attachment.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Detection\Detector;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\StaleAnalysis;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the file to read (the Original file when WordPress knows it), reads
 * it only when it is a local file, and stores the result. Never writes to
 * the file, never downloads it, never throws (ADR 0004, ADR 0011).
 */
final class Analyzer {

	/**
	 * Error of an Analysis whose file is not a readable local file.
	 */
	public const NOT_LOCAL = 'The file is not readable on this server; it may be kept on remote storage. It was not downloaded, so it was not analysed.';

	/**
	 * Error of an Analysis of an attachment that has no file at all.
	 */
	public const NO_FILE = 'The attachment has no file.';

	/**
	 * Error of an Analysis whose Detector failed.
	 */
	public const FAILED = 'The analysis failed unexpectedly.';

	/**
	 * Builds the analyzer.
	 *
	 * @param AnalysisRepository $repository Where Analyses are stored.
	 * @param Closure            $detector   Builds the Detector for each Analysis, so filters apply at run time.
	 * @param SignaturePass|null $signatures The Signature verifier pass, or null for none.
	 *
	 * @phpstan-param Closure(): Detector $detector
	 */
	public function __construct(
		private readonly AnalysisRepository $repository,
		private readonly Closure $detector,
		private readonly ?SignaturePass $signatures = null,
	) {}

	/**
	 * The analyzer with the PHP detector and, when `c2patool` is configured,
	 * its Signature verifier pass.
	 */
	public static function create(): self {
		$repository = new AnalysisRepository();

		return new self( $repository, static fn(): Detector => DetectorFactory::php_detector(), SignaturePass::create( $repository ) );
	}

	/**
	 * Analyses an attachment's file now and stores the result, replacing the
	 * previous Analysis but never the Manual choice. The Signature verifier,
	 * when configured, runs on it at once with $verify (Library scan, analyse
	 * again), otherwise in a WP-Cron event after the request (upload, file
	 * replaced), so the upload never waits for it (decision 4 in #1).
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $metadata      Attachment metadata not saved yet (from a filter), or null to read the stored one.
	 * @param string|null               $attached      Attached file being set (from `update_attached_file`), read instead of the Original file.
	 * @param bool                      $upload        Whether this is the first Analysis of a new upload, whose attached file is the uploaded file itself.
	 * @param bool                      $verify        Whether to run the Signature verifier now rather than in WP-Cron.
	 */
	public function analyse( int $attachment_id, ?array $metadata = null, ?string $attached = null, bool $upload = false, bool $verify = false ): Analysis {
		$target   = $this->target( $attachment_id, $metadata, $attached );
		$previous = $this->repository->find( $attachment_id );
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		if ( null === $target ) {
			$analysis = new Analysis( self::error( self::NO_FILE ), null, null, $now );
			$this->repository->save( $attachment_id, $analysis );
			$this->signatures?->clear( $attachment_id );

			return $analysis;
		}

		$stored_file = self::relative( $target['path'] );
		$processed   = ! $upload && ! $target['original']
			&& ( self::is_scaled( $target['path'] ) || ( null !== $previous && $previous->processed_only && $previous->file === $stored_file ) );

		$fingerprint = self::fingerprint( $target['path'] );
		if ( null === $fingerprint ) {
			$result = self::error( self::NOT_LOCAL );
		} else {
			try {
				$result = ( $this->detector )()->detect( $target['path'] );
			} catch ( Throwable ) {
				$result = self::error( self::FAILED );
			}
		}

		$analysis = new Analysis( $result, $stored_file, $fingerprint, $now, $processed );
		$this->repository->save( $attachment_id, $analysis );

		if ( null === $this->signatures ) {
			return $analysis;
		}

		if ( $verify ) {
			return $this->signatures->verify( $attachment_id, $analysis, $target['path'] );
		}

		$this->signatures->schedule( $attachment_id, $analysis );

		return $analysis;
	}

	/**
	 * The WP-Cron side of the Signature verifier pass: verifies the stored
	 * Analysis unless its file changed meanwhile, in which case the pass is
	 * skipped and the stale Analysis is redone later with a pass of its own.
	 * Does nothing unless the pass is still pending (or died while running):
	 * a scan may already have run it inline.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function verify_signature( int $attachment_id ): void {
		if ( null === $this->signatures || ! $this->signatures->needs_run( $attachment_id ) ) {
			return;
		}

		$analysis = $this->repository->find( $attachment_id );
		if ( null === $analysis || null === $analysis->file ) {
			$this->signatures->clear( $attachment_id );
			return;
		}

		if ( $this->is_stale( $attachment_id ) ) {
			$this->signatures->skip( $attachment_id );
			return;
		}

		$this->signatures->verify( $attachment_id, $analysis, self::absolute( $analysis->file ) );
	}

	/**
	 * Whether the Signature verifier pass was asked for and has not run: the
	 * Library scan picks such an attachment up (ADR 0006).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function signature_pending( int $attachment_id ): bool {
		return $this->signatures?->needs_run( $attachment_id ) ?? false;
	}

	/**
	 * Whether the stored Analysis must be redone: the file it read changed
	 * or is gone (size and mtime after `clearstatcache()`, decision 3 in
	 * #1), or it read a processed version and the Original file is now known.
	 * The detector version never makes it stale. False when none is stored.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string|null $attached      Attached file being set: unknown path only when the stored one is too, and never a stand-in for it.
	 */
	public function is_stale( int $attachment_id, ?string $attached = null ): bool {
		$analysis = $this->repository->find( $attachment_id );
		if ( null === $analysis ) {
			return false;
		}

		// With no stored path, look at the Original file, not at a `-scaled` copy being set.
		$target = $this->target( $attachment_id, null, null === $analysis->file ? null : $attached );
		$path   = null === $analysis->file ? $target['path'] ?? null : self::absolute( $analysis->file );

		if ( $analysis->processed_only && null !== $target && $target['original'] && $target['path'] !== $path ) {
			return true;
		}

		if ( null === $path || null === $analysis->fingerprint ) {
			// Nothing was read: stale once there is a local file to read.
			return null !== $path && null !== self::fingerprint( $path, false );
		}

		$now = self::fingerprint( $path, false );

		return null === $now || StaleAnalysis::is_stale( $analysis->fingerprint, $now->size, $now->mtime );
	}

	/**
	 * Redoes the stored Analysis when it is stale; does nothing when none is
	 * stored (a new upload is analysed on `add_attachment`).
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string|null $attached      Attached file being set (from `update_attached_file`).
	 */
	public function recheck( int $attachment_id, ?string $attached = null ): void {
		if ( $this->is_stale( $attachment_id, $attached ) ) {
			$this->analyse( $attachment_id, null, $attached );
		}
	}

	/**
	 * Re-analyses when the new attachment metadata names an Original file
	 * other than the one the stored Analysis read, and only when that file
	 * is better: the browser-made original (`source_image`) arrived, or a
	 * provisional Analysis can now read `original_image` (decision 12 in
	 * #1). Otherwise a quick recheck of the file the Analysis read, so
	 * regenerated metadata without `source_image` (thumbnail regeneration
	 * of a HEIC-derived image) never swaps the HEIC's Analysis for one of
	 * the browser-made JPEG (ADR 0011).
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      Metadata about to be saved.
	 */
	public function metadata_changed( int $attachment_id, array $metadata ): void {
		$analysis = $this->repository->find( $attachment_id );
		if ( null === $analysis ) {
			return;
		}

		$target = $this->target( $attachment_id, $metadata, null );
		$read   = null === $analysis->file ? null : self::absolute( $analysis->file );
		$newer  = null !== $target && $target['original'] && $target['path'] !== $read
			&& ( $analysis->processed_only || self::has_name( $metadata, 'source_image' ) );

		if ( $newer ) {
			$this->analyse( $attachment_id, $metadata );
			return;
		}

		$this->recheck( $attachment_id );
	}

	/**
	 * Marks provisional an upload from the block editor's upload queue
	 * whose Analysis found no marker: the file may be a browser-made JPEG
	 * of a HEIC, named like any other upload, and only `/finalize` tells.
	 * A HEIC-derived upload (`convert_format` sent) waits for `source_image`
	 * itself, since `/finalize` also runs when the HEIC sideload failed.
	 * An upload with a marker stays final (ADR 0011).
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $converted     Whether the request sent `convert_format`.
	 */
	public function queue_upload( int $attachment_id, bool $converted = false ): void {
		if ( Status::NoMarker === $this->repository->find( $attachment_id )?->result->status ) {
			$this->repository->mark_processed_only( $attachment_id );
			$this->repository->set_awaits_source_image( $attachment_id, $converted );
		}
	}

	/**
	 * Settles a provisional Analysis once `/finalize` has run: with no
	 * `source_image` there was no HEIC original, so the browser did not make
	 * the file read and its result becomes final. With `source_image` the
	 * metadata filter has already analysed the original. An Analysis of a
	 * `-scaled` copy stays provisional: it still lacks the Original file.
	 * So does one of a HEIC-derived upload without `source_image`: the HEIC
	 * sideload failed, and the file read is the browser-made JPEG.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function finalized( int $attachment_id ): void {
		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		if ( is_array( $metadata ) && self::has_name( $metadata, 'source_image' ) ) {
			$this->repository->set_awaits_source_image( $attachment_id, false );
			return;
		}

		$analysis = $this->repository->find( $attachment_id );
		if (
			null === $analysis
			|| ! $analysis->processed_only
			|| null === $analysis->file
			|| self::is_scaled( $analysis->file )
			|| $this->repository->awaits_source_image( $attachment_id )
		) {
			return;
		}

		$this->repository->mark_final( $attachment_id );
	}

	/**
	 * The file to read: the browser-made original (`source_image`), else the
	 * Original file (`wp_get_original_image_path()`), else the attached file.
	 * With $attached, that file. Null when the attachment has no file.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $metadata      Unsaved metadata, or null for the stored one.
	 * @param string|null               $attached      Attached file being set.
	 * @return array{path: string, original: bool}|null The path, and whether metadata named it as the Original file.
	 */
	private function target( int $attachment_id, ?array $metadata, ?string $attached ): ?array {
		if ( null !== $attached && '' !== $attached ) {
			return array(
				'path'     => self::absolute( $attached ),
				'original' => false,
			);
		}

		$file = get_attached_file( $attachment_id, true );
		if ( ! is_string( $file ) || '' === $file ) {
			return null;
		}

		$stored   = wp_get_attachment_metadata( $attachment_id, true );
		$metadata = $metadata ?? ( is_array( $stored ) ? $stored : array() );

		foreach ( array( 'source_image', 'original_image' ) as $key ) {
			if ( self::has_name( $metadata, $key ) ) {
				// Only the file name counts: metadata never points outside the attachment's directory.
				return array(
					'path'     => path_join( dirname( $file ), wp_basename( (string) $metadata[ $key ] ) ),
					'original' => true,
				);
			}
		}

		$original = wp_get_original_image_path( $attachment_id, true );

		return array(
			'path'     => is_string( $original ) && '' !== $original ? $original : $file,
			'original' => false,
		);
	}

	/**
	 * Whether $metadata holds a non-empty file name under $key.
	 *
	 * @param array<string, mixed> $metadata Attachment metadata.
	 * @param string               $key      Metadata key.
	 */
	private static function has_name( array $metadata, string $key ): bool {
		return isset( $metadata[ $key ] ) && is_string( $metadata[ $key ] ) && '' !== wp_basename( $metadata[ $key ] );
	}

	/**
	 * Size, mtime and (with $hash) content hash of a local file, or null when
	 * the path is a stream wrapper (remote storage) or not a readable file.
	 *
	 * @param string $path Absolute path.
	 * @param bool   $hash Whether to hash the content; the quick check does not.
	 */
	private static function fingerprint( string $path, bool $hash = true ): ?FileFingerprint {
		if ( wp_is_stream( $path ) ) {
			return null;
		}

		clearstatcache( true, $path );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$size  = filesize( $path );
		$mtime = filemtime( $path );
		$sum   = $hash ? hash_file( AnalysisCodec::HASH_ALGORITHM, $path ) : str_repeat( '0', 64 );
		if ( false === $size || false === $mtime || false === $sum ) {
			return null;
		}

		return new FileFingerprint( $size, $mtime, $sum );
	}

	/**
	 * Whether a file name is WordPress's scaled-down `-scaled` version.
	 *
	 * @param string $path File path.
	 */
	private static function is_scaled( string $path ): bool {
		return 1 === preg_match( '/-scaled\.[a-z0-9]+$/iD', wp_basename( $path ) );
	}

	/**
	 * A path relative to the uploads directory when inside it, as WordPress
	 * stores `_wp_attached_file`; any other path unchanged.
	 *
	 * @param string $path Absolute path.
	 */
	private static function relative( string $path ): string {
		$base = trailingslashit( wp_get_upload_dir()['basedir'] );

		return str_starts_with( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
	}

	/**
	 * An absolute path from a stored one (relative to the uploads directory).
	 *
	 * @param string $path Stored or absolute path.
	 */
	private static function absolute( string $path ): string {
		if ( path_is_absolute( $path ) || wp_is_stream( $path ) ) {
			return $path;
		}

		return path_join( wp_get_upload_dir()['basedir'], $path );
	}

	/**
	 * An `error` Detection result.
	 *
	 * @param string $message Why.
	 */
	private static function error( string $message ): DetectionResult {
		return new DetectionResult( Status::Error, array(), null, null, C2paPresence::None, SignatureState::Unsigned, VERSION, $message, true, null, PhpDetector::RULES_VERSION );
	}
}
