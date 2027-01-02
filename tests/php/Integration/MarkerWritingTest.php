<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Admin\AnalysisPanel;
use Imprinta\Analysis\Analyzer;
use Imprinta\Domain\Analysis;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\IptcOrigin;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\Settings;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\Status;
use Imprinta\Domain\WriteMode;
use Imprinta\Storage\AnalysisCodec;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\SettingsStore;
use Imprinta\Tests\Fixtures\C2paFixtures as C;
use Imprinta\Tests\Fixtures\FixtureFactory as F;
use ArrayObject;
use DateTimeImmutable;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Marker writing through `imprinta/v1/attachments/<id>/write-marker` (ADR 0018).
 */
final class MarkerWritingTest extends WP_UnitTestCase {

	use RecordsSaves;

	/**
	 * Stored Analyses.
	 *
	 * @var AnalysisRepository
	 */
	private AnalysisRepository $repository;

	/**
	 * Attachments whose files the test wrote.
	 *
	 * @var list<int>
	 */
	private array $uploaded = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		$this->repository = new AnalysisRepository();
		// Small images get a -scaled file and an Original file, as large ones do.
		add_filter( 'big_image_size_threshold', array( $this, 'threshold' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_filter( 'big_image_size_threshold', array( $this, 'threshold' ) );
		foreach ( $this->uploaded as $id ) {
			wp_delete_attachment( $id, true );
		}
		F::remove_files();
		update_option( SettingsStore::OPTION, ( new Settings() )->to_option() );
		parent::tear_down();
	}

	/**
	 * The big image threshold of these tests.
	 */
	public function threshold(): int {
		return 200;
	}

	public function test_a_marked_copy_is_made_from_the_original_file_with_the_source_texts_and_no_plugin_data(): void {
		$parent = self::factory()->post->create();
		$source = $this->upload( 'photo.jpg', self::image( 'jpeg' ), $parent );
		wp_update_post(
			array(
				'ID'           => $source,
				'post_title'   => 'Sunset',
				'post_excerpt' => 'A caption',
				'post_content' => 'A description',
			)
		);
		update_post_meta( $source, '_wp_attachment_image_alt', 'Alt text' );
		$this->repository->save_manual_choice( $source, ManualChoice::Edited, 1 );
		$files    = $this->files( $source );
		$hashes   = array_map( 'md5_file', $files );
		$writings = $this->record_writings();

		$response = $this->write(
			$source,
			array(
				'origin'    => 'edited',
				'ai_system' => 'Firefly',
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$copy             = (int) $response->get_data()['id'];
		$this->uploaded[] = $copy;
		$this->assertSame( $hashes, array_map( 'md5_file', $files ), 'The source is never changed.' );

		$post = get_post( $copy );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->assertSame( array( 'Sunset', 'A caption', 'A description', $parent ), array( $post->post_title, $post->post_excerpt, $post->post_content, $post->post_parent ) );
		$this->assertSame( 'Alt text', get_post_meta( $copy, '_wp_attachment_image_alt', true ) );
		$original = (string) wp_get_original_image_path( $copy );
		$this->assertSame( 'photo-ai.jpg', wp_basename( $original ) );
		$size = getimagesize( $original );
		$this->assertSame( 320, false === $size ? 0 : $size[0], 'Made from the Original file, not the -scaled one.' );

		$this->assertSame( ManualChoice::Auto, $this->repository->manual_choice( $copy )->choice, 'No Manual choice is copied.' );
		$this->assertSame( Status::Edited, $this->repository->detected_status( $copy ), 'Analysed again: the marker is in the file.' );
		$this->assertSame( '', get_post_meta( $copy, AnalysisCodec::FILE_CHANGED, true ) );
		$record = $this->repository->write_record( $copy );
		$this->assertNotNull( $record );
		$this->assertSame( array( IptcOrigin::Edited, WriteMode::Copy, get_current_user_id(), 'Firefly', false ), array( $record->origin, $record->mode, $record->user_id, $record->ai_system, $record->names_system ) );
		$this->assertNull( $this->repository->write_record( $source ) );
		$this->assert_told_once( $writings, $source, $copy );

		// Every file of the copy carries the marker, or the message names it.
		$message = (string) $response->get_data()['message'];
		foreach ( $this->files( $copy ) as $file ) {
			$carries = str_contains( (string) file_get_contents( $file ), 'compositeWithTrainedAlgorithmicMedia' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a test image.
			$this->assertTrue( $carries || str_contains( $message, wp_basename( $file ) ), wp_basename( $file ) );
		}
		$this->assertSame( array(), glob( dirname( $original ) . '/.*imprinta*' ), 'No temporary or old file is left.' );

		$technical = ( new AnalysisPanel( $this->repository ) )->summary( $copy );
		$this->assertStringContainsString( 'Marker written: Edited with AI, on this marked copy, by', $technical );
		$this->assertStringContainsString( 'AI system: Firefly.', $technical );
	}

	public function test_a_marked_copy_of_a_webp_carries_the_marker_in_every_size(): void {
		$source = $this->upload( 'photo.webp', self::image( 'webp' ) );
		$files  = $this->files( $source );
		$hashes = array_map( 'md5_file', $files );

		$response = $this->write( $source, array( 'origin' => 'generated' ) );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$copy = (int) $response->get_data()['id'];
		$this->assertSame( $hashes, array_map( 'md5_file', $files ), 'The source is never changed.' );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $copy ) );
		$this->assertSame( 'photo-ai.webp', wp_basename( (string) wp_get_original_image_path( $copy ) ) );
		$this->assertStringNotContainsString( 'do not carry it', (string) $response->get_data()['message'] );
		$this->assert_marked( $this->files( $copy ) );
	}

	public function test_a_webp_size_that_is_not_the_one_recorded_restores_every_file(): void {
		update_option( SettingsStore::OPTION, array( 'write_in_place' => true ) + ( new Settings() )->to_option() );
		$id    = $this->upload( 'swapped.webp', self::image( 'webp' ) );
		$files = $this->files( $id );
		$last  = (string) end( $files );
		file_put_contents( $last, F::webp_of( F::vp8( 4, 3 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Another image in the place of a size.
		$hashes = array_map( 'md5_file', $files );

		$error = $this->error( $this->write( $id, array( 'origin' => 'generated' ) ) );
		$this->assertSame( array( 'imprinta_write_size_mismatch', 422 ), array( $error->get_error_code(), $error->get_error_data()['status'] ) );
		$this->assertStringContainsString( 'File: ' . wp_basename( $last ) . '.', $error->get_error_message() );
		$this->assertSame( $hashes, array_map( 'md5_file', $files ) );
		$this->assertSame( array(), glob( dirname( $last ) . '/.*imprinta*' ) );
		$this->assertNull( $this->repository->write_record( $id ) );
	}

	/**
	 * Formats whose sizes WordPress makes in the same format.
	 *
	 * @return array<string, array{string}>
	 */
	public static function formats(): array {
		return array(
			'PNG'  => array( 'png' ),
			'WebP' => array( 'webp' ),
		);
	}

	/**
	 * Writing in place, on every format whose sizes keep it.
	 *
	 * @dataProvider formats
	 *
	 * @param string $type Image type.
	 */
	public function test_writing_to_the_original_marks_every_file_and_keeps_the_manual_choice( string $type ): void {
		update_option( SettingsStore::OPTION, array( 'write_in_place' => true ) + ( new Settings() )->to_option() );
		$id = $this->upload( 'own.' . $type, self::image( $type ) );
		$this->repository->save_manual_choice( $id, ManualChoice::Generated, 1 );
		$this->assertStringContainsString( 'data-imprinta-confirm=', ( new AnalysisPanel( $this->repository ) )->render( $id ), 'Writing in place is confirmed first.' );
		$saves    = $this->record_saves();
		$writings = $this->record_writings();

		$response = $this->write(
			$id,
			array(
				'origin'       => 'generated',
				'ai_system'    => 'Midjourney',
				'names_system' => true,
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertFalse( $response->get_data()['writable'], 'The form goes away: the file now says generated.' );

		$files = $this->files( $id );
		$this->assert_marked( $files );
		$this->assertSame( ManualChoice::Generated, $this->repository->manual_choice( $id )->choice, 'Writing never changes the Manual choice.' );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ), (string) wp_json_encode( get_post_meta( $id ) ) );
		$this->assertSame( WriteMode::Original, $this->repository->write_record( $id )?->mode );
		$this->assert_told_once( $writings, $id, $id );
		$this->assertCount( 1, $saves );
		[ $saved, $now, $earlier ] = $saves->getArrayCopy()[0];
		$this->assertSame( $id, $saved );
		$this->assertEquals(
			array(
				'origin'       => 'generated',
				'mode'         => 'original',
				'user_id'      => get_current_user_id(),
				'made_at'      => $this->repository->write_record( $id )?->at,
				'ai_system'    => 'Midjourney',
				'names_system' => true,
			),
			$now['write_record'],
			'The Write record is stored before other plugins are told.'
		);
		$this->assertIsArray( $earlier );
		$this->assertNull( $earlier['write_record'] );
		$this->assertSame( '', get_post_meta( $id, AnalysisCodec::FILE_CHANGED, true ), 'A fresh read: the plugin’s own writing is no Rewritten file.' );
		$this->assertSame( 409, $this->write( $id, array( 'origin' => 'generated' ) )->get_status(), 'Not offered again once the file says it.' );
	}

	public function test_nobody_is_told_when_nothing_was_written(): void {
		$told = did_action( 'imprinta_marker_written' );
		foreach ( array( false, true ) as $in_place ) {
			update_option( SettingsStore::OPTION, array( 'write_in_place' => $in_place ) + ( new Settings() )->to_option() );
			$id = $this->upload( 'carries.jpg', F::jpeg( F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ) ) );
			// A stored result older than the marker in the file: the form is still offered.
			$this->repository->save( $id, new Analysis( new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' ), 'x.jpg', null, new DateTimeImmutable() ) );

			$response = $this->write( $id, array( 'origin' => 'generated' ) );
			$this->assertSame( 200, $response->get_status() );
			$this->assertStringContainsString( 'nothing was written', (string) $response->get_data()['message'] );
		}
		$this->assertSame( $told, did_action( 'imprinta_marker_written' ) );
	}

	public function test_a_callback_that_throws_does_not_make_the_writing_look_refused(): void {
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		add_action(
			'imprinta_marker_written',
			static function (): void {
				throw new \InvalidArgumentException( 'Broken plugin' ); // The route answers this one with a refusal.
			}
		);

		$this->assertSame( 201, $this->write( $this->upload( 'broken.jpg', F::jpeg() ), array( 'origin' => 'generated' ) )->get_status() );
	}

	public function test_a_failure_on_one_file_restores_every_file(): void {
		update_option( SettingsStore::OPTION, array( 'write_in_place' => true ) + ( new Settings() )->to_option() );
		$id    = $this->upload( 'rollback.jpg', self::image( 'jpeg' ) );
		$files = $this->files( $id );
		$last  = (string) end( $files );
		file_put_contents( $last, F::jpeg( F::jpeg_xmp( F::xmp( null ) ), F::jpeg_xmp( F::xmp( null ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- An ambiguous size file.
		$hashes = array_map( 'md5_file', $files );
		$told   = did_action( 'imprinta_marker_written' );

		$response = $this->write( $id, array( 'origin' => 'edited' ) );
		$this->assertSame( $told, did_action( 'imprinta_marker_written' ), 'Nobody is told of a refusal.' );
		$this->assertSame( 422, $response->get_status() );
		$this->assertStringContainsString( 'This JPEG has more than one XMP packet', $this->error( $response )->get_error_message() );
		$this->assertSame( $hashes, array_map( 'md5_file', $files ) );
		$this->assertSame( array(), glob( dirname( $last ) . '/.*imprinta*' ) );
		$this->assertNull( $this->repository->write_record( $id ) );
	}

	public function test_one_size_in_another_format_refuses_the_whole_transaction(): void {
		update_option( SettingsStore::OPTION, array( 'write_in_place' => true ) + ( new Settings() )->to_option() );
		$id    = $this->upload( 'optimized.jpg', self::image( 'jpeg' ) );
		$files = $this->files( $id );
		$last  = (string) end( $files );
		file_put_contents( $last, F::heif( 'avif', array() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A size an optimizer turned into AVIF.
		$hashes = array_map( 'md5_file', $files );

		$error = $this->error( $this->write( $id, array( 'origin' => 'generated' ) ) );
		$this->assertSame( 415, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'JPEG, PNG and WebP images, not on AVIF', $error->get_error_message() );
		$this->assertStringContainsString( 'File: ' . wp_basename( $last ) . '.', $error->get_error_message() );
		$this->assertSame( $hashes, array_map( 'md5_file', $files ), 'The Original file and the other sizes are not written either.' );
		$this->assertNull( $this->repository->write_record( $id ) );
	}

	public function test_refusals_change_nothing_and_say_why(): void {
		$told    = did_action( 'imprinta_marker_written' );
		$capture = $this->upload( 'capture.jpg', F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ) ) );
		$error   = $this->error( $this->write( $capture, array( 'origin' => 'generated' ) ) );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'digitalCapture', $error->get_error_message() );

		$named = $this->upload( 'named.jpg', F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" Iptc4xmpExt:AISystemUsed="Imagen"', '' ) ) ) );
		$error = $this->error(
			$this->write(
				$named,
				array(
					'origin'    => 'edited',
					'ai_system' => 'Firefly',
				)
			)
		);
		$this->assertSame( 'Imagen', $error->get_error_data()['existing_ai_system'], 'Sent back to prefill the field.' );

		$c2pa  = $this->upload( 'signed.jpg', F::jpeg( ...C::jpeg_segments( C::store_with( 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture' ) ) ) );
		$error = $this->error( $this->write( $c2pa, array( 'origin' => 'edited' ) ) );
		$this->assertSame( 'imprinta_write_c2pa', $error->get_error_code() );

		$avif  = $this->upload( 'image.avif', F::heif( 'avif', array() ) );
		$error = $this->error( $this->write( $avif, array( 'origin' => 'edited' ) ) );
		$this->assertSame( 415, $error->get_error_data()['status'] );
		$this->assertStringContainsString( 'JPEG, PNG and WebP images, not on AVIF', $error->get_error_message() );

		$detected = $this->upload( 'detected.jpg', F::jpeg() );
		$this->repository->save( $detected, new Analysis( new DetectionResult( Status::Edited, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' ), 'x.jpg', null, new DateTimeImmutable() ) );
		$this->assertSame( 'imprinta_write_already_marked', $this->error( $this->write( $detected, array( 'origin' => 'generated' ) ) )->get_error_code(), 'The route applies the rule of the form.' );

		foreach ( array( 'not_ai', 'unknown', 'no_ai_declared' ) as $origin ) {
			$this->assertSame( 400, $this->write( $capture, array( 'origin' => $origin ) )->get_status(), $origin );
		}
		$long = $this->error(
			$this->write(
				$capture,
				array(
					'origin'    => 'edited',
					'ai_system' => str_repeat( 'é', 101 ),
				)
			)
		);
		$this->assertSame( 400, $long->get_error_data()['status'] );
		$this->assertStringContainsString( 'at most 200 bytes', $long->get_error_message(), 'The limit is said in bytes.' );
		$this->assertSame(
			400,
			$this->write(
				$capture,
				array(
					'origin'    => 'edited',
					'ai_system' => "Chat\x01GPT",
				)
			)->get_status(),
			'A control character is refused, not a crash.'
		);

		$this->assertSame(
			count( $this->uploaded ),
			count(
				get_posts(
					array(
						'post_type'   => 'attachment',
						'post_status' => 'inherit',
						'numberposts' => -1,
					)
				)
			),
			'No copy was made.'
		);
		$this->assertSame( $told, did_action( 'imprinta_marker_written' ), 'Nobody is told of a refusal.' );
		foreach ( array( $capture, $named, $c2pa, $avif ) as $id ) {
			$this->assertNull( $this->repository->write_record( $id ) );
		}
	}

	public function test_only_upload_files_and_edit_post_on_the_attachment_may_write(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$id     = $this->upload( 'perm.jpg', F::jpeg() );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_author' => $author,
			)
		);

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->write( $id, array( 'origin' => 'generated' ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->write( $id, array( 'origin' => 'generated' ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->write( $id, array( 'origin' => 'generated' ) )->get_status(), 'Another author cannot edit this attachment.' );
		$this->assertNull( $this->repository->write_record( $id ) );
	}

	public function test_the_form_is_offered_only_when_the_file_says_neither_generated_nor_edited(): void {
		$id = $this->upload( 'form.jpg', F::jpeg() );
		$this->repository->save_manual_choice( $id, ManualChoice::Edited, 1 );
		$html = ( new AnalysisPanel( $this->repository ) )->render( $id );
		$this->assertStringContainsString( '<option value="edited" selected>Edited with AI</option>', $html, 'The Manual choice preselects the origin.' );
		$this->assertStringNotContainsString( 'not_ai"', substr( $html, (int) strpos( $html, 'data-imprinta-write ' ) ), 'No "no AI" or "unknown" origin.' );
		$this->assertStringNotContainsString( 'data-imprinta-confirm', $html, 'A Marked copy changes nothing: no confirmation.' );
		$this->assertStringNotContainsString( ' name=', $html );

		$this->repository->save( $id, new Analysis( new DetectionResult( Status::Generated, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' ), 'x.jpg', null, new DateTimeImmutable() ) );
		$this->assertStringNotContainsString( 'data-imprinta-write', ( new AnalysisPanel( $this->repository ) )->render( $id ) );

		// A fresh read after writing that fails still keeps the earlier result with an AI marker.
		wp_delete_file( (string) get_attached_file( $id ) );
		Analyzer::create()->analyse( $id, fresh: true );
		$this->assertSame( Status::Generated, $this->repository->find( $id )?->held?->status, 'Held under the error, as after any failed read.' );
	}

	public function test_the_label_names_the_ai_system_on_every_path_only_when_asked(): void {
		update_option(
			SettingsStore::OPTION,
			array(
				'auto_label'     => true,
				'generated_text' => 'Site text',
			) + ( new Settings() )->to_option()
		);
		$source = $this->upload( 'label.jpg', F::jpeg() );

		$named = (int) $this->write(
			$source,
			array(
				'origin'       => 'generated',
				'ai_system'    => 'Imagen <b>',
				'names_system' => true,
			)
		)->get_data()['id'];
		$plain = (int) $this->write(
			$source,
			array(
				'origin'    => 'generated',
				'ai_system' => 'Imagen',
			)
		)->get_data()['id'];

		$this->assertSame( 'Generated with Imagen', imprinta_get_label( $named ), 'Tags are stripped from the name.' );
		$this->assertStringContainsString( '>Generated with Imagen</span>', imprinta_render_label( $named ) );
		$block = do_blocks( '<!-- wp:image {"id":' . $named . '} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $named . '"/></figure><!-- /wp:image -->' );
		$this->assertStringContainsString( '>Generated with Imagen</span>', $block );
		$this->assertSame( 'Site text', imprinta_get_label( $plain ) );

		$this->repository->save_manual_choice( $named, ManualChoice::Edited, 1 );
		$this->assertSame( 'Edited with Imagen', imprinta_get_label( $named ) );
		$this->repository->save_manual_choice( $named, ManualChoice::NotAi, 1 );
		$this->assertNull( imprinta_get_label( $named ), 'The name never makes a Label appear.' );
		$this->assertSame( '', imprinta_render_label( $named ) );
	}

	/**
	 * Records every `imprinta_marker_written` from now on: what was passed, and
	 * the Write record the public function returned at that moment.
	 *
	 * @return ArrayObject<int, array{int, int, array<string, mixed>, mixed}>
	 */
	private function record_writings(): ArrayObject {
		/**
		 * What was recorded.
		 *
		 * @var ArrayObject<int, array{int, int, array<string, mixed>, mixed}> $writings
		 */
		$writings = new ArrayObject();
		add_action(
			'imprinta_marker_written',
			/**
			 * Records one call.
			 *
			 * @param int                  $source Source attachment.
			 * @param int                  $marked Attachment written to.
			 * @param array<string, mixed> $record Write record.
			 */
			static function ( int $source, int $marked, array $record ) use ( $writings ): void {
				$writings->append( array( $source, $marked, $record, imprinta_get_analysis( $marked )['write_record'] ?? null ) );
			},
			10,
			3
		);

		return $writings;
	}

	/**
	 * Other plugins were told of one writing, with the Write record already stored.
	 *
	 * @param ArrayObject $writings What record_writings() recorded.
	 * @param int         $source   Source attachment.
	 * @param int         $marked   Attachment written to.
	 *
	 * @phpstan-param ArrayObject<int, array{int, int, array<string, mixed>, mixed}> $writings
	 */
	private function assert_told_once( ArrayObject $writings, int $source, int $marked ): void {
		$this->assertCount( 1, $writings );
		[ $from, $to, $record, $stored ] = $writings->getArrayCopy()[0];
		$this->assertSame( array( $source, $marked ), array( $from, $to ) );
		$this->assertIsArray( $stored, 'Stored before other plugins are told.' );
		$this->assertEquals( $stored, $record );
	}

	/**
	 * Calls the route.
	 *
	 * @param int                  $id     Attachment ID.
	 * @param array<string, mixed> $params Body.
	 */
	private function write( int $id, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/imprinta/v1/attachments/' . $id . '/write-marker' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $params ) );
		$response = rest_get_server()->dispatch( $request );
		if ( 201 === $response->get_status() ) {
			$this->uploaded[] = (int) $response->get_data()['id'];
		}

		return $response;
	}

	/**
	 * Uploads $bytes as a new attachment.
	 *
	 * @param string $name   File name.
	 * @param string $bytes  Content.
	 * @param int    $parent_id Parent post.
	 */
	private function upload( string $name, string $bytes, int $parent_id = 0 ): int {
		$path = dirname( F::file( '' ) ) . '/' . $name;
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$id = self::factory()->attachment->create_upload_object( $path, $parent_id );
		unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
		$this->assertIsInt( $id );
		$this->uploaded[] = $id;

		return $id;
	}

	/**
	 * The Original file, the attached file and every size of an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return list<string>
	 */
	private function files( int $id ): array {
		$attached = (string) get_attached_file( $id );
		$files    = array( (string) wp_get_original_image_path( $id ), $attached );
		foreach ( (array) ( wp_get_attachment_metadata( $id )['sizes'] ?? array() ) as $size ) {
			$files[] = dirname( $attached ) . '/' . $size['file'];
		}

		return array_values( array_unique( array_filter( $files, 'is_file' ) ) );
	}

	/**
	 * Every file carries `generated` and is still an image of a real size.
	 *
	 * @param string[] $files Paths.
	 */
	private function assert_marked( array $files ): void {
		$this->assertGreaterThanOrEqual( 3, count( $files ), 'Original, -scaled and at least one size.' );
		foreach ( $files as $file ) {
			$this->assertStringContainsString( '/trainedAlgorithmicMedia', (string) file_get_contents( $file ), wp_basename( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a test image.
			$this->assertIsArray( getimagesize( $file ), wp_basename( $file ) );
		}
	}

	/**
	 * A real 320×240 image, so WordPress makes sizes and a -scaled file.
	 *
	 * @param string $type `jpeg`, `png` or `webp`.
	 */
	private static function image( string $type ): string {
		$image = imagecreatetruecolor( 320, 240 );
		ob_start();
		if ( 'png' === $type ) {
			imagepng( $image );
		} elseif ( 'webp' === $type ) {
			imagewebp( $image );
		} else {
			imagejpeg( $image );
		}

		return (string) ob_get_clean();
	}

	/**
	 * The error of a refused request.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private function error( WP_REST_Response $response ): \WP_Error {
		$error = $response->as_error();
		$this->assertInstanceOf( \WP_Error::class, $error );

		return $error;
	}
}
