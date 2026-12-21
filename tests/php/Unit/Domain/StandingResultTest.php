<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Domain\FileRelation;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\StandingResult;
use AiMediaInspector\Domain\Status;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * Which result stands, for every earlier result, what happened to the file
 * and new result (ADR 0004, ADR 0011).
 */
final class StandingResultTest extends TestCase {

	private const H1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	private const H2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	private const H3 = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

	/**
	 * Each case: earlier result, what happened to the file (relation, path,
	 * hash or null for no local file), what the file holds now (null: must
	 * not be read), early read, changed since upload, and what stands:
	 * status, earlier status, rewritten, file changed, hash, held status.
	 *
	 * @return array<string, array{string, FileRelation, string|null, string|null, Status|null, Status|null, bool, array{Status, Status|null, bool, bool, string|null, Status|null}}>
	 */
	public static function table(): array {
		$new    = FileRelation::NewImage;
		$afresh = FileRelation::ReadAfresh;
		$same   = FileRelation::SameImage;
		$upload = FileRelation::SameImageDuringUpload;
		$g      = Status::Generated;
		$e      = Status::Edited;
		$r      = Status::Review;
		$n      = Status::NoMarker;
		$x      = Status::Error;

		return array(
			// New image: an upload or a Replacement; the earlier result is dropped.
			'new, read early with a marker, untouched'     => array( 'none', $new, 'a.jpg', self::H1, null, $g, false, array( $g, null, false, false, self::H1, null ) ),
			'new, read early with a marker, rewritten'     => array( 'none', $new, 'a.jpg', self::H2, null, $g, true, array( $g, null, true, true, self::H2, null ) ),
			'new, read early with a weaker marker'         => array( 'none', $new, 'a.jpg', self::H2, null, $r, true, array( $r, null, true, true, self::H2, null ) ),
			'new, early read with no marker'               => array( 'marker', $new, 'a.jpg', self::H1, $g, $n, false, array( $g, null, false, false, self::H1, null ) ),
			'new, nothing kept early, file changed'        => array( 'marker', $new, 'a.jpg', self::H2, $n, null, true, array( $n, null, false, true, self::H2, null ) ),
			'new, nothing kept early, marker of its own'   => array( 'marker', $new, 'a.jpg', self::H2, $e, null, false, array( $e, null, false, false, self::H2, null ) ),
			'new, no local file'                           => array( 'marker', $new, 'a.jpg', null, $x, null, false, array( $x, null, false, false, null, null ) ),
			'new, Detector fails'                          => array( 'marker', $new, 'a.jpg', self::H2, $x, null, false, array( $x, null, false, false, self::H2, null ) ),

			// No earlier marker: the file is simply read.
			'none, read'                                   => array( 'none', $afresh, 'a.jpg', self::H1, $g, null, false, array( $g, null, false, false, self::H1, null ) ),
			'none, no local file'                          => array( 'none', $afresh, 'a.jpg', null, $x, null, false, array( $x, null, false, false, null, null ) ),
			'no marker, untouched'                         => array( 'plain', $same, 'a.jpg', self::H1, $n, null, false, array( $n, null, false, false, self::H1, null ) ),
			'no marker, rewritten'                         => array( 'plain', $same, 'a.jpg', self::H2, $n, null, false, array( $n, null, false, true, self::H2, null ) ),
			'no marker, rewritten during the upload'       => array( 'plain', $upload, 'a.jpg', self::H2, $g, null, false, array( $g, null, false, true, self::H2, null ) ),
			'no marker, changed before, now a marker'      => array( 'plain changed', $same, 'a.jpg', self::H1, $g, null, false, array( $g, null, false, true, self::H1, null ) ),
			'no marker, changed before, no local file'     => array( 'plain changed', $same, 'a.jpg', null, $x, null, false, array( $x, null, false, true, null, null ) ),
			'no marker, Detector fails'                    => array( 'plain', $same, 'a.jpg', self::H1, $x, null, false, array( $x, null, false, false, self::H1, null ) ),
			'no marker, read afresh'                       => array( 'plain changed', $afresh, 'b.jpg', self::H2, $n, null, false, array( $n, null, false, false, self::H2, null ) ),

			// Marker, read afresh: a better Original file, or the plugin's own write.
			'marker, read afresh, no marker'               => array( 'marker', $afresh, 'b.jpg', self::H2, $n, null, false, array( $n, null, false, false, self::H2, null ) ),
			'marker, read afresh, Detector fails'          => array( 'marker', $afresh, 'b.jpg', self::H2, $x, null, false, array( $x, null, false, false, self::H1, $g ) ),
			'marker, read afresh, no local file'           => array( 'marker', $afresh, 'b.jpg', null, $x, null, false, array( $x, null, false, false, self::H1, $g ) ),

			// Marker, file untouched, or the result is the changed file's own.
			'marker, untouched'                            => array( 'marker', $same, 'a.jpg', self::H1, $g, null, false, array( $g, null, false, false, self::H1, null ) ),
			'marker, untouched, read with other rules'     => array( 'marker', $same, 'a.jpg', self::H1, $n, null, false, array( $n, null, false, false, self::H1, null ) ),
			'marker, untouched, Detector fails'            => array( 'marker', $same, 'a.jpg', self::H1, $x, null, false, array( $x, null, false, false, self::H1, $g ) ),
			'own marker after a change'                    => array( 'marker own', $same, 'a.jpg', self::H1, $e, null, false, array( $e, null, false, true, self::H1, null ) ),
			'own marker after a change, Detector fails'    => array( 'marker own', $same, 'a.jpg', self::H1, $x, null, false, array( $x, null, false, true, self::H1, $e ) ),

			// Marker, file rewritten (Rewritten file).
			'marker, rewritten during the upload'          => array( 'marker', $upload, 'a.jpg', self::H2, null, null, false, array( $g, null, true, true, self::H2, null ) ),
			'marker, converted during the upload'          => array( 'marker', $upload, 'b.webp', self::H2, null, null, false, array( $g, null, true, true, self::H2, null ) ),
			'kept marker, same content as kept'            => array( 'marker kept', $same, 'a.jpg', self::H2, null, null, false, array( $g, null, true, true, self::H2, null ) ),
			'marker, rewritten later, marker of its own'   => array( 'marker', $same, 'a.jpg', self::H2, $e, null, false, array( $e, null, false, true, self::H2, null ) ),
			'kept marker, rewritten again, its own marker' => array( 'marker kept', $same, 'b.jpg', self::H3, $e, null, false, array( $e, null, false, true, self::H3, null ) ),
			'marker, rewritten later, same path'           => array( 'marker', $same, 'a.jpg', self::H2, $n, null, false, array( $g, null, true, true, self::H2, null ) ),
			'kept marker, rewritten again, same path'      => array( 'marker kept', $same, 'a.jpg', self::H3, $n, null, false, array( $g, null, true, true, self::H3, null ) ),
			'marker, rewritten later, Detector fails'      => array( 'marker', $same, 'a.jpg', self::H2, $x, null, false, array( $g, null, true, true, self::H2, null ) ),
			'marker at an unknown path, rewritten later'   => array( 'marker unknown path', $same, 'b.jpg', self::H2, $n, null, false, array( $g, null, true, true, self::H2, null ) ),
			'marker, another path later'                   => array( 'marker', $same, 'b.webp', self::H2, $n, null, false, array( $r, $g, true, true, self::H2, null ) ),
			'marker, another path later, Detector fails'   => array( 'marker', $same, 'b.webp', self::H2, $x, null, false, array( $r, $g, true, true, self::H2, null ) ),
			'kept marker, another path later'              => array( 'marker kept', $same, 'b.webp', self::H3, $n, null, false, array( $r, $g, true, true, self::H3, null ) ),
			'review for a move, rewritten again'           => array( 'moved', $same, 'b.webp', self::H3, $n, null, false, array( $r, $g, true, true, self::H3, null ) ),
			'own marker after a change, rewritten again'   => array( 'marker own', $same, 'a.jpg', self::H2, $n, null, false, array( $e, null, true, true, self::H2, null ) ),

			// Marker, no file to read: the `error` covers it.
			'marker, no local file'                        => array( 'marker', $same, 'a.jpg', null, $x, null, false, array( $x, null, false, false, self::H1, $g ) ),
			'marker, no file at all'                       => array( 'marker', $same, null, null, $x, null, false, array( $x, null, false, false, self::H1, $g ) ),
			'marker, no local file during the upload'      => array( 'marker', $upload, 'b.webp', null, $x, null, false, array( $x, null, false, false, self::H1, $g ) ),
			'kept marker, no local file'                   => array( 'marker kept', $same, 'a.jpg', null, $x, null, false, array( $x, null, true, true, self::H2, $g ) ),
		);
	}

