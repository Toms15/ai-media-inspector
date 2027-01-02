<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Admin\AnalysisPanel;
use Imprinta\Admin\MediaList;
use Imprinta\Analysis\Analyzer;
use Imprinta\Analysis\DetectorFactory;
use Imprinta\Analysis\SignaturePass;
use Imprinta\Analysis\UploadHooks;
use Imprinta\Analysis\UploadReads;
use Imprinta\Detection\Detector;
use Imprinta\Detection\SignatureVerifier;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\ScanScope;
use Imprinta\Domain\SignatureCheck;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\Status;
use Imprinta\Scan\LibraryScanner;
use Imprinta\Storage\AnalysisCodec;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Tests\Fixtures\C2paFixtures as C;
use Imprinta\Tests\Fixtures\FixtureFactory as F;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Markers kept when another plugin rewrites the file (#61): small callbacks
 * stand in for the plugins that convert, resize, optimize or replace.
 */
final class RewrittenUploadTest extends WP_UnitTestCase {

	use RecordsSaves;
	use UploadsImages;

	private const GENERATED = 'trainedAlgorithmicMedia';

	private const EDITED = 'compositeWithTrainedAlgorithmicMedia';

	/**
	 * Stored Analyses.
	 *
	 * @var AnalysisRepository
	 */
	private AnalysisRepository $repository;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$this->repository = new AnalysisRepository();
		$this->new_request();
	}

	public function tear_down(): void {
		$this->remove_uploads();
		parent::tear_down();
	}

	/**
	 * Upload hooks on which a plugin rewrites the file, and what it does.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function upload_rewrites(): array {
		return array(
			'temporary file, same path'     => array( 'wp_handle_sideload_prefilter', 'strip' ),
			'temporary file, new path'      => array( 'wp_handle_sideload_prefilter', 'convert' ),
			'uploaded file, same path'      => array( 'wp_handle_upload', 'strip' ),
			'uploaded file, new format'     => array( 'wp_handle_upload', 'convert' ),
			'metadata generated, same path' => array( 'wp_generate_attachment_metadata', 'strip' ),
			'metadata generated, converted' => array( 'wp_generate_attachment_metadata', 'convert' ),
		);
	}

	/**
	 * Decision 2: the result read at the start of the upload stands.
	 *
	 * @dataProvider upload_rewrites
	 *
	 * @param string $hook Hook the plugin uses.
	 * @param string $how  `strip` in place, or `convert` to a new path and format.
	 */
	public function test_a_rewrite_during_the_upload_keeps_the_markers( string $hook, string $how ): void {
		$this->rewrite_on( $hook, $how );

		$generated = $this->sideload( 'generated.jpg', self::marked( self::GENERATED ) );
		$edited    = $this->sideload( 'edited.jpg', self::marked( self::EDITED ) );
		$plain     = $this->sideload( 'plain.jpg', self::jpeg() );

		$this->assertSame( Status::Generated, $this->repository->detected_status( $generated ) );
		$this->assertSame( Status::Edited, $this->repository->detected_status( $edited ) );
		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $plain ) );

		$analysis = $this->repository->find( $generated );
		$file     = (string) get_attached_file( $generated );
		$this->assertStringEndsWith( 'convert' === $how && 'wp_handle_sideload_prefilter' !== $hook ? '.webp' : '.jpg', $file );
		$this->assertSame( hash_file( 'sha256', $file ), $analysis?->fingerprint?->hash, 'The fingerprint is that of the file now on disk.' );
		$this->assertFalse( Analyzer::create()->is_stale( $generated ), 'Not stale the moment the upload ends.' );
		$this->assertStringContainsString( 'before its file was changed', $this->summary( $generated ) );
		$this->assertStringNotContainsString( 'before its file was changed', $this->summary( $plain ) );

		remove_all_filters( $hook );
		$this->new_request();
		$this->assertSame( Status::Generated, Analyzer::create()->analyse( $generated )->result->status, 'A rescan keeps it.' );
	}

	public function test_an_upload_nobody_rewrites_has_no_note(): void {
		$analyses = &$this->count_analyses();

		$id = $this->sideload( 'kept.jpg', self::marked( self::GENERATED ) );

		$this->assertSame( 1, $analyses[ $id ] ?? 0, 'Analysed once.' );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertStringNotContainsString( 'before its file was changed', $this->summary( $id ) );
	}

	public function test_files_uploaded_in_one_request_never_swap_results(): void {
		$this->rewrite_on( 'wp_handle_upload', 'convert', 20 );

		// Fails after its file was read: refused by another plugin, then by the type check.
		$refuse = static fn( array $file ): array => array_merge( $file, array( 'error' => 'Refused' ) );
		add_filter( 'wp_handle_sideload_prefilter', $refuse );
		$this->assertInstanceOf( WP_Error::class, $this->try_sideload( 'same.jpg', self::marked( self::GENERATED ) ) );
		remove_filter( 'wp_handle_sideload_prefilter', $refuse );
		$this->assertInstanceOf( WP_Error::class, $this->try_sideload( 'same.php', self::marked( self::GENERATED ) ) );

		// Fails after the move, leaving its file name free again.
		$lose = static function ( array $upload ): array {
			wp_delete_file( $upload['file'] );
			return array( 'error' => 'Lost' );
		};
		add_filter( 'wp_handle_upload', $lose );
		$this->assertInstanceOf( WP_Error::class, $this->try_sideload( 'same.jpg', self::marked( self::GENERATED ) ) );
		remove_filter( 'wp_handle_upload', $lose );

		// Another plugin uploads a file of its own while this one is filtered.
		$inner = null;
		$nest  = function ( array $file ) use ( &$inner ): array {
			if ( null === $inner ) {
				$inner = 0;
				$inner = $this->sideload( 'inner.jpg', self::marked( self::EDITED ) );
			}
			return $file;
		};
		add_filter( 'wp_handle_sideload_prefilter', $nest );
		$outer = $this->sideload( 'same.jpg', self::jpeg() );
		remove_filter( 'wp_handle_sideload_prefilter', $nest );
		$last = $this->sideload( 'same.jpg', self::marked( self::GENERATED ) );

		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $outer ) );
		$this->assertSame( Status::Edited, $this->repository->detected_status( (int) $inner ) );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $last ) );
	}

	/**
	 * Markers an image may have before an optimizer rewrites it later.
	 *
	 * @return array<string, array{string, Status, bool}>
	 */
	public static function marked_images(): array {
		return array(
			'generated' => array( self::marked( self::GENERATED ), Status::Generated, true ),
			'edited'    => array( self::marked( self::EDITED ), Status::Edited, true ),
			'review'    => array( F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney' ) ), self::frame() ), Status::Review, false ),
		);
	}

	/**
	 * Decision 3, first row: rewritten later, no sign of a replacement.
	 *
	 * @dataProvider marked_images
	 *
	 * @param string $bytes  Uploaded file.
	 * @param Status $status Its Detected status.
	 * @param bool   $label  Whether the frontend shows its Label.
	 */
	public function test_a_later_rewrite_keeps_the_status_and_the_label( string $bytes, Status $status, bool $label ): void {
		$id = $this->sideload( 'optimized.jpg', $bytes );
		$this->new_request();
		self::overwrite( (string) get_attached_file( $id ), self::jpeg() );
		$this->assertTrue( Analyzer::create()->is_stale( $id ) );

		foreach ( array( 'first', 'second' ) as $scan ) {
			$this->assertSame( $status, Analyzer::create()->analyse( $id, verify: true )->result->status, "$scan analysis" );
			$this->assertSame( $status, $this->repository->detected_status( $id ), "$scan analysis, stored" );
			$this->assertSame( $label, in_array( $this->repository->effective_status( $id ), array( EffectiveStatus::Generated, EffectiveStatus::Edited ), true ) );
			$this->assertFalse( Analyzer::create()->is_stale( $id ) );
		}
		$this->assertStringContainsString( 'before its file was changed', $this->summary( $id ) );
	}

	public function test_a_crop_gives_review_once_analysed_again_even_with_the_old_file_still_there(): void {
		$id = $this->sideload( 'photo.jpg', self::marked( self::GENERATED ) );
		$this->new_request();
		$old = (string) get_attached_file( $id );

		update_attached_file( $id, $this->write( 'photo-e1765000000.jpg', self::jpeg() ) );
		$this->assertFileExists( $old );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ), 'The file that was read has not changed.' );

		foreach ( array( 'first', 'second' ) as $scan ) {
			$this->assertSame( Status::Review, Analyzer::create()->analyse( $id )->result->status, "$scan analysis" );
		}
		$this->assertStringContainsString( 'Earlier result: Generated with AI', $this->summary( $id ) );
	}

	public function test_an_analysed_file_gone_for_another_one_gives_review_and_shows_the_earlier_result(): void {
		$id = $this->sideload( 'moved.jpg', self::marked( self::GENERATED ) );
		$this->new_request();
		$old = (string) get_attached_file( $id );
		$new = $this->write( 'moved.webp', self::webp() );
		wp_delete_file( $old );

		update_attached_file( $id, $new );

		$this->assertSame( Status::Review, $this->repository->detected_status( $id ) );
		$this->assertStringContainsString( 'Earlier result: Generated with AI', $this->summary( $id ) );
		$this->assertStringContainsString( self::GENERATED, $this->summary( $id ), 'The earlier signals stay in the technical details.' );

		$this->assertSame( Status::Review, Analyzer::create()->analyse( $id )->result->status, 'A rescan keeps it.' );
		self::overwrite( $new, self::webp( 'more' ) );
		$this->assertSame( Status::Review, Analyzer::create()->analyse( $id )->result->status, 'So does a rewrite of the new file.' );
		$this->assertStringContainsString( 'Earlier result: Generated with AI', $this->summary( $id ) );

		wp_delete_file( $new );
		$this->assertSame( Status::Error, Analyzer::create()->analyse( $id )->result->status, 'No readable file at all is still an error.' );
	}

	public function test_enable_media_replace_gives_the_new_file_its_own_result(): void {
		$id = $this->sideload( 'replaced.jpg', self::marked( self::GENERATED ) );
		$this->new_request();
		$this->replace_in_place( $id, self::jpeg() );
		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $id ) );
		$this->assertStringNotContainsString( 'before its file was changed', $this->summary( $id ) );

		// The new file's markers are kept too when an optimizer strips them on the way.
		$this->new_request();
		$this->rewrite_on( 'wp_handle_upload', 'strip' );
		$this->rewrite_on( 'wp_generate_attachment_metadata', 'strip' );
		$this->replace_in_place( $id, self::marked( self::EDITED ) );
		$this->assertSame( Status::Edited, $this->repository->detected_status( $id ) );
		$this->assertFalse( Analyzer::create()->is_stale( $id ) );

		// Or convert it, on either hook.
		foreach ( array( 'wp_handle_upload', 'wp_generate_attachment_metadata' ) as $hook ) {
			remove_all_filters( 'wp_handle_upload' );
			remove_all_filters( 'wp_generate_attachment_metadata' );
			$id = $this->sideload( 'replaced.jpg', self::jpeg() );
			$this->new_request();
			$this->rewrite_on( $hook, 'convert' );
			$this->replace_in_place( $id, self::marked( self::GENERATED ) );
			$this->assertStringEndsWith( '.webp', (string) get_attached_file( $id ) );
			$this->assertSame( Status::Generated, $this->repository->detected_status( $id ), $hook );
			$this->assertSame( Status::Generated, Analyzer::create()->analyse( $id )->result->status, "$hook, rescanned" );
		}
	}

	public function test_wp_media_replace_gives_the_new_file_its_own_result(): void {
		$id = $this->sideload( 'cli.jpg', self::marked( self::GENERATED ) );
		$this->new_request();

		// As WP-CLI does: sideload to a new path, delete the old file, point the attachment to the new one.
		$new = $this->sideload_file( 'cli-new.jpg' );
		wp_delete_file( (string) get_attached_file( $id ) );
		update_attached_file( $id, $new );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $new ) );

		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $id ) );
	}

	public function test_a_browser_made_sub_size_is_neither_an_upload_nor_a_replacement(): void {
		$id = $this->sideload( 'client.jpg', self::marked( self::GENERATED ) );
		$this->new_request();
		$before  = $this->repository->find( $id );
		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $id . '/sideload' );

		apply_filters( 'rest_request_before_callbacks', null, array(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the REST server would.
		update_attached_file( $id, $this->sideload_file( 'client-scaled.jpg' ) );
		apply_filters( 'rest_request_after_callbacks', rest_ensure_response( array() ), array(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Same.

		$this->assertEquals( $before, $this->repository->find( $id ) );
	}

	public function test_a_rewrite_while_the_browser_upload_is_finalized_keeps_the_markers(): void {
		$id = $this->sideload( 'final.jpg', self::marked( self::GENERATED ) );
		$this->new_request();
		$this->rewrite_on( 'wp_generate_attachment_metadata', 'convert' );
		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $id . '/finalize' );

		apply_filters( 'rest_request_before_callbacks', null, array(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the REST server would.
		apply_filters( 'wp_generate_attachment_metadata', (array) wp_get_attachment_metadata( $id ), $id, 'update' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as /finalize would.

		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
	}

	/**
	 * What a plugin does to an image large enough for a `-scaled` copy, when,
	 * and the status it must leave.
	 *
	 * @return array<string, array{string, bool, Status}>
	 */
	public static function large_rewrites(): array {
		return array(
			'converted during the upload'               => array( 'convert', false, Status::Generated ),
			'converted during the upload, JPEGs kept'   => array( 'convert, keep', false, Status::Generated ),
			'original removed during the upload'        => array( 'remove', false, Status::Generated ),
			'converted later'                           => array( 'convert', true, Status::Review ),
			'original removed later'                    => array( 'remove', true, Status::Review ),
			'original removed later, metadata not told' => array( 'remove, silent', true, Status::Review ),
		);
	}

	/**
	 * The Original file and its `-scaled` copy change together.
	 *
	 * @dataProvider large_rewrites
	 *
	 * @param string $how    What the plugin does.
	 * @param bool   $later  Whether it does it in a later request.
	 * @param Status $status Expected Detected status.
	 */
	public function test_a_large_image_keeps_its_result_when_its_original_goes( string $how, bool $later, Status $status ): void {
		add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
		$rewrite = function ( array $metadata, int $id ) use ( $how ): array {
			$scaled   = (string) get_attached_file( $id );
			$original = dirname( $scaled ) . '/' . $metadata['original_image'];
			if ( str_starts_with( $how, 'convert' ) ) {
				$metadata['original_image'] = wp_basename( $this->write( wp_basename( $original, '.jpg' ) . '.webp', self::webp( 'original' ) ) );
				update_attached_file( $id, $this->write( wp_basename( $scaled, '.jpg' ) . '.webp', self::webp( 'scaled' ) ) );
			} else {
				self::overwrite( $scaled, self::jpeg() ); // Core's copy may keep the marker: this one was optimized.
			}
			if ( 'convert, keep' !== $how ) {
				array_map( 'wp_delete_file', 'convert' === $how ? array( $original, $scaled ) : array( $original ) );
			}
			if ( 'remove' === $how ) {
				unset( $metadata['original_image'] );
			}
			return $metadata;
		};

		if ( ! $later ) {
			add_filter( 'wp_generate_attachment_metadata', $rewrite, 10, 2 );
		}
		$id = $this->sideload( 'large.jpg', self::large() );
		if ( $later ) {
			$this->assertStringEndsWith( '-scaled.jpg', (string) get_attached_file( $id ) );
			$this->new_request();
			$metadata = (array) wp_get_attachment_metadata( $id );
			if ( 'remove, silent' === $how ) {
				$rewrite( $metadata, $id );
			} else {
				add_filter( 'wp_generate_attachment_metadata', $rewrite, 10, 2 );
				wp_update_attachment_metadata( $id, apply_filters( 'wp_generate_attachment_metadata', $metadata, $id, 'create' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as a thumbnail regeneration would.
			}
		}

		if ( 'remove, silent' !== $how ) {
			$this->assertSame( $status, $this->repository->detected_status( $id ) );
			$this->assertFalse( Analyzer::create()->is_stale( $id ) );
		}
		foreach ( array( 'first', 'second' ) as $scan ) {
			$analysis = Analyzer::create()->analyse( $id );
			$this->assertSame( $status, $analysis->result->status, "$scan scan" );
			$this->assertFalse( $analysis->is_provisional(), 'The result was not read from the processed copy.' );
			$this->assertFalse( Analyzer::create()->is_stale( $id ) );
		}
		$this->assertStringContainsString( Status::Review === $status ? 'Earlier result: Generated with AI' : 'before its file was changed', $this->summary( $id ) );
	}

	/**
	 * Signed images, and whether a plugin that rewrites the pixels copies the manifest.
	 *
	 * @return array<string, array{string, bool, Status}>
	 */
	public static function signed_images(): array {
		return array(
			'generated, manifest stripped' => array( self::GENERATED, false, Status::Generated ),
			'generated, manifest kept'     => array( self::GENERATED, true, Status::Generated ),
			'camera, manifest kept'        => array( 'digitalCapture', true, Status::NoMarker ),
		);
	}

	/**
	 * The verifier would blame the signature for what another plugin did.
	 *
	 * @dataProvider signed_images
	 *
	 * @param string $dst_code Digital Source Type code in the manifest.
	 * @param bool   $kept     Whether the rewrite keeps the manifest.
	 * @param Status $status   Expected Detected status.
	 */
	public function test_the_signature_of_a_rewritten_file_is_never_called_invalid( string $dst_code, bool $kept, Status $status ): void {
		$pass     = $this->mismatching_pass();
		$analyzer = $this->analyzer( $pass );
		$signed   = self::signed( $dst_code );
		$changed  = $kept ? self::signed( $dst_code, 'recompressed' ) : self::jpeg();

		// During the upload, before and after the attachment exists.
		foreach ( array( 'wp_handle_sideload_prefilter', 'wp_handle_upload', 'wp_generate_attachment_metadata' ) as $hook ) {
			$this->new_request( $pass );
			$this->rewrite_on( $hook, 'strip', 10, $changed );
			$id = $this->sideload( 'signed.jpg', $signed );
			remove_all_filters( $hook );
			$this->assert_never_invalid( $id, $status, $analyzer, $pass, $kept || self::GENERATED === $dst_code );
		}

		// In a later request.
		$this->new_request( $pass );
		$id = $this->sideload( 'signed.jpg', $signed );
		$this->assertTrue( $analyzer->signature_pending( $id ), 'An untouched file is still checked.' );
		self::overwrite( (string) get_attached_file( $id ), $changed );
		$analyzer->analyse( $id, verify: true );
		$this->assert_never_invalid( $id, $status, $analyzer, $pass, true );
	}

	public function test_a_replacement_is_given_to_the_signature_verifier_again(): void {
		$pass = $this->mismatching_pass();
		$this->new_request( $pass );
		$id = $this->sideload( 'signed.jpg', self::signed( self::GENERATED ) );
		self::overwrite( (string) get_attached_file( $id ), self::signed( self::GENERATED, 'recompressed' ) );
		$this->analyzer( $pass )->analyse( $id );
		$this->assertFalse( $this->analyzer( $pass )->signature_pending( $id ) );

		$this->new_request( $pass );
		$this->replace_in_place( $id, self::signed( self::GENERATED, 'new image' ) );

		$this->assertTrue( $this->analyzer( $pass )->signature_pending( $id ) );
	}

	public function test_a_path_used_again_never_hands_over_the_result_of_the_file_before(): void {
		$this->rewrite_on( 'wp_handle_upload', 'strip' );
		$lost = $this->sideload_file( 'reused.jpg', self::marked( self::GENERATED ) );
		wp_delete_file( $lost );
		self::overwrite( $lost, F::jpeg( self::frame(), F::segment( 0xFE, 'another image' ) ) );

		$id = $this->insert( $lost );

		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $id ) );
		$this->assertStringNotContainsString( 'before its file was changed', $this->summary( $id ) );
	}

	/**
	 * An image converted to WebP, whose old file name the next upload takes.
	 *
	 * @return array<string, array{string|null, string|null, bool, string, Status}>
	 */
	public static function reused_names(): array {
		$cases = array();
		foreach ( array(
			'other requests' => false,
			'one process'    => true,
		) as $when => $one_process ) {
			foreach ( array( 'regenerated', 'pointed late', 'scanned' ) as $then ) {
				$cases[ "plain, then AI; $when; $then" ] = array( null, self::GENERATED, $one_process, $then, Status::NoMarker );
				$cases[ "AI, then plain; $when; $then" ] = array( self::GENERATED, null, $one_process, $then, Status::Review );
			}
		}

		return $cases;
	}

	/**
	 * A path belongs to an attachment only while WordPress says so (ADR 0011).
	 *
	 * @dataProvider reused_names
	 *
	 * @param string|null $first       Marker of the converted image.
	 * @param string|null $second      Marker of the image that takes its name.
	 * @param bool        $one_process Whether it all happens in one process.
	 * @param string      $then        What makes the plugin look at the first image again.
	 * @param Status      $status      Detected status the first image must have.
	 */
	public function test_an_image_never_takes_the_result_of_the_one_that_now_has_its_old_name( ?string $first, ?string $second, bool $one_process, string $then, Status $status ): void {
		$next = fn() => $one_process ? null : $this->new_request();
		$id   = $this->sideload( 'name.jpg', null === $first ? self::jpeg() : self::marked( $first ) );
		$old  = (string) get_attached_file( $id );
		$new  = $this->write( wp_basename( $old, '.jpg' ) . '.webp', self::webp() );
		$next();
		if ( 'pointed late' !== $then ) {
			update_attached_file( $id, $new );
		}
		wp_delete_file( $old );

		$next();
		$other = $this->sideload( 'name.jpg', null === $second ? self::jpeg() : self::marked( $second ) );
		$this->assertSame( $old, get_attached_file( $other ) );
		touch( $old, time() + 60 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Uploaded a minute later.

		$next();
		if ( 'pointed late' === $then ) {
			update_attached_file( $id, $new );
		}
		if ( 'regenerated' === $then ) {
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $new ) );
		}
		if ( 'scanned' === $then ) {
			$this->assertTrue( Analyzer::create()->is_stale( $id ), 'The default Library scan takes it.' );
		} else {
			$this->assertSame( $status, $this->repository->detected_status( $id ) );
		}

		$this->assert_scans_keep( $id, $status, $new );
		$this->assert_scans_keep( $other, null === $second ? Status::NoMarker : Status::Generated, $old );
	}

	/**
	 * The same for the Original file of a large image.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $one_process Whether it all happens in one process.
	 */
	public function test_a_large_image_never_takes_the_result_of_the_one_that_now_has_its_original_name( bool $one_process ): void {
		add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array' );
		$next     = fn() => $one_process ? null : $this->new_request();
		$id       = $this->sideload( 'large.jpg', self::large( false ) );
		$scaled   = (string) get_attached_file( $id );
		$original = (string) wp_get_original_image_path( $id );
		$new      = $this->write( wp_basename( $original, '.jpg' ) . '.webp', self::webp( 'original' ) );
		$next();
		update_attached_file( $id, $this->write( wp_basename( $scaled, '.jpg' ) . '.webp', self::webp( 'scaled' ) ) );
		$metadata                   = (array) wp_get_attachment_metadata( $id );
		$metadata['original_image'] = wp_basename( $new );
		wp_update_attachment_metadata( $id, $metadata );
		wp_delete_file( $original );
		wp_delete_file( $scaled );

		$next();
		$other = $this->sideload( wp_basename( $original ), self::marked( self::GENERATED ) );
		$this->assertSame( $original, get_attached_file( $other ) );
		touch( $original, time() + 60 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Uploaded a minute later.

		$next();
		apply_filters( 'wp_generate_attachment_metadata', $metadata, $id, 'update' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as a thumbnail regeneration would.

		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $id ) );
		$this->assert_scans_keep( $id, Status::NoMarker, $new );
	}

	public function test_an_upload_that_could_not_be_moved_leaves_nothing_to_the_next_file_with_its_name(): void {
		$path = '';
		$fail = static function ( $move, array $file, string $to ) use ( &$path ) {
			$path = $to;
			wp_mkdir_p( $to ); // In the way of the move.
			return $move;
		};
		add_filter( 'pre_move_uploaded_file', $fail, 10, 3 );
		$this->assertInstanceOf( WP_Error::class, $this->try_sideload( 'unmoved.jpg', self::marked( self::GENERATED ) ) );
		remove_filter( 'pre_move_uploaded_file', $fail );
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.

		wp_upload_bits( 'unmoved.jpg', null, self::jpeg() ); // Fires `wp_handle_upload` alone.
		$this->written[] = $path;
		$id              = $this->insert( $path );

		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $id ) );
		$this->assert_scans_keep( $id, Status::NoMarker, $path );
	}

	/**
	 * `add_attachment` is still part of the upload, and a new mtime alone is
	 * no change.
	 *
	 * @testWith ["strip"]
	 *           ["touch"]
	 *
	 * @param string $how What another plugin does there, before priority 10.
	 */
	public function test_a_rewrite_on_add_attachment_keeps_the_markers( string $how ): void {
		if ( 'touch' === $how ) {
			$this->rewrite_on( 'wp_handle_upload', 'strip' );
		}
		add_action(
			'touch' === $how ? 'wp_insert_attachment_data' : 'add_attachment',
			static function ( $data ) use ( $how ) {
				$path = 'touch' === $how ? wp_get_upload_dir()['path'] . '/early.jpg' : (string) get_attached_file( (int) $data );
				'touch' === $how ? touch( $path, time() + 300 ) : self::overwrite( $path, self::jpeg() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Simulates another plugin.
				return $data;
			},
			5
		);

		$id = $this->sideload( 'early.jpg', self::marked( self::GENERATED ) );

		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assert_scans_keep( $id, Status::Generated, (string) get_attached_file( $id ) );
	}

	public function test_a_file_missing_for_a_while_is_still_known_as_changed(): void {
		$pass = $this->mismatching_pass();
		$this->new_request( $pass );
		$id       = $this->sideload( 'away.jpg', self::signed( self::GENERATED ) );
		$path     = (string) get_attached_file( $id );
		$analyzer = $this->analyzer( $pass );
		self::overwrite( $path, self::signed( self::GENERATED, 'recompressed' ) );
		$analyzer->analyse( $id, verify: true );

		rename( $path, $path . '.away' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulates a storage outage.
		$this->assertSame( Status::Error, $analyzer->analyse( $id, verify: true )->result->status );
		rename( $path . '.away', $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same.

		$analyzer->analyse( $id, verify: true );
		$this->assert_never_invalid( $id, Status::Generated, $analyzer, $pass, true );
	}

	/**
	 * A shared image, the one that replaces it, what an optimizer then does.
	 *
	 * @return array<string, array{string|null, string|null, string|null, bool, Status}>
	 */
	public static function shared_replacements(): array {
		return array(
			'AI, replaced by plain'                       => array( self::GENERATED, null, null, false, Status::NoMarker ),
			'plain, replaced by AI, stripped on upload'   => array( null, self::GENERATED, 'wp_handle_upload', false, Status::Generated ),
			'plain, replaced by AI, stripped on metadata' => array( null, self::GENERATED, 'wp_generate_attachment_metadata', false, Status::Generated ),
			'AI, large, original replaced by plain'       => array( self::GENERATED, null, null, true, Status::NoMarker ),
		);
	}

	/**
	 * Translation plugins create one attachment per language on one file.
	 *
	 * @dataProvider shared_replacements
	 *
	 * @param string|null $before Marker of the shared image.
	 * @param string|null $after  Marker of the new image.
	 * @param string|null $strip  Hook on which an optimizer strips the new image.
	 * @param bool        $large  Whether the attached file is a `-scaled` copy.
	 * @param Status      $status Detected status of every attachment on the file.
	 */
	public function test_a_replacement_reaches_every_attachment_on_the_same_file( ?string $before, ?string $after, ?string $strip, bool $large, Status $status ): void {
		$id      = $this->sideload( 'shared.jpg', null === $before ? self::jpeg() : self::marked( $before ) );
		$path    = (string) get_attached_file( $id );
		$shared  = $this->insert( $path );
		$decided = $this->insert( $path );
		$this->repository->save_manual_choice( $decided, ManualChoice::Edited, 1 );
		if ( $large ) {
			$scaled = $this->write( 'shared-scaled.jpg', self::jpeg() );
			foreach ( array( $id, $shared, $decided ) as $each ) {
				update_attached_file( $each, $scaled );
				wp_update_attachment_metadata( $each, array( 'original_image' => wp_basename( $path ) ) );
			}
		}
		$other  = $this->sideload( 'shared-1.jpg', self::marked( self::EDITED ) );
		$before = $this->repository->find( $other );

		$this->new_request();
		if ( null !== $strip ) {
			$this->rewrite_on( $strip, 'strip' );
		}
		$this->replace_in_place( $id, null === $after ? self::plain( 'new' ) : self::marked( $after ), $path );

		foreach ( array( $id, $shared, $decided ) as $each ) {
			$this->assertSame( $status, $this->repository->detected_status( $each ) );
			$this->assertFalse( Analyzer::create()->is_stale( $each ) );
			$this->assert_scans_keep( $each, $status, $path );
		}
		$this->assertSame( EffectiveStatus::Edited, $this->repository->effective_status( $decided ), 'The Manual choice stays.' );
		$this->assertEquals( $before, $this->repository->find( $other ), 'An attachment on another file is left alone.' );
	}

	/**
	 * How a replacer works, and the hook on which the new file is stripped.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function replacers(): array {
		return array(
			'Enable Media Replace, stripped on upload'   => array( 'emr', 'wp_handle_upload' ),
			'Enable Media Replace, stripped on metadata' => array( 'emr', 'wp_generate_attachment_metadata' ),
			'wp media replace, stripped on upload'       => array( 'cli', 'wp_handle_upload' ),
			'wp media replace, stripped on metadata'     => array( 'cli', 'wp_generate_attachment_metadata' ),
			'only the metadata is saved through core'    => array( 'metadata', 'wp_handle_upload' ),
		);
	}

	/**
	 * Any image older than the plugin, until a scan.
	 *
	 * @dataProvider replacers
	 *
	 * @param string $how   Who replaces the file.
	 * @param string $strip Hook on which an optimizer strips the new file.
	 */
	public function test_a_replacement_of_an_image_never_analysed_keeps_the_markers( string $how, string $strip ): void {
		$id = $this->sideload( 'old.jpg', self::jpeg() );
		$this->forget( $id );
		$this->new_request();
		$this->rewrite_on( $strip, 'strip' );

		$path = (string) get_attached_file( $id );
		if ( 'emr' === $how ) {
			$this->replace_in_place( $id, self::marked( self::GENERATED ) );
		} else {
			$old  = $path;
			$path = $this->sideload_file( 'old-new.jpg', self::marked( self::GENERATED ) );
			wp_delete_file( $old );
			if ( 'cli' === $how ) {
				update_attached_file( $id, $path );
				wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
			} else {
				update_post_meta( $id, '_wp_attached_file', _wp_relative_upload_path( $path ) );
				wp_update_attachment_metadata( $id, array( 'file' => _wp_relative_upload_path( $path ) ) );
			}
		}

		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assert_scans_keep( $id, Status::Generated, $path );
	}

	public function test_a_replacement_of_an_image_never_analysed_reaches_the_others_on_its_file(): void {
		$id   = $this->sideload( 'shared.jpg', self::marked( self::GENERATED ) );
		$path = (string) get_attached_file( $id );
		$copy = $this->insert( $path );
		$this->forget( $copy );
		$this->new_request();

		$saves = $this->record_saves();
		$this->replace_in_place( $copy, self::jpeg() );

		$told = array_map( static fn( array $save ): array => array( $save[0], $save[1]['detected_status'], $save[2]['detected_status'] ?? null ), $saves->getArrayCopy() );
		$this->assertSame( array( array( $copy, 'no_marker', null ), array( $id, 'no_marker', 'generated' ) ), $told, 'Each attachment is told once.' );

		foreach ( array( $id, $copy ) as $each ) {
			$this->assertSame( Status::NoMarker, $this->repository->detected_status( $each ) );
			$this->assert_scans_keep( $each, Status::NoMarker, $path );
		}
	}

	public function test_new_uploads_are_never_taken_for_replacements(): void {
		$lookups = 0;
		add_filter(
			'query',
			static function ( string $query ) use ( &$lookups ): string {
				$lookups += str_contains( $query, 'SELECT DISTINCT f.post_id' ) ? 1 : 0; // Only a Replacement looks for the others on its file.
				return $query;
			}
		);
		$copy      = 0;
		$duplicate = function ( int $id ) use ( &$copy ): void {
			if ( 0 === $copy ) {
				$copy = -1;
				$copy = $this->insert( (string) get_attached_file( $id ) );
				wp_update_attachment_metadata( $copy, array( 'file' => get_post_meta( $id, '_wp_attached_file', true ) ) );
			}
		};
		add_action( 'add_attachment', $duplicate );

		// Classic form, with a duplicate made on the way.
		$_FILES['classic'] = array(
			'name'     => 'classic.jpg',
			'tmp_name' => F::file( self::marked( self::GENERATED ) ),
			'type'     => 'image/jpeg',
			'error'    => 0,
			'size'     => 1,
		);
		$classic           = media_handle_upload(
			'classic',
			0,
			array(),
			array(
				'test_form' => false,
				'action'    => 'wp_handle_mock_upload',
			)
		);
		unset( $_FILES['classic'] );
		$this->assertIsInt( $classic );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $classic ) );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $copy ) );

		// REST, then the block editor with a HEIC that arrives after its JPEG.
		$rest = $this->rest_upload( 'rest.jpg', array() );
		$this->assertFalse( $this->repository->find( $rest )?->is_provisional() );
		$heic = $this->rest_upload(
			'phone.jpg',
			array(
				'generate_sub_sizes' => 'false',
				'convert_format'     => 'true',
			)
		);
		$this->assertTrue( $this->repository->find( $heic )?->is_provisional() );
		$this->new_request();
		$sideload = new WP_REST_Request( 'POST', '/wp/v2/media/' . $heic . '/sideload' );
		apply_filters( 'rest_request_before_callbacks', null, array(), $sideload ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the REST server would.
		$source = $this->sideload_file( 'phone-source.jpg', self::marked( self::GENERATED ) );
		apply_filters( 'rest_request_after_callbacks', rest_ensure_response( array() ), array(), $sideload ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Same.
		$metadata = array_merge( (array) wp_get_attachment_metadata( $heic ), array( 'source_image' => wp_basename( $source ) ) );
		wp_update_attachment_metadata( $heic, apply_filters( 'wp_generate_attachment_metadata', $metadata, $heic, 'update' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as /finalize would.
		$this->assertSame( Status::Generated, $this->repository->detected_status( $heic ) );

		// A file that is no image has no Analysis, and gets none when its metadata is saved.
		$document = wp_insert_attachment( array( 'post_mime_type' => 'application/pdf' ), $this->sideload_file( 'document.jpg' ) );
		wp_update_attachment_metadata( $document, array( 'file' => 'document.jpg' ) );
		$this->assertNull( $this->repository->find( $document ) );

		$this->assertSame( 0, $lookups );
	}

	public function test_a_failed_search_for_shared_attachments_never_blocks_the_replacement(): void {
		$id = $this->sideload( 'shared.jpg', self::marked( self::GENERATED ) );
		$this->new_request();
		$fail = static function ( string $query ): string {
			if ( str_contains( $query, 'original_image' ) ) {
				throw new \RuntimeException( 'Query failure' );
			}
			return $query;
		};
		add_filter( 'query', $fail );
		$this->replace_in_place( $id, self::jpeg() );
		remove_filter( 'query', $fail );

		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $id ) );
		$this->assertFalse( Analyzer::create()->is_stale( $id ) );
	}

	/**
	 * What comes back after the file was missing, and the status it must give.
	 *
	 * @return array<string, array{string, Status}>
	 */
	public static function returns(): array {
		return array(
			'the same file'          => array( 'same', Status::Generated ),
			'another path'           => array( 'moved', Status::Review ),
			'a replacement'          => array( 'replaced', Status::NoMarker ),
			'the attached file meta' => array( 'meta', Status::Generated ),
		);
	}

	/**
	 * A missing file is an `error`, but what was known of the image is not lost.
	 *
	 * @dataProvider returns
	 *
	 * @param string $what   What comes back.
	 * @param Status $status Detected status then.
	 */
	public function test_a_missing_file_is_an_error_until_one_is_back( string $what, Status $status ): void {
		$id    = $this->sideload( 'volume.jpg', self::marked( self::GENERATED ) );
		$path  = (string) get_attached_file( $id );
		$meta  = get_post_meta( $id, '_wp_attached_file', true );
		$plain = self::jpeg();
		$this->new_request();
		self::overwrite( $path, $plain );
		Analyzer::create()->analyse( $id );
		$scanner = LibraryScanner::create( Analyzer::create(), $this->repository );
		$errors  = $scanner->count( ScanScope::Errors );

		if ( 'meta' === $what ) {
			assert( $id > 0 );
			delete_post_meta( $id, '_wp_attached_file' );
		} else {
			wp_delete_file( $path );
		}
		$this->assertSame( 'meta' !== $what, Analyzer::create()->is_stale( $id ) );
		foreach ( array( 'first', 'second', 'third' ) as $scan ) {
			$this->assertSame( Status::Error, Analyzer::create()->analyse( $id, verify: true )->result->status, "$scan scan" );
			$this->assertSame( EffectiveStatus::Error, $this->repository->effective_status( $id ), 'So no Label.' );
			$this->assertFalse( Analyzer::create()->is_stale( $id ), 'Nothing to read yet.' );
		}
		$this->assertStringContainsString( 'Earlier result: Generated with AI', $this->summary( $id ) );
		$this->assertStringNotContainsString( 'before its file was changed', $this->summary( $id ) );
		$this->assertSame( $errors + 1, $scanner->count( ScanScope::Errors ) );
		$filtered = array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'fields'      => 'ids',
			'meta_query'  => MediaList::meta_query( EffectiveStatus::Error ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The filter under test.
		);
		$this->assertContains( $id, get_posts( $filtered ) );

		$this->new_request();
		if ( 'meta' === $what ) {
			update_post_meta( $id, '_wp_attached_file', $meta );
		} elseif ( 'moved' === $what ) {
			$path = dirname( $path ) . '/volume.webp';
			update_attached_file( $id, $path ); // Before the file is written.
			$this->assertSame( Status::Error, $this->repository->detected_status( $id ) );
			self::overwrite( $path, self::webp() );
		} elseif ( 'replaced' === $what ) {
			$this->replace_in_place( $id, $plain );
		} else {
			self::overwrite( $path, $plain );
		}

		$this->assertSame( 'replaced' !== $what, Analyzer::create()->is_stale( $id ), 'The default scan takes it.' );
		$this->assertContains( $id, 'replaced' === $what ? array( $id ) : $scanner->ids_after( ScanScope::Errors, $id - 1, 1 ) );
		$this->assert_scans_keep( $id, $status, $path );
		$this->assertSame( $errors, $scanner->count( ScanScope::Errors ) );
		$this->assertStringNotContainsString( 'cannot be read', $this->summary( $id ) );
	}

	public function test_a_converter_that_moves_the_attachment_before_writing_the_file_gives_review(): void {
		$id   = $this->sideload( 'order.jpg', self::marked( self::GENERATED ) );
		$path = (string) get_attached_file( $id );
		$new  = dirname( $path ) . '/order.webp';
		$this->new_request();

		wp_delete_file( $path );
		update_attached_file( $id, $new );
		$this->assertSame( Status::Error, $this->repository->detected_status( $id ) );
		$this->write( 'order.webp', self::webp() );

		$this->assertTrue( Analyzer::create()->is_stale( $id ) );
		$this->assert_scans_keep( $id, Status::Review, $new );

		// The same for what `review` remembers.
		wp_delete_file( $new );
		$this->assertSame( Status::Error, Analyzer::create()->analyse( $id )->result->status );
		self::overwrite( $new, self::webp() );
		$this->assert_scans_keep( $id, Status::Review, $new );
		$this->assertStringContainsString( 'Earlier result: Generated with AI', $this->summary( $id ) );
	}

	public function test_a_manual_choice_made_while_the_file_is_missing_stays(): void {
		$id   = $this->sideload( 'choice.jpg', self::marked( self::GENERATED ) );
		$path = (string) get_attached_file( $id );
		wp_delete_file( $path );
		Analyzer::create()->analyse( $id );
		$this->repository->save_manual_choice( $id, ManualChoice::NotAi, 1 );
		$this->assertSame( EffectiveStatus::NotAi, $this->repository->effective_status( $id ) );

		self::overwrite( $path, self::jpeg() );

		$this->assert_scans_keep( $id, Status::Generated, $path );
		$this->assertSame( EffectiveStatus::NotAi, $this->repository->effective_status( $id ) );
	}

	public function test_an_attachment_whose_file_is_set_on_add_attachment_is_analysed_then(): void {
		$path = $this->write( 'late.jpg', self::marked( self::GENERATED ) );
		$seen = array();
		add_action(
			'add_attachment',
			function ( int $id ) use ( $path, &$seen ): void {
				$seen[] = $this->repository->detected_status( $id );
				update_attached_file( $id, $path );
			},
			5
		);

		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ) );

		$this->assertSame( array( Status::NotScanned ), $seen, 'No error for a file that is still to come.' );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
	}

	public function test_an_attachment_whose_file_is_written_to_post_meta_is_analysed_with_its_metadata(): void {
		$path     = $this->write( 'imported.jpg', self::marked( self::GENERATED ) );
		$analyses = &$this->count_analyses();

		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $id, '_wp_attached_file', _wp_relative_upload_path( $path ) );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
		$saved = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $saved, '_wp_attached_file', _wp_relative_upload_path( $path ) );
		wp_update_attachment_metadata( $saved, array( 'file' => _wp_relative_upload_path( $path ) ) );
		$never = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata( $never, array() );

		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertSame( 1, $analyses[ $id ] ?? 0, 'Analysed once.' );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $saved ), 'Metadata only saved, never generated.' );
		$this->assertSame( 1, $analyses[ $saved ] ?? 0, 'Analysed once, metadata only saved.' );
		$this->assertSame( Status::NotScanned, $this->repository->detected_status( $never ), 'No error for a file that never came.' );
	}

	public function test_every_attachment_created_on_the_uploaded_file_gets_its_result(): void {
		$this->rewrite_on( 'wp_handle_upload', 'strip' );
		$copy      = 0;
		$duplicate = function ( int $id ) use ( &$copy ): void {
			if ( 0 === $copy ) {
				$copy = -1;
				$copy = $this->insert( (string) get_attached_file( $id ) );
			}
		};
		add_action( 'add_attachment', $duplicate, 5 );

		$id = $this->sideload( 'translated.jpg', self::marked( self::GENERATED ) );

		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $copy ) );
	}

	public function test_the_upload_ends_with_its_metadata_in_a_long_process(): void {
		$id   = $this->sideload( 'import.jpg', self::marked( self::GENERATED ) );
		$path = (string) get_attached_file( $id );

		self::overwrite( $path, self::marked( self::EDITED ) );
		update_attached_file( $id, $path );

		$this->assertSame( Status::Edited, $this->repository->detected_status( $id ) );
	}

	public function test_an_upload_on_one_site_says_nothing_of_the_same_id_on_another(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$uploads = new UploadReads();
		$uploads->uploading( 7 );
		switch_to_blog( self::factory()->blog->create() );
		$elsewhere = $uploads->is_uploading( 7 );
		restore_current_blog();

		$this->assertFalse( $elsewhere );
		$this->assertTrue( $uploads->is_uploading( 7 ) );
	}

	/**
	 * When a translation plugin points an existing attachment at the upload.
	 *
	 * @return array<string, array{string}>
	 */
	public static function pointings(): array {
		return array(
			'after the upload, once optimized'           => array( 'after' ),
			'during the upload, before the optimizer'    => array( 'during' ),
			'after the upload moved to a converted copy' => array( 'converted' ),
		);
	}

	/**
	 * The attachment takes the Analysis of the one the file was uploaded for,
	 * follows it until that upload ends, and only while it is about this file.
	 *
	 * @dataProvider pointings
	 *
	 * @param string $when When the attachment is pointed at the uploaded file.
	 */
	public function test_an_attachment_pointed_at_a_file_uploaded_for_another_takes_its_analysis( string $when ): void {
		$other = $this->sideload( 'language.jpg', self::jpeg() );
		$this->new_request();
		if ( 'converted' === $when ) {
			add_filter(
				'wp_generate_attachment_metadata',
				function ( array $metadata, int $id ): array {
					update_attached_file( $id, $this->write( wp_basename( (string) get_attached_file( $id ), '.jpg' ) . '.webp', self::webp() ) ); // The JPEG stays on disk.
					return $metadata;
				},
				10,
				2
			);
		} else {
			$this->rewrite_on( 'wp_generate_attachment_metadata', 'strip' );
		}
		if ( 'during' === $when ) {
			add_filter(
				'wp_generate_attachment_metadata',
				static function ( array $metadata, int $id ) use ( $other ): array {
					update_attached_file( $other, (string) get_attached_file( $id ) );
					return $metadata;
				},
				5,
				2
			);
		}

		$id   = $this->sideload( 'translated.jpg', self::marked( self::GENERATED ) );
		$path = 'converted' === $when ? (string) preg_replace( '/\.webp$/', '.jpg', (string) get_attached_file( $id ) ) : (string) get_attached_file( $id );
		if ( 'during' !== $when ) {
			update_attached_file( $other, $path );
		}

		$this->assertSame( Status::Generated, $this->repository->detected_status( $other ) );
		$this->assertSame( _wp_relative_upload_path( $path ), $this->repository->find( $other )?->file, 'An Analysis of this very file.' );
		$this->assertFalse( Analyzer::create()->is_stale( $other ), 'It followed the upload to its end.' );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assert_scans_keep( $other, Status::Generated, $path );
	}

	public function test_a_conversion_while_the_metadata_is_saved_is_still_part_of_the_upload(): void {
		$this->rewrite_on( 'wp_update_attachment_metadata', 'convert' );

		$id = $this->sideload( 'saved.jpg', self::marked( self::GENERATED ) );

		$this->assertStringEndsWith( '.webp', (string) get_attached_file( $id ) );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertSame( Status::Generated, Analyzer::create()->analyse( $id )->result->status, 'A rescan keeps it.' );
	}

	/**
	 * Makes an image one that was never analysed, as before the plugin was installed.
	 *
	 * @param int $id Attachment ID.
	 */
	private function forget( int $id ): void {
		assert( $id > 0 );
		foreach ( AnalysisRepository::META_KEYS as $key ) {
			delete_post_meta( $id, $key );
		}
		$this->assertNull( $this->repository->find( $id ) );
	}

	/**
	 * Uploads a plain JPEG through `POST /wp/v2/media`.
	 *
	 * @param string                $name   File name.
	 * @param array<string, string> $fields Body fields.
	 */
	private function rest_upload( string $name, array $fields ): int {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertIsInt( $user );
		wp_set_current_user( $user );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}

		$request = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$request->set_header( 'Content-Type', 'image/jpeg' );
		$request->set_header( 'Content-Disposition', 'attachment; filename=' . $name );
		$request->set_body( self::jpeg() );
		$request->set_body_params( $fields );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status() );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Two scans give $status, read from $path.
	 *
	 * @param int    $id     Attachment ID.
	 * @param Status $status Expected Detected status.
	 * @param string $path   File the Analysis must be about.
	 */
	private function assert_scans_keep( int $id, Status $status, string $path ): void {
		foreach ( array( 'first', 'second' ) as $scan ) {
			$analysis = Analyzer::create()->analyse( $id );
			$this->assertSame( $status, $analysis->result->status, "$scan scan" );
			$this->assertSame( _wp_relative_upload_path( $path ), $analysis->file );
			$this->assertFalse( Analyzer::create()->is_stale( $id ) );
		}
	}

	/**
	 * Runs the cron event and a scan on a rewritten image, and checks that
	 * neither judged its signature.
	 *
	 * @param int           $id       Attachment ID.
	 * @param Status        $status   Expected Detected status.
	 * @param Analyzer      $analyzer Analyzer with $pass.
	 * @param SignaturePass $pass     Signature verifier pass.
	 * @param bool          $embedded Whether the result still has a manifest.
	 */
	private function assert_never_invalid( int $id, Status $status, Analyzer $analyzer, SignaturePass $pass, bool $embedded ): void {
		do_action( SignaturePass::HOOK, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own cron event.
		$analyzer->analyse( $id, verify: true );

		$result = $this->repository->find( $id )?->result;
		$this->assertSame( $status, $result?->status );
		$this->assertNotSame( SignatureState::Invalid, $result->signature_state );
		$this->assertFalse( $analyzer->signature_pending( $id ), 'A scan does not pick it up for ever.' );
		if ( $embedded && C2paPresence::Embedded === $result->c2pa_presence ) {
			$this->assertSame( SignaturePass::SKIPPED, $pass->state( $id )['state'] ?? null );
			$this->assertStringContainsString( 'the signature of its Content Credentials could not be checked', $this->summary( $id ) );
		}
	}

	/**
	 * A pass whose verifier finds that the pixels do not match the manifest.
	 */
	private function mismatching_pass(): SignaturePass {
		$verifier = new class() implements SignatureVerifier {
			/**
			 * What a verifier says of a rewritten file that kept its manifest.
			 *
			 * @param string $file_path File to check.
			 */
			public function verify( string $file_path ): SignatureCheck {
				unset( $file_path );
				return new SignatureCheck( SignatureState::Invalid, false, array( 'assertion.dataHash.mismatch' ), 'c2patool 0.29.1' );
			}
		};

		return new SignaturePass( $this->repository, static fn(): SignatureVerifier => $verifier, static fn(): int => time() );
	}

	/**
	 * A JPEG with an embedded C2PA store.
	 *
	 * @param string $dst_code Digital Source Type code in the manifest.
	 * @param string $pixels   Stands for the image data.
	 */
	private static function signed( string $dst_code, string $pixels = 'original' ): string {
		return F::jpeg( ...array_merge( C::jpeg_segments( C::store_with( F::DST_URI . $dst_code ) ), array( self::frame(), F::segment( 0xFE, $pixels ) ) ) );
	}

	/**
	 * A JPEG above core's 2560 px threshold, so a `-scaled` copy is made.
	 *
	 * @param bool $marked Whether it has an AI marker.
	 */
	private static function large( bool $marked = true ): string {
		$image = imagecreatetruecolor( 2600, 200 );
		ob_start();
		imagejpeg( $image );
		$bytes = (string) ob_get_clean();

		return ! $marked ? $bytes : "\xFF\xD8" . F::jpeg_exif( F::tiff( 'Camera' ) ) . F::jpeg_xmp( F::xmp( self::GENERATED ) ) . substr( $bytes, 2 );
	}

	/**
	 * Creates an attachment on a file already in the uploads directory.
	 *
	 * @param string $path File.
	 */
	private function insert( string $path ): int {
		$id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ), $path );
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Counts the Analyses stored from now on, by attachment.
	 *
	 * @return array<int, int>
	 */
	private function &count_analyses(): array {
		$counts = array();
		add_filter(
			'update_post_metadata',
			static function ( $check, $id, $key ) use ( &$counts ) {
				if ( AnalysisCodec::ANALYSED_AT === $key ) {
					$counts[ $id ] = ( $counts[ $id ] ?? 0 ) + 1;
				}

				return $check;
			},
			10,
			3
		);

		return $counts;
	}

	/**
	 * Starts a new request: hooks that remember nothing of earlier uploads.
	 *
	 * @param SignaturePass|null $pass Signature verifier pass.
	 */
	private function new_request( ?SignaturePass $pass = null ): void {
		global $wp_filter;
		foreach ( $wp_filter as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof UploadHooks ) {
						remove_filter( (string) $name, array( $function[0], (string) $function[1] ), $priority );
					}
				}
			}
		}

		( new UploadHooks( $this->analyzer( $pass ) ) )->register();
	}

	/**
	 * An analyzer with the PHP detector.
	 *
	 * @param SignaturePass|null $pass Signature verifier pass.
	 */
	private function analyzer( ?SignaturePass $pass ): Analyzer {
		return new Analyzer( $this->repository, static fn(): Detector => DetectorFactory::php_detector(), $pass );
	}

	/**
	 * The read-only section of an image.
	 *
	 * @param int $id Attachment ID.
	 */
	private function summary( int $id ): string {
		return ( new AnalysisPanel( $this->repository ) )->summary( $id );
	}

	/**
	 * Adds a plugin that strips the file's metadata on $hook.
	 *
	 * @param string      $hook     Upload or metadata hook.
	 * @param string      $how      `strip` in place, or `convert` to a new path and format.
	 * @param int         $priority Hook priority.
	 * @param string|null $bytes    What `strip` writes; a plain JPEG when null.
	 */
	private function rewrite_on( string $hook, string $how, int $priority = 10, ?string $bytes = null ): void {
		add_filter(
			$hook,
			function ( array $data, $id = null ) use ( $hook, $how, $bytes ): array {
				$metadata = str_ends_with( $hook, '_attachment_metadata' );
				$key      = str_ends_with( $hook, '_prefilter' ) ? 'tmp_name' : 'file';
				$path     = $metadata ? (string) get_attached_file( (int) $id ) : ( $data[ $key ] ?? null );
				if ( null === $path || str_ends_with( $path, '.webp' ) ) {
					return $data; // The upload already failed, or the file is already converted.
				}
				if ( 'strip' === $how ) {
					self::overwrite( $path, $bytes ?? self::jpeg() );
					return $data;
				}

				if ( 'tmp_name' === $key ) {
					$data['tmp_name'] = F::file( self::jpeg() );
				} else {
					$new             = (string) preg_replace( '/\.jpg$/', '.webp', $path );
					$this->written[] = $new;
					self::overwrite( $new, self::webp() );
					if ( $metadata ) {
						update_attached_file( (int) $id, $new );
					} else {
						$data['file'] = $new;
						$data['type'] = 'image/webp';
					}
				}
				wp_delete_file( $path );

				return $data;
			},
			$priority,
			2
		);
	}

	/**
	 * Replaces an attachment's file under the same name with the hooks Enable
	 * Media Replace fires, in its order: it copies the upload itself, and
	 * `wp_handle_upload` comes only after `update_attached_file`.
	 *
	 * @param int         $id    Attachment ID.
	 * @param string      $bytes New file.
	 * @param string|null $path  File replaced; the attached one when null.
	 */
	private function replace_in_place( int $id, string $bytes, ?string $path = null ): void {
		$path = $path ?? (string) get_attached_file( $id );
		$file = array(
			'name'     => 'new.jpg',
			'tmp_name' => F::file( $bytes ),
			'error'    => 0,
		);
		$file = apply_filters( 'wp_handle_upload_prefilter', $file ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as a replacer does.
		self::overwrite( $path, (string) file_get_contents( $file['tmp_name'] ), 300 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
		update_attached_file( $id, $path );
		$upload = array(
			'file' => $path,
			'url'  => (string) wp_get_attachment_url( $id ),
			'type' => 'image/jpeg',
		);
		$upload = apply_filters( 'wp_handle_upload', $upload, 'sideload' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Same.
		if ( $path !== $upload['file'] ) {
			$path = $upload['file'];
			update_attached_file( $id, $path );
		}
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );
	}

	/**
	 * Uploads $bytes through `media_handle_sideload()`.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Content.
	 */
	private function sideload( string $name, string $bytes ): int {
		$id = $this->try_sideload( $name, $bytes );
		$this->assertIsInt( $id );
		$this->written[] = (string) get_attached_file( $id );

		return $id;
	}

	/**
	 * Puts a JPEG through `wp_handle_sideload()`, without an attachment.
	 *
	 * @param string      $name  File name.
	 * @param string|null $bytes Content; a plain JPEG when null.
	 * @return string Its path.
	 */
	private function sideload_file( string $name, ?string $bytes = null ): string {
		$file   = array(
			'name'     => $name,
			'tmp_name' => F::file( $bytes ?? self::jpeg() ),
		);
		$upload = wp_handle_sideload( $file, array( 'test_form' => false ) );
		$path   = $upload['file'] ?? '';
		$this->assertFileExists( $path );
		$this->written[] = $path;

		return $path;
	}

	/**
	 * Uploads $bytes, which may fail.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Content.
	 */
	private function try_sideload( string $name, string $bytes ): int|WP_Error {
		return media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => F::file( $bytes ),
			)
		);
	}

	/**
	 * Writes a file into the current uploads directory.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Content.
	 */
	private function write( string $name, string $bytes ): string {
		$path = trailingslashit( wp_get_upload_dir()['path'] ) . $name;
		self::overwrite( $path, $bytes );
		$this->written[] = $path;

		return $path;
	}

	/**
	 * Writes $bytes over $path, with an mtime of its own.
	 *
	 * @param string $path  File.
	 * @param string $bytes New content.
	 * @param int    $later Seconds added to the mtime.
	 */
	private static function overwrite( string $path, string $bytes, int $later = 60 ): void {
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulates another plugin.
		touch( $path, time() + $later ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Same.
	}

	/**
	 * A WebP with no metadata.
	 *
	 * @param string $data Image data.
	 */
	private static function webp( string $data = 'data' ): string {
		return F::webp( F::riff_chunk( 'VP8 ', $data ) );
	}

	/**
	 * A JPEG with no metadata but a comment, so its content is its own.
	 *
	 * @param string $comment Comment.
	 */
	private static function plain( string $comment ): string {
		return F::jpeg( self::frame(), F::segment( 0xFE, $comment ) );
	}

	/**
	 * A JPEG with an XMP Digital Source Type, after an Exif segment: PHP's
	 * exif_read_data() warns on an XMP-only APP1.
	 *
	 * @param string $dst_code Digital Source Type code.
	 */
	private static function marked( string $dst_code ): string {
		return F::jpeg( F::jpeg_exif( F::tiff( 'Camera' ) ), F::jpeg_xmp( F::xmp( $dst_code ) ), self::frame() );
	}

	/**
	 * The frame header of a 1×1 JPEG.
	 */
	private static function frame(): string {
		return F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" );
	}
}
