<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\BoundedReader;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use PHPUnit\Framework\TestCase;

/**
 * What the shared fixture corpus cannot hold (CorpusTest covers every file
 * case): the versions a result records, a missing file, which damage is
 * reported, and files too large to commit that check memory stays bounded.
 */
final class PhpDetectorTest extends TestCase {

	private const GUID = '0123456789ABCDEF0123456789ABCDEF';

	protected function tearDown(): void {
		F::remove_files();
	}

	private static function detector(): PhpDetector {
		return new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.2.3' );
	}

	public function test_records_the_detector_version_and_the_rules_version(): void {
		$result = self::detector()->detect( F::file( F::jpeg( F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ) ) ) );

		$this->assertSame( '1.2.3', $result->detector_version );
		$this->assertSame( PhpDetector::RULES_VERSION, $result->rules_version );
	}

	public function test_a_missing_file_is_an_error(): void {
		$result = self::detector()->detect( sys_get_temp_dir() . '/aimi-missing-' . uniqid() . '.jpg' );

		$this->assertSame( Status::Error, $result->status );
		$this->assertNotNull( $result->error );
		$this->assertSame( PhpDetector::RULES_VERSION, $result->rules_version );
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 */
	public function test_the_damage_that_stopped_the_walk_is_the_one_reported(): void {
		$main   = F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="' . self::GUID . '"', '' );
		$result = self::detector()->detect( F::file( "\xFF\xD8" . F::jpeg_xmp( $main ) . "\xFF\xE0\xFF\xF0abc" ) );

		$this->assertSame( 'A JPEG segment has a false length.', $result->error );
	}

	/**
	 * The walk goes on past the first damage, inside a chunk, and stops at a
	 * later one in the chunk structure.
	 */
	public function test_the_first_damage_met_in_a_png_is_the_one_reported(): void {
		$png    = F::png( F::chunk( 'zTXt', "Software\x00\x00" . substr( (string) gzcompress( 'x' ), 0, -4 ) ), F::itxt( 'XML:com.adobe.xmp', F::xmp( 'trainedAlgorithmicMedia' ), false ) );
		$result = self::detector()->detect( F::file( substr( $png, 0, -20 ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( 'Partial read: Compressed metadata is truncated.', $result->error );
	}

	/**
	 * Each case: PNG chunk type, one byte more than the longest chunk read.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function png_chunks_over_their_cap(): array {
		return array(
			'eXIf' => array( 'eXIf', 1024 * 1024 + 1 ),
			'caBX' => array( 'caBX', 4 * 1024 * 1024 + 1 ),
		);
	}

	/**
	 * Too large for the corpus, whose README describes them.
	 *
	 * @dataProvider png_chunks_over_their_cap
	 *
	 * @param string $type   Chunk type.
	 * @param int    $length Length of its data.
	 */
	public function test_a_png_chunk_over_its_cap_spoils_only_itself( string $type, int $length ): void {
		$result = self::detector()->detect( F::file( F::png( F::chunk( $type, str_repeat( "\x00", $length ) ), F::itxt( 'XML:com.adobe.xmp', F::xmp( 'trainedAlgorithmicMedia' ), false ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( 'Partial read: The metadata is larger than the analysis limit.', $result->error );
	}

	/**
	 * Each case: file holding a payload over its cap and, after it, an XMP
	 * Digital Source Type; message of the damage.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function payloads_over_their_cap(): array {
		$mib  = 1024 * 1024;
		$xmp  = F::xmp( 'trainedAlgorithmicMedia' );
		$ftyp = F::ftyp( 'heic', array( 'mif1', 'miaf' ) );
		$heif = F::heif(
			'heic',
			array(
				array(
					'type' => 'mime',
					'data' => $xmp,
				),
			),
			1
		);
		$exif = F::jpeg_exif( str_pad( F::tiff( 'GIMP' ), 65000, "\x00" ) );

		return array(
			'JPEG EXIF past the 8 MiB' => array( F::jpeg( str_repeat( $exif, 130 ), F::jpeg_xmp( $xmp ) ), 'The metadata is larger than the analysis limit.' ),
			'WebP C2PA over 4 MiB'     => array( F::webp( F::riff_chunk( 'C2PA', str_repeat( "\x00", 4 * $mib + 1 ) ), F::riff_chunk( 'XMP ', $xmp ) ), 'The C2PA manifest store is larger than the analysis limit.' ),
			'ISOBMFF meta over 4 MiB'  => array( $ftyp . F::box( 'meta', str_repeat( "\x00", 4 * $mib - 7 ) ) . substr( $heif, strlen( $ftyp ) ), 'The metadata is larger than the analysis limit.' ),
		);
	}

	/**
	 * Too large for the corpus, whose README describes them.
	 *
	 * @dataProvider payloads_over_their_cap
	 *
	 * @param string $bytes   File.
	 * @param string $message Message of the damage.
	 */
	public function test_a_payload_over_its_cap_spoils_only_itself( string $bytes, string $message ): void {
		$result = self::detector()->detect( F::file( $bytes ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( 'Partial read: ' . $message, $result->error );
	}

	/**
	 * Too large for the corpus, whose README describes it: the refused EXIF
	 * is not counted, so it leaves room for the Extended XMP, joined after
	 * the walk.
	 */
	public function test_a_refused_jpeg_payload_leaves_room_for_the_extended_xmp(): void {
		$main     = F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="' . self::GUID . '"', '' );
		$extended = F::xmp( 'trainedAlgorithmicMedia' );
		$exif     = F::jpeg_exif( str_pad( F::tiff( 'GIMP' ), 65000, "\x00" ) );
		$result   = self::detector()->detect( F::file( F::jpeg( F::jpeg_xmp( $main ), F::jpeg_extended_xmp( self::GUID, strlen( $extended ), 0, $extended ), str_repeat( $exif, 130 ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( 'Partial read: The metadata is larger than the analysis limit.', $result->error );
	}

	/**
	 * Each case: corpus file with something in its XMP past a cap, message.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function xmp_past_a_cap(): array {
		$attributes = 'An XMP element has more attributes than the analysis limit.';
		$markup     = 'An XMP comment, CDATA section or processing instruction is longer than the analysis limit.';
		$namespace  = 'An XMP namespace URI is longer than the analysis limit.';

		return array(
			'namespace URI'               => array( 'jpeg/xmp-namespace-uri-1025.jpg', $namespace ),
			'namespace URI in a value'    => array( 'jpeg/xmp-namespace-uri-in-value.jpg', $namespace ),
			'attributes'                  => array( 'jpeg/xmp-attributes-1025.jpg', $attributes ),
			'attributes and declarations' => array( 'jpeg/xmp-attributes-1025-xmlns.jpg', $attributes ),
			'declarations'                => array( 'jpeg/xmp-declarations-1025.jpg', 'The XMP metadata declares more namespaces than the analysis limit.' ),
			'">" in values'               => array( 'jpeg/xmp-value-gt-1025.jpg', "An XMP element has more '>' in its values than the analysis limit." ),
			'comment'                     => array( 'png/xmp-comment-over-cap.png', $markup ),
			'CDATA section'               => array( 'png/xmp-cdata-over-cap.png', $markup ),
			'processing instruction'      => array( 'png/xmp-instruction-over-cap.png', $markup ),
			'reserved instructions'       => array( 'jpeg/xmp-reserved-instructions-1025.jpg', 'The XMP metadata has more XML processing instructions than the analysis limit.' ),
		);
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 *
	 * @dataProvider xmp_past_a_cap
	 *
	 * @param string $file    Corpus path.
	 * @param string $message Expected error.
	 */
	public function test_each_xmp_cap_has_its_own_message( string $file, string $message ): void {
		$this->assertSame( $message, self::detector()->detect( __DIR__ . '/../../../corpus/' . $file )->error );
	}

	public function test_too_many_compressed_png_parameters_have_their_own_message(): void {
		$this->assertSame( 'The PNG has more compressed generation parameters than the analysis limit.', self::detector()->detect( __DIR__ . '/../../../corpus/png/parameters-compressed-33.png' )->error );
	}

	/**
	 * Each case: corpus file with a damaged raw profile, message.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function damaged_raw_profiles(): array {
		$malformed = 'A raw profile in the PNG is malformed or has a false length.';
		$limit     = 'The metadata is larger than the analysis limit.';

		return array(
			'invalid hex'      => array( 'png/raw-profile-invalid-hex.png', 'Partial read: ' . $malformed ),
			'false length'     => array( 'png/raw-profile-length-short.png', $malformed ),
			'too much space'   => array( 'png/raw-profile-whitespace-over-cap.png', $malformed ),
			'truncated stream' => array( 'png/raw-profile-truncated-stream.png', 'Compressed metadata is truncated.' ),
			'over its cap'     => array( 'png/raw-profile-xmp-over-cap.png', $limit ),
			'one too many'     => array( 'png/raw-profile-257.png', $limit ),
		);
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 *
	 * @dataProvider damaged_raw_profiles
	 *
	 * @param string $file    Corpus path.
	 * @param string $message Expected error.
	 */
	public function test_a_damaged_raw_profile_says_why( string $file, string $message ): void {
		$this->assertSame( $message, self::detector()->detect( __DIR__ . '/../../../corpus/' . $file )->error );
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 */
	public function test_too_many_isobmff_extents_say_why(): void {
		$result = self::detector()->detect( __DIR__ . '/../../../corpus/heic/damage-iloc-extents-then-later-meta.heic' );

		$this->assertSame( 'Partial read: The ISOBMFF item locations have too many extents.', $result->error );
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 */
	public function test_too_many_isobmff_items_say_why(): void {
		$result = self::detector()->detect( __DIR__ . '/../../../corpus/heic/iinf-items-over-cap.heic' );

		$this->assertSame( 'The ISOBMFF item lists have too many items.', $result->error );
	}

	/**
	 * The corpus holds the kind of error, not its message.
	 */
	public function test_too_many_isobmff_metadata_boxes_say_why(): void {
		$result = self::detector()->detect( __DIR__ . '/../../../corpus/heic/children-over-cap.heic' );

		$this->assertSame( 'The ISOBMFF metadata boxes have too many child boxes.', $result->error );
	}

	/**
	 * Too large for the corpus, whose README describes it: the cap is on the
	 * decoded bytes, so the chunk is twice as long.
	 */
	public function test_an_uncompressed_raw_profile_is_read_up_to_4_mib_decoded(): void {
		$xmp    = str_pad( F::xmp( 'trainedAlgorithmicMedia' ), 4 * 1024 * 1024 );
		$result = self::detector()->detect( F::file( F::png( F::text( 'Raw profile type xmp', F::raw_profile_text( 'xmp', $xmp, digits: 1 << 30 ) ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertNull( $result->error );
	}

	/**
	 * Too large for the corpus, whose README describes it.
	 */
	public function test_a_raw_profile_past_the_read_budget_uses_up_none_of_it(): void {
		$long   = F::text( 'Raw profile type iptc', str_repeat( '0', BoundedReader::MAX_TOTAL_READ ) );
		$xmp    = str_pad( F::xmp( 'trainedAlgorithmicMedia' ), 1536 * 1024 );
		$result = self::detector()->detect( F::file( F::png( $long, F::itxt( 'XML:com.adobe.xmp', $xmp, false ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( 'Partial read: The metadata is larger than the analysis limit.', $result->error );
	}

	/**
	 * An exception's trace keeps the arguments, here 16 MiB of text, unless
	 * PHP is told not to: the damage of the first profile must not be held
	 * while the second is decoded.
	 */
	public function test_a_damaged_raw_profile_is_not_kept_in_memory(): void {
		$text     = str_pad( "\niptc\n8388608\n", 16 * 1024 * 1024, '0' ) . 'g';
		$path     = F::file( F::png( str_repeat( F::ztxt( 'Raw profile type iptc', $text ), 2 ) ) );
		$detector = self::detector();
		unset( $text );
		$ignore = (string) ini_set( 'zend.exception_ignore_args', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restored below.
		try {
			gc_collect_cycles();
			memory_reset_peak_usage();
			$before = memory_get_usage();
			$result = $detector->detect( $path );
			$peak   = memory_get_peak_usage() - $before;
		} finally {
			ini_set( 'zend.exception_ignore_args', $ignore ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- As it was.
		}

		$this->assertSame( Status::Error, $result->status );
		$this->assertLessThan( 40 * 1024 * 1024, $peak );
	}

	/**
	 * Each case: file whose unused metadata is large.
	 *
	 * @return array<string, array{string}>
	 */
	public static function large_unused_metadata(): array {
		$decoy = str_repeat( 'x', 4 * 1024 * 1024 - 1 );
		$main  = F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmpNote:HasExtendedXMP="' . self::GUID . '"', '<Iptc4xmpExt:DigitalSourceType>' . F::DST_URI . 'trainedAlgorithmicMedia</Iptc4xmpExt:DigitalSourceType>' );
		$xmp   = array( F::jpeg_xmp( $main ) );
		foreach ( array( 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB' ) as $guid ) {
			foreach ( str_split( $decoy, 65000 ) as $i => $chunk ) {
				$xmp[] = F::jpeg_extended_xmp( $guid, strlen( $decoy ), 65000 * $i, $chunk );
			}
		}

		return array(
			'png 16 MiB Comment chunk'          => array( F::png( F::text( 'Comment', str_repeat( 'x', 16 * 1024 * 1024 ) ) ) ),
			'jpeg Extended XMP of unused GUIDs' => array( F::jpeg( ...$xmp ) ),
		);
	}

	/**
	 * Metadata the detector does not use is never held in memory.
	 *
	 * @dataProvider large_unused_metadata
	 *
	 * @param string $bytes File content.
	 */
	public function test_peak_memory_stays_bounded( string $bytes ): void {
		$path     = F::file( $bytes );
		$detector = self::detector();
		unset( $bytes );
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$result = $detector->detect( $path );

		$this->assertLessThan( 2 * 1024 * 1024, memory_get_peak_usage() - $before );
		$this->assertNotSame( Status::Error, $result->status );
	}

	public function test_a_bomb_in_generation_parameters_inflates_only_their_head(): void {
		$path     = F::file( F::png( F::ztxt( 'parameters', str_repeat( 'a', 8 * 1024 * 1024 ) ) ) );
		$detector = self::detector();
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$result = $detector->detect( $path );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertLessThan( 2 * 1024 * 1024, memory_get_peak_usage() - $before );
	}
}