	/**
	 * The table in StandingResult, row by row.
	 *
	 * @dataProvider table
	 *
	 * @param string                                                           $earlier  Earlier result, by name (see earlier()).
	 * @param FileRelation                                                     $relation What happened to the file.
	 * @param string|null                                                      $file     Path now.
	 * @param string|null                                                      $hash     Hash now, or null for no local file.
	 * @param Status|null                                                      $now      Status the file gives now, or null when it must not be read.
	 * @param Status|null                                                      $early    Status read early in the upload.
	 * @param bool                                                             $changed  Whether the file changed since its upload started.
	 * @param array{Status, Status|null, bool, bool, string|null, Status|null} $stands What stands.
	 */
	public function test_which_result_stands( string $earlier, FileRelation $relation, ?string $file, ?string $hash, ?Status $now, ?Status $early, bool $changed, array $stands ): void {
		[ $status, $earlier_status, $rewritten, $file_changed, $stands_hash, $held ] = $stands;

		$analysis = StandingResult::decide(
			self::earlier( $earlier ),
			$relation,
			$file,
			null === $hash ? null : new FileFingerprint( 10, 2, $hash ),
			false,
			new DateTimeImmutable( '2026-12-21T10:00:00Z' ),
			self::reader( $now ),
			null === $early ? null : self::result( $early ),
			$changed,
		);

		$this->assertSame( $status, $analysis->result->status );
		$this->assertSame( $earlier_status, $analysis->earlier_status );
		$this->assertSame( $rewritten, $analysis->rewritten, 'Rewritten' );
		$this->assertSame( $file_changed, $analysis->file_changed, 'File changed' );
		$this->assertSame( $stands_hash, $analysis->fingerprint?->hash );
		$this->assertSame( $held, $analysis->held?->status, 'Held' );
	}

