<?php
/**
 * Which result stands for an attachment.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

use Closure;
use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which result stands after an attachment's file is looked at again:
 * the earlier one, the one read early in the upload, another attachment's, or
 * what the file holds now. Pure: the caller finds the file, reads it only when
 * asked through $read, and stores the Analysis. The rules, and why, are in
 * ADR 0004 ("Reading before other plugins") and ADR 0011 ("A changed file with
 * no marker", "An `error` covers an earlier result").
 *
 * | Earlier result      | What happened to the file                       | New result | Stands                                    |
 * | ------------------- | ----------------------------------------------- | ---------- | ----------------------------------------- |
 * | any                 | new image, uploaded for another attachment      | not read   | that attachment's Analysis                |
 * | any                 | new image, read early with a marker             | not read   | the early result, rewritten if changed    |
 * | any                 | new image, nothing kept early                   | any        | the new result                            |
 * | any                 | new image, no local file                        | `error`    | the `error`, nothing held                 |
 * | none, or no marker  | same image or read afresh                       | any        | the new result                            |
 * | marker              | read afresh                                     | not error  | the new result, not changed               |
 * | marker              | untouched, or its own result after a change     | not error  | the new result                            |
 * | marker              | untouched, or its own result after a change     | `error`    | the `error` over the earlier result       |
 * | marker              | rewritten during the upload                     | not read   | the earlier result, kept                  |
 * | marker              | rewritten later, back to the content kept       | not read   | the earlier result, kept                  |
 * | marker              | rewritten later                                 | marker     | the new result, changed                   |
 * | marker              | rewritten later, same or unknown path           | no marker  | the earlier result, kept                  |
 * | marker              | rewritten later, another path                   | no marker  | `review`, with the earlier status         |
 * | marker              | no file, or no local file                       | `error`    | the `error` over the earlier result       |
 *
 * "No marker" includes `error` and partial reads with no AI Signal: a changed
 * file the Detector fails on counts as one with no marker of its own.
 */
final class StandingResult {

	/**
	 * The Analysis that stands.
	 *
	 * @param Analysis|null        $stored      Stored Analysis, with any result an `error` holds restored; null when none.
	 * @param FileRelation         $relation    What happened to the file since $stored.
	 * @param string|null          $file        Path of the file now, as stored; null when the attachment has none, or it is too long to keep.
	 * @param FileFingerprint|null $fingerprint The file now, or null when there is no local file to read.
	 * @param bool                 $processed   Whether the file is only a processed version.
	 * @param DateTimeImmutable    $now         Current time.
	 * @param Closure              $read        What the file holds now: the Detector's result, or an `error` when there is no local file. Called at most once, and only when needed.
	 * @param DetectionResult|null $early       For a new image: what was read in it at the start of the upload, if kept.
	 * @param bool                 $changed     For a new image: whether the file is, or may be, changed since its upload started.
	 * @param Analysis|null        $other       For a new image: the Analysis of another attachment the file was uploaded for in this request.
	 *
	 * @phpstan-param Closure(): DetectionResult $read
	 */
	public static function decide(
		?Analysis $stored,
		FileRelation $relation,
		?string $file,
		?FileFingerprint $fingerprint,
		bool $processed,
		DateTimeImmutable $now,
		Closure $read,
		?DetectionResult $early = null,
		bool $changed = false,
		?Analysis $other = null,
	): Analysis {
		if ( FileRelation::NewImage === $relation ) {
			return self::new_image( $file, $fingerprint, $now, $read, $early, $changed, $other );
		}

		$known = in_array( $relation, array( FileRelation::SameImage, FileRelation::SameImageDuringUpload ), true ) ? $stored : null;

		if ( null === $fingerprint ) {
			$analysis = new Analysis( $read(), $file, null, $now, $processed, file_changed: $known->file_changed ?? false );
		} else {
			$changed  = null !== $known && ( $known->file_changed || ( null !== $known->fingerprint && $known->fingerprint->hash !== $fingerprint->hash ) );
			$analysis = $changed && $known->result->has_marker() && ( $known->rewritten || $known->fingerprint?->hash !== $fingerprint->hash )
				? self::after_rewrite( FileRelation::SameImageDuringUpload === $relation, $known, $file, $fingerprint, $processed, $now, $read )
				: new Analysis( $read(), $file, $fingerprint, $now, $processed, file_changed: $changed );
		}

		return self::hold( $stored, $analysis );
	}

