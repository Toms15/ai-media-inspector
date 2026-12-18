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
	 * @param UploadReads        $uploads    The files uploaded in this request, filled by the upload hooks.
	 *
	 * @phpstan-param Closure(): Detector $detector
	 */
	public function __construct(
		private readonly AnalysisRepository $repository,
		private readonly Closure $detector,
		private readonly ?SignaturePass $signatures = null,
		public readonly UploadReads $uploads = new UploadReads(),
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
	 * Reads an upload's temporary file before other plugins can change it.
	 * Null when there is nothing to keep: with no AI marker, or when the file
	 * cannot be read, `add_attachment` analyses the uploaded file as usual.
	 *
	 * @param string $path Temporary file.
	 */
	public function read_upload( string $path ): ?UploadRead {
		if ( '' === $path || wp_is_stream( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		try {
			$result = ( $this->detector )()->detect( $path );
		} catch ( Throwable ) {
			return null;
		}

		$hash = $result->has_marker() ? hash_file( AnalysisCodec::HASH_ALGORITHM, $path ) : false;

		return false === $hash ? null : new UploadRead( $result, $hash );
	}

	/**
	 * Analyses an attachment's file now and stores the result, replacing the
	 * previous Analysis but never the Manual choice. An earlier result with
	 * an AI marker outlives a rewrite of its file, unless the new file has a
	 * marker of its own or is a replacement (ADR 0011). The Signature verifier,
	 * when configured, runs on it at once with $verify (Library scan, analyse
	 * again), otherwise in a WP-Cron event after the request (upload, file
	 * replaced), so the upload never waits for it (decision 4 in #1).
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $metadata      Attachment metadata not saved yet (from a filter) that names a better Original file, or null to read the stored one.
	 * @param string|null               $attached      File to read instead of the Original file, such as the attached file being set.
	 * @param bool                      $upload        Whether this is the first Analysis of a new upload, whose attached file is the uploaded file itself.
	 * @param bool                      $verify        Whether to run the Signature verifier now rather than in WP-Cron.
	 * @param bool                      $uploading     Whether an upload hook asks while the file is still being uploaded: an earlier result with a marker then stands.
	 */
	public function analyse( int $attachment_id, ?array $metadata = null, ?string $attached = null, bool $upload = false, bool $verify = false, bool $uploading = false ): Analysis {
		$previous = $this->repository->find( $attachment_id );
		$replaced = $upload ? null : $this->replacement( $attachment_id, $previous, $attached );
		$target   = $this->target( $attachment_id, $metadata, $replaced ?? $attached );
		$new      = $upload || null !== $replaced;
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		if ( null === $target ) {
			$analysis = new Analysis( self::error( self::NO_FILE ), null, null, $now );
			$this->repository->save( $attachment_id, $analysis );
			$this->signatures?->clear( $attachment_id );

			return $analysis;
		}

		$stored_file = self::relative( $target['path'] );
		$processed   = ! $new && ! $target['original']
			&& ( self::is_scaled( $target['path'] ) || ( null !== $previous && $previous->processed_only && $previous->file === $stored_file ) );

		$fingerprint = self::fingerprint( $target['path'] );
		$read        = $new ? $this->uploads->claim( $attachment_id, $target['path'] ) : null;
		if ( null === $fingerprint ) {
			$analysis = new Analysis( self::error( self::NOT_LOCAL ), $stored_file, null, $now, $processed );
		} elseif ( null !== $read ) {
			$analysis = new Analysis( $read->result, $stored_file, $fingerprint, $now, $processed, $read->hash !== $fingerprint->hash );
		} else {
			$earlier  = $new || null !== $metadata ? null : $this->outlives( $previous, $target, $stored_file, $fingerprint );
			$analysis = null === $earlier
				? new Analysis( $this->detect( $target['path'] ), $stored_file, $fingerprint, $now, $processed )
				: $this->after_rewrite( $uploading, $earlier, $target['path'], $fingerprint, $now, $processed );
		}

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
	 * The file that replaces an attachment's one: a path of the attachment
	 * that went through the upload filters in this request, although the
	 * attachment already had an Analysis. Enable Media Replace and
	 * `wp media replace` do that; optimizers do not (ADR 0011).
	 *
	 * @param int           $attachment_id Attachment ID.
	 * @param Analysis|null $previous      Stored Analysis.
	 * @param string|null   $attached      Attached file being set.
	 * @return string|null Its absolute path, or null when there is no sign of a replacement.
	 */
	private function replacement( int $attachment_id, ?Analysis $previous, ?string $attached ): ?string {
		if ( null === $previous ) {
			return null;
		}

		foreach ( array( $attached, get_attached_file( $attachment_id, true ), $previous->file ) as $file ) {
			if ( is_string( $file ) && '' !== $file && $this->uploads->has( self::absolute( $file ) ) ) {
				return self::absolute( $file );
			}
		}

		return null;
	}

	/**
	 * The stored Analysis, when its result may outlive a change of its file:
	 * it has an AI marker and the file about to be read is not the one it
	 * read. Null when the file must simply be analysed: the same bytes, or
	 * the Original file named by the metadata while the file read before was
	 * only a processed version, or is another one still in place (a HEIC
	 * beside its browser-made JPEG).
	 *
	 * @param Analysis|null                       $previous    Stored Analysis.
	 * @param array{path: string, original: bool} $target      File about to be read.
	 * @param string                              $stored_file Its path as stored.
	 * @param FileFingerprint                     $fingerprint What it looks like.
	 */
	private function outlives( ?Analysis $previous, array $target, string $stored_file, FileFingerprint $fingerprint ): ?Analysis {
		if ( null === $previous || ! $previous->result->has_marker() ) {
			return null;
		}

		if ( $target['original'] && $previous->file !== $stored_file && ( $previous->processed_only || self::is_local( $previous ) ) ) {
			return null;
		}

		return $previous->rewritten || $previous->fingerprint?->hash !== $fingerprint->hash ? $previous : null;
	}

	/**
	 * The Analysis of a file changed after $earlier was read, with no sign of
	 * a replacement. During the upload $earlier stands; so it does when the
	 * file is the one already looked at. Otherwise a marker in the new file
	 * wins; without one, $earlier stands for the same path, and becomes
	 * `review` when the attachment points to another file.
	 *
	 * @param bool              $uploading     Whether the file is still being uploaded.
	 * @param Analysis          $earlier       Stored Analysis.
	 * @param string            $path          Absolute path of the file now.
	 * @param FileFingerprint   $fingerprint   What it looks like.
	 * @param DateTimeImmutable $now           Current time.
	 * @param bool              $processed     Whether it is only a processed version.
	 */
	private function after_rewrite( bool $uploading, Analysis $earlier, string $path, FileFingerprint $fingerprint, DateTimeImmutable $now, bool $processed ): Analysis {
		$file = self::relative( $path );
		if ( $uploading || $earlier->fingerprint?->hash === $fingerprint->hash ) {
			return $earlier->kept( $file, $fingerprint, $now, $processed );
		}

		$result = $this->detect( $path );
		if ( $result->has_marker() ) {
			return new Analysis( $result, $file, $fingerprint, $now, $processed );
		}

		// A path too long to keep is unknown: not a sign that the attachment moved.
		return null === $earlier->file || $file === $earlier->file
			? $earlier->kept( $file, $fingerprint, $now, $processed )
			: $earlier->to_review( $file, $fingerprint, $now, $processed );
	}

	/**
	 * What the Detector finds in a file; an `error` when it fails.
	 *
	 * @param string $path Absolute path.
	 */
	private function detect( string $path ): DetectionResult {
		try {
			return ( $this->detector )()->detect( $path );
		} catch ( Throwable ) {
			return self::error( self::FAILED );
		}
	}

	/**
	 * Whether the file an Analysis read is still there.
	 *
	 * @param Analysis $analysis Stored Analysis.
	 */
	private static function is_local( Analysis $analysis ): bool {
		return null !== $analysis->file && null !== self::fingerprint( self::absolute( $analysis->file ), false );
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
	 * Redoes the stored Analysis when its file was replaced or it is stale;
	 * does nothing when none is stored (a new upload is analysed on
	 * `add_attachment`). A file rewritten in place is read again itself, not
	 * the `-scaled` copy that may be being set.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string|null $attached      Attached file being set (from `update_attached_file`).
	 */
	public function recheck( int $attachment_id, ?string $attached = null ): void {
		$analysis = $this->repository->find( $attachment_id );
		if ( null !== $this->replacement( $attachment_id, $analysis, $attached ) ) {
			$this->analyse( $attachment_id, null, $attached );
			return;
		}

		if ( null === $analysis || ! $this->is_stale( $attachment_id, $attached ) ) {
			return;
		}

		$in_place = ! $analysis->processed_only && self::is_local( $analysis );
		$this->analyse( $attachment_id, null, $in_place ? $analysis->file : $attached, uploading: $this->uploads->is_uploading( $attachment_id ) );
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

		if ( null !== $this->replacement( $attachment_id, $analysis, null ) ) {
			$this->analyse( $attachment_id );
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