	public function test_a_file_uploaded_for_another_attachment_takes_its_analysis_without_a_read(): void {
		$other = new Analysis( self::result( Status::Generated ), 'a.jpg', new FileFingerprint( 10, 2, self::H2 ), new DateTimeImmutable(), rewritten: true );

		$analysis = StandingResult::decide( self::earlier( 'plain' ), FileRelation::NewImage, 'a.jpg', new FileFingerprint( 10, 2, self::H3 ), false, new DateTimeImmutable(), self::reader( null ), changed: true, other: $other );

		$this->assertSame( $other, $analysis );
	}

	public function test_a_kept_result_is_provisional_only_if_it_was_when_read(): void {
		$read = new Analysis( self::result( Status::Generated ), 'a.jpg', new FileFingerprint( 10, 1, self::H1 ), new DateTimeImmutable() );
		$kept = StandingResult::decide( $read, FileRelation::SameImage, 'a.jpg', new FileFingerprint( 10, 2, self::H2 ), true, new DateTimeImmutable(), self::reader( Status::NoMarker ) );
		$own  = StandingResult::decide( $read, FileRelation::SameImage, 'a.jpg', new FileFingerprint( 10, 2, self::H2 ), true, new DateTimeImmutable(), self::reader( Status::Edited ) );

		$this->assertFalse( $kept->is_provisional() );
		$this->assertTrue( $own->is_provisional() );
	}

	/**
	 * An earlier Analysis, read from `a.jpg` with hash H1 unless said otherwise.
	 *
	 * @param string $name What it is.
	 */
	private static function earlier( string $name ): ?Analysis {
		$at = new DateTimeImmutable( '2026-12-20T10:00:00Z' );
		$h1 = new FileFingerprint( 10, 1, self::H1 );
		$h2 = new FileFingerprint( 10, 2, self::H2 );

		return array(
			'none'                => null,
			'plain'               => new Analysis( self::result( Status::NoMarker ), 'a.jpg', $h1, $at ),
			'plain changed'       => new Analysis( self::result( Status::NoMarker ), 'a.jpg', $h1, $at, file_changed: true ),
			'marker'              => new Analysis( self::result( Status::Generated ), 'a.jpg', $h1, $at ),
			'marker own'          => new Analysis( self::result( Status::Edited ), 'a.jpg', $h1, $at, file_changed: true ),
			'marker kept'         => new Analysis( self::result( Status::Generated ), 'a.jpg', $h2, $at, rewritten: true ),
			'marker unknown path' => new Analysis( self::result( Status::Generated ), null, $h1, $at ),
			'moved'               => new Analysis( self::result( Status::Review ), 'b.webp', $h2, $at, rewritten: true, earlier_status: Status::Generated ),
		)[ $name ];
	}

	/**
	 * Reads the file: gives $status, or fails the test when null.
	 *
	 * @param Status|null $status What the file holds.
	 * @return \Closure(): DetectionResult
	 */
	private static function reader( ?Status $status ): \Closure {
		$reads = 0;

		return static function () use ( $status, &$reads ): DetectionResult {
			if ( null === $status || ++$reads > 1 ) {
				throw new LogicException( 'The file was read when it should not be, or twice.' );
			}

			return self::result( $status, Status::Error === $status ? 'Unreadable' : null );
		};
	}

	/**
	 * A Detection result with $status.
	 *
	 * @param Status      $status Status.
	 * @param string|null $error  Error.
	 */
	private static function result( Status $status, ?string $error = null ): DetectionResult {
		return new DetectionResult( $status, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '1.0.0', $error, true, null, '1.0' );
	}
}
