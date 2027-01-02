<?php
/**
 * Runs and stores the Analysis of one attachment.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Analysis;

use Imprinta\Detection\Detector;
use Imprinta\Detection\PhpDetector;
use Imprinta\Domain\Analysis;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\FileRelation;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\StaleAnalysis;
use Imprinta\Domain\StandingResult;
use Imprinta\Domain\Status;
use Imprinta\Domain\WriteRecord;
use Imprinta\Storage\AnalysisData;
use Imprinta\Storage\AnalysisRepository;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

use const Imprinta\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the file to read (the Original file when WordPress knows it), reads
 * it only when it is a local file, and stores the result. Never writes to
 * the file, never downloads it, never throws (ADR 0004, ADR 0011).
 *
 * @phpstan-import-type Data from AnalysisData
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
	 * Null when there is nothing to keep: with neither an AI marker nor an
	 * embedded manifest, or when the file cannot be read, `add_attachment`
	 * analyses the uploaded file as usual.
	 *
	 * @param string $path Temporary file.
	 */
	public function read_upload( string $path ): ?UploadRead {
		if ( '' === $path || null === Files::fingerprint( $path, false ) ) {
			return null;
		}

		try {
			$result = ( $this->detector )()->detect( $path );
		} catch ( Throwable ) {
			return null;
		}

		$hash = $result->has_marker() || C2paPresence::Embedded === $result->c2pa_presence ? Files::fingerprint( $path )?->hash : null;

		return null === $hash ? null : new UploadRead( $result, $hash );
	}

	/**
	 * Analyses an attachment's file now and stores the result, replacing the
	 * previous Analysis but never the Manual choice. Which result stands, the
	 * earlier one, one read early in the upload or the file's own, is decided
	 * by StandingResult (ADR 0004, ADR 0011); here the file is found, its
	 * relation to the earlier result told, and the result stored. The Signature verifier,
	 * when configured, runs on it at once with $verify (Library scan, analyse
	 * again), otherwise in a WP-Cron event after the request (upload, file
	 * replaced), so the upload never waits for it (decision 4 in #1). Other
	 * plugins are told last, once per attachment, when all of it is stored.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $metadata      Attachment metadata not saved yet (from a filter), or null to read the stored one.
	 * @param string|null               $attached      File to read instead of the Original file, such as the attached file being set.
	 * @param bool                      $upload        Whether this is the first Analysis of a new upload, whose attached file is the uploaded file itself.
	 * @param bool                      $verify        Whether to run the Signature verifier now rather than in WP-Cron.
	 * @param bool                      $uploading     Whether an upload hook asks while the file is still being uploaded: an earlier result with a marker then stands.
	 * @param bool                      $fresh         Whether to read the file as if never analysed, after the plugin itself wrote it (Marker writing, ADR 0018): the file is not a Rewritten file and does not count as changed, but an `error` still keeps an earlier result with an AI marker.
	 * @param WriteRecord|null          $written       The Write record to store with the result, after a Marker writing.
	 * @param bool|null                 $converted     For an upload from the block editor's upload queue, whether the request sent `convert_format`: with no marker it is provisional from the start, as in queue_upload(). Null for any other.
	 */
	public function analyse( int $attachment_id, ?array $metadata = null, ?string $attached = null, bool $upload = false, bool $verify = false, bool $uploading = false, bool $fresh = false, ?WriteRecord $written = null, ?bool $converted = null ): Analysis {
		$data     = new AnalysisData( $this->repository );
		$earlier  = array( $attachment_id => $data->of( $attachment_id ) );
		$stored   = $this->repository->find( $attachment_id )?->restored();
		$previous = $fresh ? null : $stored; // A fresh read ignores it, but an error still never discards it.
		$replaced = $upload ? null : $this->replacement( $attachment_id, $previous, $attached, $metadata );
		$target   = $this->target( $attachment_id, $metadata, $replaced ?? $attached, $previous );
		$new      = $upload || null !== $replaced;
		$relation = match ( true ) {
			$new => FileRelation::NewImage,
			null === $previous || ( null !== $target && self::is_better( $target, $previous ) ) => FileRelation::ReadAfresh,
			$uploading => FileRelation::SameImageDuringUpload,
			default => FileRelation::SameImage,
		};

		$file        = null === $target ? null : self::relative( $target['path'] );
		$fingerprint = null === $target ? null : Files::fingerprint( $target['path'] );
		$processed   = null !== $target && ! $new && ! $target['original']
			&& ( self::is_scaled( $target['path'] ) || ( null !== $previous && $previous->processed_only && $previous->file === $file ) );
		$read        = fn(): DetectionResult => match ( true ) {
			null === $target => self::error( self::NO_FILE ),
			null === $fingerprint => self::error( self::NOT_LOCAL ),
			default => $this->detect( $target['path'] ),
		};

		$claim = array(
			'read'    => null,
			'changed' => false,
		);
		$other = null;
		if ( $new && null !== $target && null !== $fingerprint ) {
			$owner = $this->uploads->uploaded_for( $attachment_id, $target['path'] );
			$claim = $this->uploads->claim( $attachment_id, $target['path'], $fingerprint->hash );
			$other = null === $owner || null === $replaced ? null : $this->repository->find( $owner );
			$other = null !== $other && null !== $other->file && wp_normalize_path( self::absolute( $other->file ) ) === wp_normalize_path( $target['path'] ) ? $other : null; // Only an Analysis of this very file.
			if ( null !== $other && null !== $owner ) {
				$this->uploads->joins( $owner, $attachment_id );
			}
		}

		$analysis = StandingResult::decide( $stored, $relation, $file, $fingerprint, $processed, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $read, $claim['read']?->result, $claim['changed'], $other );
		$queued   = null !== $converted && Status::NoMarker === $analysis->result->status;
		$analysis = $queued ? $analysis->provisional() : $analysis;

		$this->repository->save( $attachment_id, $analysis );
		if ( $queued ) {
			$this->repository->set_awaits_source_image( $attachment_id, $converted );
		}
		if ( null !== $written ) {
			$this->repository->save_write_record( $attachment_id, $written );
		}

		if ( null !== $target && ( ( null !== $replaced && null === $other ) || $uploading ) ) {
			$earlier += $this->share( $attachment_id, $analysis, $target['path'], null !== $replaced );
		}

		if ( null === $target ) {
			$this->signatures?->clear( $attachment_id );
		} elseif ( $verify ) {
			$analysis = $this->signatures?->verify( $attachment_id, $analysis, $target['path'], false ) ?? $analysis;
		} else {
			$this->signatures?->schedule( $attachment_id, $analysis );
		}

		foreach ( $earlier as $id => $before ) {
			$data->announce( $id, $before );
		}

		return $analysis;
	}

	/**
	 * Gives the Analysis of a file that replaced another to every other
	 * attachment on that file (a translation plugin has one per language):
	 * only this request knows that it is a replacement (ADR 0011). What
	 * changes the file until the upload ends reaches them too. The Manual
	 * choices stay, and a failure here never undoes the replacement.
	 *
	 * @param int      $attachment_id Attachment whose file was replaced.
	 * @param Analysis $analysis      Its Analysis, already stored.
	 * @param string   $path          Absolute path of the file.
	 * @param bool     $replaced      Whether the file has just been replaced; otherwise the upload goes on.
	 * @return array<int, array<string, mixed>|null> What AnalysisData gave before for each attachment changed, by ID.
	 *
	 * @phpstan-return array<int, Data|null>
	 */
	private function share( int $attachment_id, Analysis $analysis, string $path, bool $replaced ): array {
		$data    = new AnalysisData( $this->repository );
		$earlier = array();
		try {
			if ( $replaced ) {
				$this->uploads->shares( $attachment_id, $path, array_diff( $this->repository->sharing( self::relative( $path ) ), array( $attachment_id ) ) );
			}

			foreach ( $this->uploads->sharing( $attachment_id ) as $id ) {
				if ( $this->belongs( $id, $analysis, null, null ) ) {
					$before = $data->of( $id );
					$this->repository->save( $id, $analysis );
					$earlier[ $id ] = $before;
					$this->signatures?->schedule( $id, $analysis );
				}
			}
		} catch ( Throwable ) {
			return $earlier; // The others stay as they are.
		}

		return $earlier;
	}

	/**
	 * The one rule for whose file is at a path (ADR 0011): a path belongs to
	 * an attachment only while WordPress says so, as its attached file or as
	 * the Original file its metadata names. A path an Analysis remembers is
	 * no such claim: once WordPress points elsewhere, the name is free and
	 * the next upload may have it. The attached file comes first.
	 *
	 * With $attached, about to be set, the path being left no longer counts,
	 * unless core is swapping in its own `-scaled` or `-rotated` copy of it.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $metadata      Unsaved metadata, which counts instead of the stored one, or null.
	 * @param string|null               $attached      Attached file being set.
	 * @return list<string> Absolute paths.
	 */
	private function paths( int $attachment_id, ?array $metadata = null, ?string $attached = null ): array {
		$file  = get_attached_file( $attachment_id, true );
		$file  = is_string( $file ) ? $file : '';
		$set   = null === $attached || '' === $attached ? $file : self::absolute( $attached );
		$paths = $file === $set || self::is_core_copy( $set, $file ) ? array( $set, $file ) : array( $set );
		$paths = array_merge( $paths, array_values( self::originals( $file, $metadata ?? wp_get_attachment_metadata( $attachment_id, true ) ) ) );

		// For an image with no Original file of its own, core answers with the attached file, already judged above.
		$original = null === $metadata ? (string) wp_get_original_image_path( $attachment_id, true ) : '';
		if ( $original !== $file ) {
			$paths[] = $original;
		}

		return array_values( array_unique( array_filter( $paths, static fn( string $path ): bool => '' !== $path ) ) );
	}

	/**
	 * Whether the path the stored Analysis read still belongs to its
	 * attachment, by the rule of paths(). If not, the Analysis stands only
	 * while the file there is untouched, and whatever comes there later is
	 * never read for this attachment.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param Analysis                  $analysis      Stored Analysis.
	 * @param array<string, mixed>|null $metadata      Unsaved metadata, or null.
	 * @param string|null               $attached      Attached file being set.
	 */
	private function belongs( int $attachment_id, Analysis $analysis, ?array $metadata, ?string $attached ): bool {
		return null !== $analysis->file
			&& in_array( wp_normalize_path( self::absolute( $analysis->file ) ), array_map( 'wp_normalize_path', $this->paths( $attachment_id, $metadata, $attached ) ), true );
	}

	/**
	 * Whether $copy is named as core names its `-scaled` or `-rotated` copy of $path.
	 *
	 * @param string $copy Path.
	 * @param string $path Path it may be a copy of.
	 */
	private static function is_core_copy( string $copy, string $path ): bool {
		$name = pathinfo( $path, PATHINFO_FILENAME );

		return '' !== $name
			&& dirname( $copy ) === dirname( $path )
			&& in_array( pathinfo( $copy, PATHINFO_FILENAME ), array( $name . '-scaled', $name . '-rotated' ), true );
	}

	/**
	 * The Original files $metadata names, best first. Only the file name
	 * counts: metadata never points outside the attachment's directory.
	 *
	 * @param string $file     Absolute path of the attached file.
	 * @param mixed  $metadata Attachment metadata.
	 * @return array<string, string> Absolute paths by metadata key.
	 */
	private static function originals( string $file, $metadata ): array {
		$paths = array();
		foreach ( array( 'source_image', 'original_image' ) as $key ) {
			if ( '' !== $file && is_array( $metadata ) && self::has_name( $metadata, $key ) ) {
				$paths[ $key ] = path_join( dirname( $file ), wp_basename( (string) $metadata[ $key ] ) );
			}
		}

		return $paths;
	}

	/**
	 * The file that replaces an attachment's one: a path of the attachment
	 * that went through the upload filters in this request, although the
	 * attachment was there before. Enable Media Replace and `wp media replace`
	 * do that; optimizers do not (ADR 0011). With no Analysis, an attachment
	 * was there before if it was not created in this request and already has
	 * a file: core sets the file of a new one before `add_attachment`.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param Analysis|null             $previous      Stored Analysis.
	 * @param string|null               $attached      Attached file being set.
	 * @param array<string, mixed>|null $metadata      Unsaved metadata, or null.
	 * @return string|null Its absolute path, or null when there is no sign of a replacement.
	 */
	private function replacement( int $attachment_id, ?Analysis $previous, ?string $attached, ?array $metadata ): ?string {
		if ( null === $previous && (
			$this->uploads->is_created( $attachment_id )
			|| '' === (string) get_attached_file( $attachment_id, true )
			|| ! str_starts_with( (string) get_post_mime_type( $attachment_id ), 'image/' )
		) ) {
			return null;
		}

		foreach ( $this->paths( $attachment_id, $metadata, $attached ) as $path ) {
			if ( $this->uploads->has( $attachment_id, $path ) ) {
				return $path;
			}
		}

		return null;
	}

	/**
	 * Whether the metadata names an Original file better than the one the
	 * stored Analysis read: the HEIC of a browser-made JPEG has arrived, or
	 * the result was read from a processed version only. Such a file is read
	 * for the first time; any other is the same image changed (ADR 0011).
	 *
	 * @param array{path: string, original: bool, source: bool} $target   File about to be read.
	 * @param Analysis                                          $previous Stored Analysis.
	 */
	private static function is_better( array $target, Analysis $previous ): bool {
		if ( ! $target['original'] || ( null !== $previous->file && self::absolute( $previous->file ) === $target['path'] ) ) {
			return false;
		}

		// After a HEIC was read, another name for it is a converted HEIC, not an arrival.
		$read_heic = null !== $previous->file && 1 === preg_match( '/\.hei[cf]s?$/iD', $previous->file );

		return $previous->processed_only || ( $target['source'] && ! $read_heic );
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
		return null !== $analysis->file && null !== Files::fingerprint( self::absolute( $analysis->file ), false );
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
	 * Analyses an attachment again because a person asked for that image:
	 * unlike a scan, it also restarts a Signature verifier pass given up
	 * after its attempts crashed (ADR 0006).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function analyse_again( int $attachment_id ): Analysis {
		$this->signatures?->forget_attempts( $attachment_id );

		return $this->analyse( $attachment_id, verify: true );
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
	 * An `error` that covers an earlier result is stale as soon as there is a
	 * file to read. The detector version never makes it stale. False when
	 * none is stored.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param string|null $attached      Attached file being set: unknown path only when the stored one is too, and never a stand-in for it.
	 */
	public function is_stale( int $attachment_id, ?string $attached = null ): bool {
		$stored = $this->repository->find( $attachment_id );
		if ( null === $stored ) {
			return false;
		}
		$analysis = $stored->restored();

		// With no stored path, look at the Original file, not at a `-scaled` copy being set.
		$target = $this->target( $attachment_id, null, null === $analysis->file ? null : $attached, $analysis );
		$path   = null === $analysis->file ? $target['path'] ?? null : self::absolute( $analysis->file );

		if ( null !== $stored->held ) {
			return null !== $target && null !== Files::fingerprint( $target['path'], false );
		}

		if ( $analysis->processed_only && null !== $target && $target['original'] && $target['path'] !== $path ) {
			return true;
		}

		if ( null === $path || null === $analysis->fingerprint ) {
			// Nothing was read: stale once there is a local file to read.
			return null !== $path && null !== Files::fingerprint( $path, false );
		}

		$now = Files::fingerprint( $path, false );

		return null === $now || StaleAnalysis::is_stale( $analysis->fingerprint, $now->size, $now->mtime );
	}

	/**
	 * Analyses a file that replaces an attachment's one when the replacer
	 * pointed the attachment to it before the upload filters (Enable Media
	 * Replace). Does nothing for any other upload.
	 *
	 * @param string $from Path the upload filters started with.
	 * @param string $path Path they left.
	 */
	public function replaced( string $from, string $path ): void {
		$attachment_id = $this->uploads->pointed( $from );
		if (
			null !== $attachment_id
			&& wp_normalize_path( $this->paths( $attachment_id )[0] ?? '' ) === $from
			&& null !== $this->replacement( $attachment_id, $this->repository->find( $attachment_id ), $path, null )
		) {
			$this->analyse( $attachment_id, null, $path );
		}
	}

	/**
	 * Analyses a file that was replaced, and redoes a stale Analysis. Does
	 * nothing else when none is stored (a new upload is analysed on
	 * `add_attachment`). A file rewritten in place is read again itself, not
	 * the `-scaled` copy that may be being set, as long as its path still
	 * belongs to the attachment.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param string|null               $attached      Attached file being set (from `update_attached_file`).
	 * @param array<string, mixed>|null $metadata      Metadata about to be saved, or null to read the stored one.
	 */
	public function recheck( int $attachment_id, ?string $attached = null, ?array $metadata = null ): void {
		$analysis = $this->repository->find( $attachment_id )?->restored();
		if ( null !== $attached && ( null !== $analysis || '' !== (string) get_attached_file( $attachment_id, true ) ) ) { // Not one being created.
			$this->uploads->points( $attachment_id, self::absolute( $attached ) );
		}

		if ( null !== $this->replacement( $attachment_id, $analysis, $attached, $metadata ) ) {
			$this->analyse( $attachment_id, $metadata, $attached );
			return;
		}

		if ( null === $analysis || ! $this->is_stale( $attachment_id, $attached ) ) {
			return;
		}

		$uploading = $this->uploads->is_uploading( $attachment_id );
		if ( $uploading && null !== $attached && $analysis->result->has_marker() && null === Files::fingerprint( self::absolute( $attached ), false ) ) {
			return; // The new file is still to be written: the end of the upload looks again.
		}

		$in_place = ! $analysis->processed_only && self::is_local( $analysis ) && $this->belongs( $attachment_id, $analysis, $metadata, $attached );
		$this->analyse( $attachment_id, $metadata, $in_place ? $analysis->file : $attached, uploading: $uploading );
	}

	/**
	 * Re-analyses when the new attachment metadata names an Original file
	 * better than the one the stored Analysis read (is_better()). Otherwise
	 * a quick recheck of the file the Analysis read, so regenerated metadata
	 * without `source_image` (thumbnail regeneration of a HEIC-derived
	 * image) never swaps the HEIC's Analysis for one of the browser-made
	 * JPEG (ADR 0011). During an upload, a result with a marker also moves
	 * to the file later analyses will read, so they find it already kept.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      Metadata about to be saved.
	 */
	public function metadata_changed( int $attachment_id, array $metadata ): void {
		$analysis = $this->repository->find( $attachment_id )?->restored();
		if ( null !== $this->replacement( $attachment_id, $analysis, null, $metadata ) ) {
			$this->analyse( $attachment_id, $metadata );
			return;
		}

		if ( null === $analysis ) {
			return;
		}

		$target    = $this->target( $attachment_id, $metadata, null, $analysis );
		$uploading = $this->uploads->is_uploading( $attachment_id );
		$read      = null === $analysis->file ? null : self::absolute( $analysis->file );
		if ( null !== $target && $target['path'] !== $read ) {
			// A `-scaled` copy never stands in for an Original file still there.
			$moved = $uploading && $analysis->result->has_marker()
				&& ( $target['original'] || ! self::is_scaled( $target['path'] ) )
				&& null !== Files::fingerprint( $target['path'], false );

			if ( $moved || self::is_better( $target, $analysis ) ) {
				$this->analyse( $attachment_id, $metadata, uploading: $uploading );
				return;
			}
		}

		$this->recheck( $attachment_id, null, $metadata );
	}

	/**
	 * Follows an upload to its end: its generated metadata is being saved,
	 * after the last callback that could still rewrite the file. Any other
	 * save only shows a replacement not seen before.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      Metadata about to be saved.
	 */
	public function metadata_saved( int $attachment_id, array $metadata ): void {
		if ( $this->uploads->is_last_step( $attachment_id ) ) {
			$this->metadata_changed( $attachment_id, $metadata );
			$this->uploads->ended( $attachment_id );
		} elseif ( null !== $this->replacement( $attachment_id, $this->repository->find( $attachment_id ), null, $metadata ) ) {
			$this->analyse( $attachment_id, $metadata );
		}
	}

	/**
	 * Marks provisional an upload from the block editor's upload queue
	 * whose Analysis found no marker: the file may be a browser-made JPEG
	 * of a HEIC, named like any other upload, and only `/finalize` tells.
	 * A HEIC-derived upload (`convert_format` sent) waits for `source_image`
	 * itself, since `/finalize` also runs when the HEIC sideload failed.
	 * An upload with a marker stays final (ADR 0011). Usually analyse() has
	 * already done it, before other plugins were told; this covers an upload
	 * whose file was not recognized on `add_attachment`.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $converted     Whether the request sent `convert_format`.
	 */
	public function queue_upload( int $attachment_id, bool $converted = false ): void {
		if ( Status::NoMarker === $this->repository->find( $attachment_id )?->result->status ) {
			$this->repository->set_awaits_source_image( $attachment_id, $converted );
			$this->mark_provisional( $attachment_id, true );
		}
	}

	/**
	 * Marks the stored Analysis provisional because the browser sent the
	 * source original (HEIC): the file read was a browser-made JPEG.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function source_sideloaded( int $attachment_id ): void {
		$this->mark_provisional( $attachment_id, true );
	}

	/**
	 * Marks the stored Analysis provisional or final with no new read, and
	 * tells other plugins. Does nothing when it already is, or none is stored.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $provisional   Whether it is provisional.
	 */
	private function mark_provisional( int $attachment_id, bool $provisional ): void {
		$data    = new AnalysisData( $this->repository );
		$earlier = $data->of( $attachment_id );
		if ( null === $earlier || $provisional === $earlier['provisional'] ) {
			return;
		}

		if ( $provisional ) {
			$this->repository->mark_processed_only( $attachment_id );
		} else {
			$this->repository->mark_final( $attachment_id );
		}
		$data->announce( $attachment_id, $earlier );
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

		$this->mark_provisional( $attachment_id, false );
	}

	/**
	 * The file to read: the browser-made original (`source_image`), else the
	 * Original file (`wp_get_original_image_path()`), else the attached file.
	 * With $attached, that file. Null when the attachment has no file. When
	 * $previous has a marker, an Original file the metadata still names but
	 * that is gone is passed over: the attachment now is the file it points to.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $metadata      Unsaved metadata, or null for the stored one.
	 * @param string|null               $attached      Attached file being set.
	 * @param Analysis|null             $previous      Stored Analysis.
	 * @return array{path: string, original: bool, source: bool}|null The path, whether metadata named it as the Original file, and whether as `source_image`.
	 */
	private function target( int $attachment_id, ?array $metadata, ?string $attached, ?Analysis $previous ): ?array {
		if ( null !== $attached && '' !== $attached ) {
			return array(
				'path'     => self::absolute( $attached ),
				'original' => false,
				'source'   => false,
			);
		}

		$file = get_attached_file( $attachment_id, true );
		if ( ! is_string( $file ) || '' === $file ) {
			return null;
		}

		$unsaved = null !== $metadata;
		$marked  = $previous?->result->has_marker() ?? false;
		$passed  = false;

		foreach ( self::originals( $file, $metadata ?? wp_get_attachment_metadata( $attachment_id, true ) ) as $key => $path ) {
			if ( $marked && null === Files::fingerprint( $path, false ) ) {
				$passed = true;
				continue;
			}

			return array(
				'path'     => $path,
				'original' => true,
				'source'   => 'source_image' === $key,
			);
		}

		// Core reads the stored metadata here, which unsaved metadata or a missing file already contradicts.
		$original = $unsaved || $passed ? false : wp_get_original_image_path( $attachment_id, true );

		return array(
			'path'     => is_string( $original ) && '' !== $original ? $original : $file,
			'original' => false,
			'source'   => false,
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
