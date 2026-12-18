<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\AnalysisPanel;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Analysis\DetectorFactory;
use AiMediaInspector\Analysis\SignaturePass;
use AiMediaInspector\Analysis\UploadHooks;
use AiMediaInspector\Detection\Detector;
use AiMediaInspector\Detection\SignatureVerifier;
use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\SignatureCheck;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Tests\Fixtures\C2paFixtures as C;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Markers kept when another plugin rewrites the file (#61): small callbacks
 * stand in for the plugins that convert, resize, optimize or replace.
 */
final class RewrittenUploadTest extends WP_UnitTestCase {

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

	public function test_a_weaker_marker_left_by_a_rewrite_during_the_upload_does_not_replace_the_result(): void {
		add_filter(
			'wp_handle_upload',
			static function ( array $upload ): array {
				self::overwrite( $upload['file'], F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney' ) ), self::frame() ) );
				return $upload;
			}
		);

		$id = $this->sideload( 'weaker.jpg', self::marked( self::GENERATED ) );

		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertSame( Status::Generated, Analyzer::create()->analyse( $id )->result->status, 'A rescan of the same file keeps it.' );
	}

	public function test_an_upload_nobody_rewrites_has_no_note(): void {
		$id = $this->sideload( 'kept.jpg', self::marked( self::GENERATED ) );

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

	public function test_a_rewritten_file_with_its_own_marker_gets_its_own_result(): void {
		$id = $this->sideload( 'own.jpg', self::marked( self::GENERATED ) );
		$this->new_request();
		self::overwrite( (string) get_attached_file( $id ), self::jpeg() );
		Analyzer::create()->analyse( $id );

		self::overwrite( (string) get_attached_file( $id ), self::marked( self::EDITED ), 120 );
		Analyzer::create()->analyse( $id );

		$this->assertSame( Status::Edited, $this->repository->detected_status( $id ) );
		$this->assertStringNotContainsString( 'before its file was changed', $this->summary( $id ) );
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

	public function test_the_signature_of_a_rewritten_file_is_never_called_invalid(): void {
		$verifier = new class() implements SignatureVerifier {
			/**
			 * What a verifier would say of a rewritten file that kept its manifest.
			 *
			 * @param string $file_path File to check.
			 */
			public function verify( string $file_path ): SignatureCheck {
				unset( $file_path );
				return new SignatureCheck( SignatureState::Invalid, false, array( 'assertion.dataHash.mismatch' ), 'c2patool 0.29.1' );
			}
		};
		$pass     = new SignaturePass( $this->repository, static fn(): SignatureVerifier => $verifier, static fn(): int => time() );
		$this->new_request( $pass );
		$this->rewrite_on( 'wp_generate_attachment_metadata', 'strip' );

		$id       = $this->sideload( 'signed.jpg', F::jpeg( ...array_merge( C::jpeg_segments( C::store_with( F::DST_URI . self::GENERATED ) ), array( self::frame() ) ) ) );
		$analyzer = $this->analyzer( $pass );
		do_action( SignaturePass::HOOK, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own cron event.
		$analyzer->analyse( $id, verify: true );

		$result = $this->repository->find( $id )?->result;
		$this->assertSame( SignatureState::NotVerified, $result?->signature_state );
		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( SignaturePass::SKIPPED, $pass->state( $id )['state'] ?? null );
		$this->assertFalse( $analyzer->signature_pending( $id ), 'A scan does not pick it up for ever.' );
		$this->assertStringContainsString( 'its signature could not be checked', $this->summary( $id ) );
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

		( new UploadHooks( $this->analyzer( $pass ), $this->repository ) )->register();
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
	 * @param string $hook     Upload or metadata hook.
	 * @param string $how      `strip` in place, or `convert` to a new path and format.
	 * @param int    $priority Hook priority.
	 */
	private function rewrite_on( string $hook, string $how, int $priority = 10 ): void {
		add_filter(
			$hook,
			function ( array $data, $id = null ) use ( $hook, $how ): array {
				$metadata = 'wp_generate_attachment_metadata' === $hook;
				$key      = str_ends_with( $hook, '_prefilter' ) ? 'tmp_name' : 'file';
				$path     = $metadata ? (string) get_attached_file( (int) $id ) : ( $data[ $key ] ?? null );
				if ( null === $path ) {
					return $data; // The upload already failed.
				}
				if ( 'strip' === $how ) {
					self::overwrite( $path, self::jpeg() );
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
	 * @param int    $id    Attachment ID.
	 * @param string $bytes New file.
	 */
	private function replace_in_place( int $id, string $bytes ): void {
		$path = (string) get_attached_file( $id );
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
		apply_filters( 'wp_handle_upload', $upload, 'sideload' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Same.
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
	 * Puts a plain JPEG through `wp_handle_sideload()`, without an attachment.
	 *
	 * @param string $name File name.
	 * @return string Its path.
	 */
	private function sideload_file( string $name ): string {
		$file   = array(
			'name'     => $name,
			'tmp_name' => F::file( self::jpeg() ),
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
