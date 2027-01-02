<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Admin\AnalysisPanel;
use Imprinta\Analysis\Analyzer;
use Imprinta\Detection\PhpDetector;
use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\Status;
use Imprinta\Storage\AnalysisCodec;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Tests\Fixtures\FixtureFactory as F;
use RuntimeException;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Analysis on upload, storage, staleness and remote storage, inside WordPress.
 */
final class UploadAnalysisTest extends WP_UnitTestCase {

	use RecordsSaves;

	/**
	 * Stored Analyses.
	 *
	 * @var AnalysisRepository
	 */
	private AnalysisRepository $repository;

	/**
	 * Analyzer with the PHP detector.
	 *
	 * @var Analyzer
	 */
	private Analyzer $analyzer;

	/**
	 * Files written into the uploads directory by a test.
	 *
	 * @var list<string>
	 */
	private array $written = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$this->repository = new AnalysisRepository();
		$this->analyzer   = Analyzer::create();
	}

	public function tear_down(): void {
		foreach ( $this->written as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
		}
		F::remove_files();
		parent::tear_down();
	}

	public function test_form_upload_is_analysed_and_stores_file_hash_version_and_date(): void {
		$id = $this->upload( 'generated.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );

		$analysis = $this->repository->find( $id );

		$this->assertNotNull( $analysis );
		$this->assertSame( Status::Generated, $analysis->result->status );
		$this->assertSame( get_post_meta( $id, '_wp_attached_file', true ), $analysis->file );
		$this->assertSame( hash_file( 'sha256', (string) get_attached_file( $id ) ), $analysis->fingerprint?->hash );
		$this->assertSame( \Imprinta\VERSION, $analysis->result->detector_version );
		$this->assertSame( PhpDetector::RULES_VERSION, $analysis->result->rules_version );
		$this->assertSame( PhpDetector::RULES_VERSION, get_post_meta( $id, AnalysisCodec::RULES_VERSION, true ) );
		$this->assertFalse( $analysis->is_provisional() );
	}

	public function test_an_analysis_stored_without_a_rules_version_shows_it_as_unknown_and_is_not_stale(): void {
		$id = $this->upload( 'legacy.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );
		assert( $id > 0 );
		delete_post_meta( $id, AnalysisCodec::RULES_VERSION );

		$analysis = $this->repository->find( $id );

		$this->assertNotNull( $analysis );
		$this->assertNull( $analysis->result->rules_version );
		$this->assertFalse( $this->analyzer->is_stale( $id ) );
		$this->assertStringContainsString( 'Rules version: unknown', ( new AnalysisPanel( $this->repository ) )->summary( $id ) );
	}

	public function test_rest_and_sideload_uploads_are_analysed_and_final(): void {
		$rest_id  = $this->rest_upload( 'rest.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );
		$plain_id = $this->rest_upload( 'rest-plain.jpg', self::jpeg( null ) );

		$tmp      = F::file( self::jpeg( 'compositeWithTrainedAlgorithmicMedia' ) );
		$sideload = array(
			'name'     => 'sideload.jpg',
			'tmp_name' => $tmp,
		);
		$side_id  = media_handle_sideload( $sideload );
		$this->assertIsInt( $side_id );
		$this->written[] = (string) get_attached_file( $side_id );

		$this->assertSame( Status::Generated, $this->repository->detected_status( $rest_id ) );
		$this->assertSame( Status::Edited, $this->repository->detected_status( $side_id ) );
		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $plain_id ) );
		$this->assertFalse( $this->repository->find( $plain_id )?->is_provisional(), 'Without generate_sub_sizes in the body a no_marker is final.' );
	}

	public function test_queue_upload_with_no_marker_is_provisional_until_finalize_without_source_image(): void {
		$saves = $this->record_saves();
		// Another plugin adds an attachment of its own on the same file.
		$extra = 0;
		$add   = static function ( int $id ) use ( &$extra, &$add ): void {
			remove_action( 'add_attachment', $add );
			$extra = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ), (string) get_attached_file( $id ) );
		};
		add_action( 'add_attachment', $add );
		$plain = $this->rest_upload( 'client.jpg', self::jpeg( null ), array( 'generate_sub_sizes' => 'false' ) );
		$told  = $saves->getArrayCopy();
		$this->assertSame( array( $plain, $extra ), array_column( $told, 0 ), 'One call for each attachment.' );
		$this->assertSame( array( true, 'provisional', null ), array( $told[0][1]['provisional'], $told[0][1]['effective_status'], $told[0][2] ), 'Never announced as a final no_marker.' );
		$this->assertFalse( $told[1][1]['provisional'], 'Only the attachment of the request waits for /finalize.' );

		$ai = $this->rest_upload(
			'client-ai.jpg',
			self::jpeg( 'trainedAlgorithmicMedia' ),
			array(
				'generate_sub_sizes' => 'true',
				'convert_format'     => 'true',
			)
		);

		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $plain ) );
		$this->assertTrue( $this->repository->find( $plain )?->is_provisional(), 'Never a final no_marker before /finalize.' );
		$this->assertTrue( $this->analyzer->analyse( $plain )->is_provisional(), 'Analysing again keeps it provisional.' );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $ai ) );
		$this->assertFalse( $this->repository->find( $ai )?->is_provisional(), 'A marker found is final, convert_format or not.' );

		$saves = $this->record_saves();
		$this->finalize( $plain, (array) wp_get_attachment_metadata( $plain ) );
		$this->assertCount( 1, $saves, 'Other plugins are told that it became final.' );
		[ $saved, $now, $earlier ] = $saves->getArrayCopy()[0];
		$this->assertSame( $plain, $saved );
		$this->assertSame( array( false, 'no_marker' ), array( $now['provisional'], $now['effective_status'] ) );
		$this->assertSame( array( true, 'provisional' ), array( $earlier['provisional'] ?? null, $earlier['effective_status'] ?? null ) );

		$analysis = $this->repository->find( $plain );
		$this->assertSame( Status::NoMarker, $analysis?->result->status );
		$this->assertFalse( $analysis->is_provisional(), 'With no source_image the no_marker is final.' );
	}

	public function test_heic_derived_queue_upload_waits_for_source_image_not_for_finalize(): void {
		$canvas = $this->rest_upload(
			'canvas.jpg',
			self::jpeg( null ),
			array(
				'generate_sub_sizes' => 'true',
				'convert_format'     => 'true',
			)
		);
		$vips   = $this->rest_upload(
			'vips.jpg',
			self::jpeg( null ),
			array(
				'generate_sub_sizes' => 'false',
				'convert_format'     => 'true',
			)
		);

		$this->finalize( $canvas, (array) wp_get_attachment_metadata( $canvas ) );
		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $canvas ) );
		$this->assertTrue( $this->repository->find( $canvas )?->is_provisional(), 'The HEIC sideload failed: never a final no_marker.' );
		$this->finalize( $vips, (array) wp_get_attachment_metadata( $vips ) );
		$this->assertTrue( $this->repository->find( $vips )?->is_provisional(), 'vips HEIC: /finalize alone never makes it final.' );

		$heic = F::heif(
			'heic',
			array(
				array(
					'type' => 'mime',
					'data' => F::xmp( 'trainedAlgorithmicMedia' ),
				),
			)
		);
		$this->write( 'vips.heic', $heic );
		$metadata                 = (array) wp_get_attachment_metadata( $vips );
		$metadata['source_image'] = 'vips.heic';
		$this->finalize( $vips, $metadata );

		$analysis = $this->repository->find( $vips );
		$this->assertSame( Status::Generated, $analysis?->result->status );
		$this->assertFalse( $analysis->is_provisional() );
		$this->assertStringEndsWith( 'vips.heic', (string) $analysis->file );
	}

	public function test_analysis_meta_is_not_in_the_rest_api(): void {
		$id = $this->upload( 'private.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );
		$this->repository->save_manual_choice( $id, ManualChoice::Generated, 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/wp/v2/media/' . $id );
		$request->set_param( 'context', 'edit' );
		$json = (string) wp_json_encode( rest_get_server()->dispatch( $request )->get_data() );

		$this->assertStringNotContainsString( '_imprinta_', $json );
		$this->assertStringNotContainsString( 'trainedAlgorithmicMedia', $json );
	}

	public function test_manual_choice_is_kept_after_a_rescan(): void {
		$id = $this->upload( 'declared.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );
		$this->repository->save_manual_choice( $id, ManualChoice::NotAi, 7 );

		$this->analyzer->analyse( $id );

		$record = $this->repository->manual_choice( $id );
		$this->assertSame( ManualChoice::NotAi, $record->choice );
		$this->assertSame( 7, $record->user_id );
		$this->assertNotNull( $record->made_at );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertSame( EffectiveStatus::NotAi, $this->repository->effective_status( $id ) );
	}

	public function test_replaced_file_is_stale_and_is_analysed_again(): void {
		$id   = $this->upload( 'replaced.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );
		$path = (string) get_attached_file( $id );
		$this->assertFalse( $this->analyzer->is_stale( $id ) );

		file_put_contents( $path, self::jpeg( 'compositeWithTrainedAlgorithmicMedia' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulates a replace plugin.
		touch( $path, time() + 60 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Same.
		$this->assertTrue( $this->analyzer->is_stale( $id ) );

		update_attached_file( $id, $path );

		$this->assertSame( Status::Edited, $this->repository->detected_status( $id ) );
		$this->assertFalse( $this->analyzer->is_stale( $id ) );
	}

	public function test_a_new_attached_file_alone_does_not_redo_an_analysis_of_an_unchanged_original(): void {
		$id     = $this->upload( 'big.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );
		$before = get_post_meta( $id, AnalysisCodec::ANALYSED_AT, true );
		$scaled = $this->write( 'big-scaled.jpg', self::jpeg( null ) );

		update_attached_file( $id, $scaled );

		$this->assertSame( $before, get_post_meta( $id, AnalysisCodec::ANALYSED_AT, true ) );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
	}

	public function test_the_lists_of_ai_mentions_have_filters_of_their_own(): void {
		add_filter( 'imprinta_known_generators', static fn(): array => array() );
		$status = fn( string $name, string $comment ): Status => $this->repository->detected_status( $this->upload( $name, F::jpeg( F::segment( 0xFE, $comment ) ) ) );

		$this->assertSame( Status::Review, $status( 'name.jpg', 'Midjourney' ), 'The list for software fields does not apply to free text.' );

		add_filter( 'imprinta_ai_mention_names', static fn(): array => array( 'My Model' ) );
		add_filter( 'imprinta_ai_mention_phrases', static fn( array $phrases ): array => array_merge( $phrases, array( 'erzeugt mit KI' ) ) );

		$this->assertSame( Status::NoMarker, $status( 'dropped.jpg', 'Midjourney' ) );
		$this->assertSame( Status::Review, $status( 'own-name.jpg', 'my model 2' ) );
		$this->assertSame( Status::Review, $status( 'own-phrase.jpg', 'Erzeugt mit KI' ) );
	}

	public function test_failing_detector_does_not_break_the_upload(): void {
		add_filter(
			'imprinta_known_generators',
			static function ( $names ) {
				if ( is_array( $names ) ) {
					throw new RuntimeException( 'Detector failure' );
				}
				return $names;
			}
		);

		$id = $this->upload( 'failing.jpg', self::jpeg( null ) );

		$this->assertGreaterThan( 0, $id );
		$this->assertSame( Status::Error, $this->repository->detected_status( $id ) );
		$this->assertSame( Analyzer::FAILED, $this->repository->find( $id )?->result->error );
	}

	public function test_file_not_readable_locally_gives_an_error_without_download(): void {
		$id = $this->upload( 'offloaded.jpg', self::jpeg( 'trainedAlgorithmicMedia' ) );
		unlink( (string) get_attached_file( $id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- An offload plugin removed the local copy.
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$requests ) {
				++$requests;
				return $pre;
			}
		);

		$analysis = $this->analyzer->analyse( $id );

		$this->assertSame( Status::Error, $analysis->result->status );
		$this->assertSame( Analyzer::NOT_LOCAL, $analysis->result->error );
		$this->assertSame( Status::Generated, $analysis->held?->status, 'What was known is kept aside.' );
		$this->assertSame( 0, $requests, 'No download is attempted.' );
	}

	public function test_scaled_file_is_provisional_until_finalize_names_the_original_image(): void {
		$id       = $this->upload( 'photo.jpg', self::jpeg( null ) );
		$original = wp_basename( (string) get_attached_file( $id ) );
		$scaled   = $this->write( 'photo-scaled.jpg', self::jpeg( null ) );
		update_post_meta( $id, '_wp_attached_file', _wp_relative_upload_path( $scaled ) );

		$this->assertTrue( $this->analyzer->analyse( $id )->is_provisional() );

		$metadata                   = (array) wp_get_attachment_metadata( $id );
		$metadata['original_image'] = $original;
		update_post_meta( $id, '_wp_attachment_metadata', $metadata );
		$this->assertTrue( $this->analyzer->is_stale( $id ), 'The Original file is now known.' );
		apply_filters( 'wp_generate_attachment_metadata', $metadata, $id, 'update' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as /finalize would.

		$analysis = $this->repository->find( $id );
		$this->assertFalse( $analysis?->is_provisional() );
		$this->assertSame( $original, wp_basename( (string) $analysis->file ) );
	}

	public function test_browser_made_jpeg_is_provisional_until_the_heic_original_is_analysed(): void {
		$id = $this->upload( 'iphone.jpg', self::jpeg( null ) );
		$this->assertSame( Status::NoMarker, $this->repository->detected_status( $id ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $id . '/sideload' );
		$request->set_param( 'image_size', 'source_original' );
		apply_filters( 'rest_request_after_callbacks', rest_ensure_response( array() ), array(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the sideload endpoint would.
		$this->assertTrue( $this->repository->find( $id )?->is_provisional() );

		$heic = F::heif(
			'heic',
			array(
				array(
					'type' => 'mime',
					'data' => F::xmp( 'trainedAlgorithmicMedia' ),
				),
			)
		);
		$this->write( 'iphone.heic', $heic );
		$metadata                 = (array) wp_get_attachment_metadata( $id );
		$metadata['source_image'] = 'iphone.heic';
		$this->finalize( $id, $metadata );

		$analysis = $this->repository->find( $id );
		$this->assertNotNull( $analysis );
		$this->assertSame( Status::Generated, $analysis->result->status );
		$this->assertFalse( $analysis->is_provisional() );
		$this->assertStringEndsWith( 'iphone.heic', (string) $analysis->file );

		unset( $metadata['source_image'] );
		$metadata['original_image'] = wp_basename( (string) get_attached_file( $id ) );
		apply_filters( 'wp_generate_attachment_metadata', $metadata, $id, 'create' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as a thumbnail regeneration would.
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ), 'Regenerated metadata does not re-read the browser-made JPEG.' );
	}

	/**
	 * A 1×1 JPEG (a frame header, so WordPress reads its size) with an XMP
	 * Digital Source Type after an Exif segment (PHP's exif_read_data() warns
	 * on an XMP-only APP1), or with no metadata.
	 *
	 * @param string|null $dst_code Digital Source Type code, or null for none.
	 */
	private static function jpeg( ?string $dst_code ): string {
		$frame = F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" );

		return null === $dst_code ? F::jpeg( $frame ) : F::jpeg( F::jpeg_exif( F::tiff( 'Camera' ) ), F::jpeg_xmp( F::xmp( $dst_code ) ), $frame );
	}

	/**
	 * Uploads $bytes through `POST /wp/v2/media` as an administrator, with
	 * form fields in the body as the block editor's upload queue sends them.
	 *
	 * @param string                $name   File name.
	 * @param string                $bytes  File content.
	 * @param array<string, string> $fields Body fields, e.g. `generate_sub_sizes`.
	 */
	private function rest_upload( string $name, string $bytes, array $fields = array() ): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$request = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$request->set_header( 'Content-Type', 'image/jpeg' );
		$request->set_header( 'Content-Disposition', 'attachment; filename=' . $name );
		$request->set_body( $bytes );
		$request->set_body_params( $fields );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status() );
		$id              = (int) $response->get_data()['id'];
		$this->written[] = (string) get_attached_file( $id );

		return $id;
	}

	/**
	 * Does what `/finalize` does to the plugin: fires the metadata filter
	 * with 'update', then the REST response filter of the finalize route.
	 *
	 * @param int          $id       Attachment ID.
	 * @param array<mixed> $metadata Metadata /finalize writes.
	 */
	private function finalize( int $id, array $metadata ): void {
		apply_filters( 'wp_generate_attachment_metadata', $metadata, $id, 'update' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as /finalize would.
		wp_update_attachment_metadata( $id, $metadata );
		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $id . '/finalize' );
		apply_filters( 'rest_request_after_callbacks', rest_ensure_response( array() ), array(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the finalize endpoint would.
	}

	/**
	 * Uploads $bytes as a new attachment through the form-upload path
	 * (wp_upload_bits, wp_insert_attachment, metadata generation).
	 *
	 * @param string $name  File name.
	 * @param string $bytes File content.
	 */
	private function upload( string $name, string $bytes ): int {
		$source = F::file( $bytes );
		$named  = dirname( $source ) . '/' . $name;
		rename( $source, $named ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Test fixture.
		$id = self::factory()->attachment->create_upload_object( $named );
		$this->assertIsInt( $id );
		unlink( $named ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
		$this->written[] = (string) get_attached_file( $id );

		return $id;
	}

	/**
	 * Writes a file into the current uploads directory.
	 *
	 * @param string $name  File name.
	 * @param string $bytes File content.
	 */
	private function write( string $name, string $bytes ): string {
		$path = trailingslashit( wp_get_upload_dir()['path'] ) . $name;
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->written[] = $path;

		return $path;
	}
}