	/**
	 * The Analysis of another image: the earlier result is dropped (ADR 0004).
	 *
	 * @param string|null          $file        Path of the file now.
	 * @param FileFingerprint|null $fingerprint The file now.
	 * @param DateTimeImmutable    $now         Current time.
	 * @param Closure              $read        What the file holds now.
	 * @param DetectionResult|null $early       What was read early, if kept.
	 * @param bool                 $changed     Whether the file is, or may be, changed since.
	 * @param Analysis|null        $other       Another attachment's Analysis of the same upload.
	 *
	 * @phpstan-param Closure(): DetectionResult $read
	 */
	private static function new_image( ?string $file, ?FileFingerprint $fingerprint, DateTimeImmutable $now, Closure $read, ?DetectionResult $early, bool $changed, ?Analysis $other ): Analysis {
		if ( null === $fingerprint ) {
			return new Analysis( $read(), $file, null, $now );
		}

		if ( null !== $other ) {
			return $other;
		}

		return null !== $early && $early->has_marker()
			? new Analysis( $early, $file, $fingerprint, $now, rewritten: $changed )
			: new Analysis( $read(), $file, $fingerprint, $now, file_changed: $changed );
	}

	/**
	 * The Analysis of a file changed after $earlier, which has a marker, was
	 * read, with no sign of a replacement. During the upload $earlier stands;
	 * so it does when the file is the one already looked at. Otherwise a
	 * marker in the new file wins; without one, $earlier stands for the same
	 * path, and becomes `review` when the attachment points to another file,
	 * even if the one it read is still there (a crop, say).
	 *
	 * @param bool              $uploading   Whether the file is still being uploaded.
	 * @param Analysis          $earlier     Earlier Analysis.
	 * @param string|null       $file        Path of the file now.
	 * @param FileFingerprint   $fingerprint The file now.
	 * @param bool              $processed   Whether it is only a processed version.
	 * @param DateTimeImmutable $now         Current time.
	 * @param Closure           $read        What the file holds now.
	 *
	 * @phpstan-param Closure(): DetectionResult $read
	 */
	private static function after_rewrite( bool $uploading, Analysis $earlier, ?string $file, FileFingerprint $fingerprint, bool $processed, DateTimeImmutable $now, Closure $read ): Analysis {
		if ( $uploading || $earlier->fingerprint?->hash === $fingerprint->hash ) {
			return $earlier->kept( $file, $fingerprint, $now );
		}

		$result = $read();
		if ( $result->has_marker() ) {
			return new Analysis( $result, $file, $fingerprint, $now, $processed, file_changed: true );
		}

		// A path too long to keep is unknown: not a sign that the attachment moved.
		return null === $earlier->file || $file === $earlier->file
			? $earlier->kept( $file, $fingerprint, $now )
			: $earlier->to_review( $file, $fingerprint, $now );
	}

	/**
	 * An `error` never discards an earlier result with an AI marker: it only
	 * covers it until the file can be read (ADR 0011).
	 *
	 * @param Analysis|null $earlier  Earlier Analysis of the same image.
	 * @param Analysis      $analysis New Analysis.
	 */
	private static function hold( ?Analysis $earlier, Analysis $analysis ): Analysis {
		return Status::Error === $analysis->result->status && null !== $earlier && $earlier->result->has_marker()
			? $earlier->failed( (string) $analysis->result->error, $analysis->analysed_at )
			: $analysis;
	}
}
