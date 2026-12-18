<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\AnalysisPanel;
use AiMediaInspector\Admin\MediaList;
use AiMediaInspector\Frontend\Label;
use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Settings;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use DateTimeImmutable;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * REST endpoints, the "AI analysis" section and the list column and filter.
 */
final class SingleMediaTest extends WP_UnitTestCase {

	/**
	 * Stored Analyses.
	 *
	 * @var AnalysisRepository
	 */
	private AnalysisRepository $repository;

	/**
	 * Files written into the uploads directory by a test.
	 *
	 * @var list<string>
	 */
	private array $written = array();

	/**
	 * `$pagenow` before the test.
	 *
	 * @var string|null
	 */
	private ?string $pagenow = null;

	public function set_up(): void {
		parent::set_up();
		$this->pagenow = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : null;
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$this->repository = new AnalysisRepository();
	}

	public function tear_down(): void {
		foreach ( $this->written as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
		}
		F::remove_files();
		unset( $_GET[ MediaList::FILTER ], $GLOBALS['wp_rest_auth_cookie'], $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'] );
		$GLOBALS['pagenow'] = $this->pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores what the test changed.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_endpoints_refuse_users_without_upload_files_and_edit_post(): void {
		$owner      = self::factory()->user->create( array( 'role' => 'author' ) );
		$other      = self::factory()->user->create( array( 'role' => 'author' ) );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$id         = $this->attachment( $owner );

		$requests = array(
			'GET analysis'       => array( 'GET', 'analysis', array() ),
			'POST rescan'        => array( 'POST', 'rescan', array() ),
			'POST manual-choice' => array( 'POST', 'manual-choice', array( 'choice' => 'not_ai' ) ),
		);

		foreach ( $requests as $name => [ $method, $route, $params ] ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->call( $method, $id, $route, $params )->get_status(), "$name, logged out" );

			wp_set_current_user( $subscriber );
			$this->assertSame( 403, $this->call( $method, $id, $route, $params )->get_status(), "$name, no upload_files" );

			wp_set_current_user( $other );
			$this->assertSame( 403, $this->call( $method, $id, $route, $params )->get_status(), "$name, upload_files but no edit_post" );

			wp_set_current_user( $owner );
			$this->assertSame( 200, $this->call( $method, $id, $route, $params )->get_status(), "$name, owner" );
		}

		wp_set_current_user( $other );
		$this->assertSame( ManualChoice::NotAi, $this->repository->manual_choice( $id )->choice );
		$this->assertSame( $owner, $this->repository->manual_choice( $id )->user_id, 'Only the allowed request changed it.' );
	}

	public function test_a_cookie_request_without_the_rest_nonce_is_refused(): void {
		$id = $this->attachment();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// Cookie authentication with no X-WP-Nonce: core runs the request as logged out.
		$GLOBALS['wp_rest_auth_cookie'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's global, set as cookie authentication does.
		$this->assertTrue( rest_cookie_check_errors( null ) );

		$this->assertSame( 401, $this->call( 'POST', $id, 'manual-choice', array( 'choice' => 'generated' ) )->get_status() );
		$this->assertSame( ManualChoice::Auto, $this->repository->manual_choice( $id )->choice );
	}

	public function test_unknown_non_attachment_or_non_image_ids_are_not_found(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = self::factory()->post->create();

		$this->assertSame( 404, $this->call( 'GET', $post, 'analysis' )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', 999999, 'analysis' )->get_status() );

		$pdf = self::factory()->attachment->create_object(
			array(
				'file'           => 'doc.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$this->assertSame( 404, $this->call( 'POST', $pdf, 'rescan' )->get_status(), 'Only images are analysed.' );
		$this->assertSame( Status::NotScanned, $this->repository->detected_status( $pdf ) );
	}

	public function test_manual_choice_input_is_validated_and_records_who_and_when(): void {
		$id    = $this->attachment();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		foreach ( array( 'NOT_AI ', 'override', '<b>generated</b>', '' ) as $bad ) {
			$this->assertSame( 400, $this->call( 'POST', $id, 'manual-choice', array( 'choice' => $bad ) )->get_status(), $bad );
		}
		$this->assertSame( 400, $this->call( 'POST', $id, 'manual-choice' )->get_status(), 'Choice required.' );
		$this->assertSame( ManualChoice::Auto, $this->repository->manual_choice( $id )->choice );

		$data = $this->call( 'POST', $id, 'manual-choice', array( 'choice' => 'edited' ) )->get_data();

		$record = $this->repository->manual_choice( $id );
		$this->assertSame( ManualChoice::Edited, $record->choice );
		$this->assertSame( $admin, $record->user_id );
		$this->assertNotNull( $record->made_at );
		$this->assertSame( 'edited', $data['status'] );
		$this->assertSame( 'edited', $data['manual_choice']['choice'] );
		$this->assertStringContainsString( 'Edited with AI', $data['message'] );
		$this->assertStringContainsString( 'manual choice by', $data['html'] );
	}

	public function test_iptc_copy_writes_source_type_and_ai_system_to_new_jpeg_and_sizes(): void {
		$source_id = $this->upload( 'iptc-source.jpg', self::real_jpeg() );
		$source    = (string) get_attached_file( $source_id );
		$before    = hash_file( 'sha256', $source );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->call(
			'POST',
			$source_id,
			'iptc-copy',
			array(
				'origin'        => 'edited',
				'ai_system'     => 'ChatGPT',
				'public_notice' => true,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$new_id = (int) $response->get_data()['id'];
		$this->assertNotSame( $source_id, $new_id );
		$this->assertSame( $before, hash_file( 'sha256', $source ), 'The source attachment remains unchanged.' );
		$this->assertSame( ManualChoice::Edited, $this->repository->manual_choice( $new_id )->choice );
		$this->assertSame( '1', get_post_meta( $new_id, AnalysisRepository::PUBLIC_NOTICE, true ) );
		$label = new Label( $this->repository, new SettingsStore() );
		$this->assertSame( 'Edited with AI', $label->text( $new_id ), 'The opt-in public label follows the copy origin.' );

		$metadata = wp_get_attachment_metadata( $new_id );
		$this->assertIsArray( $metadata );
		$main_file = get_attached_file( $new_id, true );
		$this->assertIsString( $main_file );
		$paths = array( $main_file );
		$base  = dirname( (string) $paths[0] );
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( isset( $size['file'] ) ) {
				$paths[] = $base . '/' . $size['file'];
			}
		}
		$this->assertNotEmpty( $metadata['sizes'] ?? array(), 'WordPress generated at least one size for the test image.' );
		foreach ( $paths as $path ) {
			$this->assertFileExists( $path );
			$permissions = fileperms( $path );
			$this->assertNotSame( 0, ( false === $permissions ? 0 : $permissions ) & 0444, 'The rewritten image remains readable by the web server.' );
			$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local integration-test image.
			$this->assertStringContainsString( 'compositeWithTrainedAlgorithmicMedia', (string) $bytes );
			$this->assertStringContainsString( 'AISystemUsed', (string) $bytes );
			$this->written[] = $path;
		}

		$quiet = $this->call(
			'POST',
			$source_id,
			'iptc-copy',
			array(
				'origin'        => 'edited',
				'public_notice' => false,
			)
		);
		$this->assertSame( 201, $quiet->get_status(), (string) wp_json_encode( $quiet->get_data() ) );
		$quiet_id = (int) $quiet->get_data()['id'];
		$this->assertSame( '0', get_post_meta( $quiet_id, AnalysisRepository::PUBLIC_NOTICE, true ) );
		$this->assertNull( $label->text( $quiet_id ), 'The copy does not get a frontend label when public notice is off.' );
		$this->track_attachment_files( $quiet_id );

		$no_ai = $this->call( 'POST', $new_id, 'iptc-copy', array( 'origin' => 'no_ai_declared' ) );
		$this->assertSame( 201, $no_ai->get_status(), (string) wp_json_encode( $no_ai->get_data() ) );
		$no_ai_id = (int) $no_ai->get_data()['id'];
		$this->assertSame( ManualChoice::NotAi, $this->repository->manual_choice( $no_ai_id )->choice );
		$no_ai_bytes = file_get_contents( (string) get_attached_file( $no_ai_id, true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local integration-test image.
		$this->assertStringNotContainsString( 'DigitalSourceType', (string) $no_ai_bytes );
		$this->assertStringNotContainsString( 'AISystemUsed', (string) $no_ai_bytes );
		$this->track_attachment_files( $no_ai_id );

		$unknown = $this->call( 'POST', $new_id, 'iptc-copy', array( 'origin' => 'unknown' ) );
		$this->assertSame( 201, $unknown->get_status(), (string) wp_json_encode( $unknown->get_data() ) );
		$unknown_id = (int) $unknown->get_data()['id'];
		$this->assertSame( ManualChoice::Auto, $this->repository->manual_choice( $unknown_id )->choice );
		$this->track_attachment_files( $unknown_id );
	}

	public function test_iptc_copy_supports_png_images(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$png_id = $this->upload( 'iptc-source.png', self::real_png() );
		$copy   = $this->call( 'POST', $png_id, 'iptc-copy', array( 'origin' => 'generated' ) );
		$this->assertSame( 201, $copy->get_status(), (string) wp_json_encode( $copy->get_data() ) );
		$new_id = (int) $copy->get_data()['id'];
		$path   = (string) get_attached_file( $new_id, true );
		$bytes  = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local integration-test image.
		$this->assertStringContainsString( 'trainedAlgorithmicMedia', (string) $bytes );
		$this->written[] = $path;
	}

	public function test_iptc_setting_updates_the_original_and_generated_sizes(): void {
		$id       = $this->upload( 'iptc-update-original.jpg', self::real_jpeg() );
		$source   = (string) get_attached_file( $id, true );
		$original = hash_file( 'sha256', $source );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( SettingsStore::OPTION, array_merge( ( new SettingsStore() )->get()->to_option(), array( 'iptc_update_original' => true ) ) );

		try {
			$response = $this->call(
				'POST',
				$id,
				'iptc-copy',
				array(
					'origin'    => 'edited',
					'ai_system' => 'ChatGPT',
				)
			);
			$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertSame( $id, (int) $response->get_data()['id'], 'The configured mode updates the existing attachment.' );
			$this->assertNotSame( $original, hash_file( 'sha256', $source ), 'The original file now contains the declaration.' );
			$this->assertSame( ManualChoice::Edited, $this->repository->manual_choice( $id )->choice );

			$metadata = wp_get_attachment_metadata( $id );
			$paths    = array( $source );
			foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
				if ( isset( $size['file'] ) ) {
					$paths[] = dirname( $source ) . '/' . $size['file'];
				}
			}
			$this->assertNotEmpty( $metadata['sizes'] ?? array() );
			foreach ( $paths as $path ) {
				$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local integration-test image.
				$this->assertStringContainsString( 'AISystemUsed', (string) $bytes );
				$this->assertStringContainsString( 'ChatGPT', (string) $bytes );
			}
		} finally {
			update_option( SettingsStore::OPTION, ( new Settings() )->to_option() );
		}
	}

	public function test_iptc_copy_uses_the_same_attachment_permissions_as_analysis_edits(): void {
		$id         = $this->attachment( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$other      = self::factory()->user->create( array( 'role' => 'author' ) );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', $id, 'iptc-copy', array( 'origin' => 'generated' ) )->get_status() );
		wp_set_current_user( $subscriber );
		$this->assertSame( 403, $this->call( 'POST', $id, 'iptc-copy', array( 'origin' => 'generated' ) )->get_status() );
		wp_set_current_user( $other );
		$this->assertFalse( current_user_can( 'edit_post', $id ), 'The second author cannot edit the source attachment either.' );
	}

	public function test_iptc_copy_refuses_unsupported_formats_and_invalid_origins(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$webp = self::factory()->attachment->create_object(
			array(
				'file'           => 'unsupported.webp',
				'post_mime_type' => 'image/webp',
			)
		);

		$this->assertSame( 415, $this->call( 'POST', $webp, 'iptc-copy', array( 'origin' => 'generated' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', $webp, 'iptc-copy', array( 'origin' => 'made-up' ) )->get_status() );
	}

	public function test_rescan_analyses_the_file_again_and_keeps_the_manual_choice(): void {
		$id = $this->upload( 'rescan.jpg', self::jpeg( null ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'no_marker', $this->call( 'GET', $id, 'analysis' )->get_data()['status'] );

		file_put_contents( (string) get_attached_file( $id ), self::jpeg( 'trainedAlgorithmicMedia' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The file changes behind WordPress.
		$data = $this->call( 'POST', $id, 'rescan' )->get_data();

		$this->assertSame( 'generated', $data['status'] );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertStringContainsString( 'Analysis updated', $data['message'] );

		$this->repository->save_manual_choice( $id, ManualChoice::NotAi, 1 );
		$data = $this->call( 'POST', $id, 'rescan' )->get_data();
		$this->assertSame( 'not_ai', $data['status'], 'No rescan overwrites the manual choice.' );
		$this->assertSame( 'generated', $data['detected_status'] );
	}

	public function test_no_marker_shows_the_notice_and_never_says_not_ai(): void {
		$id = $this->attachment();
		$this->store( $id, self::result( Status::NoMarker ) );

		$html = ( new AnalysisPanel( $this->repository ) )->summary( $id );

		$this->assertStringContainsString( 'No marker found', $html );
		$this->assertStringContainsString( 'declare it with the manual choice', $html );
		$this->assertStringContainsString( '<details', $html );
		$this->assertStringNotContainsString( 'Not AI', $html );

		$this->repository->save_manual_choice( $id, ManualChoice::Generated, 1 );
		$this->assertStringNotContainsString( 'declare it with the manual choice', ( new AnalysisPanel( $this->repository ) )->summary( $id ), 'A declared image needs no invitation.' );
	}

	public function test_provisional_no_marker_is_never_shown_listed_or_filtered_as_no_marker(): void {
		$final       = $this->attachment();
		$provisional = $this->attachment();
		$this->store( $final, self::result( Status::NoMarker ) );
		$this->store( $provisional, self::result( Status::NoMarker ), true );

		$data = rest_get_server()->dispatch( $this->request( 'GET', $provisional, 'analysis', array(), self::factory()->user->create( array( 'role' => 'administrator' ) ) ) )->get_data();
		$this->assertSame( 'provisional', $data['status'] );
		$this->assertStringContainsString( 'Provisional', $data['status_label'] );
		$this->assertStringContainsString( 'result is provisional', $data['html'] );

		$this->assertSame( 'Provisional: only a processed version analysed', $this->column( $provisional ) );
		$this->assertSame( 'No marker found', $this->column( $final ) );

		$this->assertSame( array( $final ), $this->filtered( EffectiveStatus::NoMarker, array( $final, $provisional ) ) );
		$this->assertSame( array( $provisional ), $this->filtered( EffectiveStatus::Provisional, array( $final, $provisional ) ) );

		$marker = $this->attachment();
		$this->store( $marker, self::result( Status::Generated ), true );
		$this->assertStringContainsString( '<dd><strong class="aimi-analysis__status">Generated with AI</strong> (provisional: only a processed version of the upload was analysed)</dd>', ( new AnalysisPanel( $this->repository ) )->summary( $marker ), 'A provisional Marker keeps its status and says it is provisional in the summary.' );
	}

	public function test_remote_reference_and_unreadable_c2pa_are_never_shown_as_absent_or_read(): void {
		$remote     = $this->attachment();
		$unreadable = $this->attachment();
		$this->store( $remote, new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::RemoteReference, SignatureState::NotVerified, '0.1.0', null, true, 'https://cai-manifests.example.com/manifests/abc?x=1' ) );
		$this->store( $unreadable, new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::Embedded, SignatureState::NotVerified, '0.1.0', null, false ) );

		$panel = new AnalysisPanel( $this->repository );
		$html  = $panel->summary( $remote );
		$this->assertStringContainsString( 'Content Credentials: reference to a remote manifest, not retrieved or verified <code class="aimi-analysis__uri">https://cai-manifests.example.com/manifests/abc?x=1</code>', $html );
		$this->assertStringNotContainsString( '<a ', $html, 'The URI is plain text, never a link.' );
		$this->assertStringContainsString( 'check them with the tool that exported the file before deciding', $html );
		$this->assertSame( 'No marker found', $this->column( $remote ), 'Status unchanged by the reference.' );
		$this->assertSame( array( $remote, $unreadable ), $this->filtered( EffectiveStatus::NoMarker, array( $remote, $unreadable ) ) );

		$html = $panel->summary( $unreadable );
		$this->assertStringContainsString( 'Present, not readable', $html );
		$this->assertStringNotContainsString( 'None found', $html );
		$this->assertStringNotContainsString( 'check them with the tool', $html );
	}

	public function test_summary_shows_signal_type_confidence_and_escapes_metadata(): void {
		$id     = $this->attachment();
		$signal = new Signal( SignalKind::DigitalSourceType, 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia', Container::Xmp, Confidence::High );
		$tool   = new Signal( SignalKind::KnownGenerator, '<img src=x onerror=alert(1)>', Container::Exif, Confidence::Low );
		$hash   = str_repeat( 'a', 8 ) . str_repeat( 'b', 48 ) . str_repeat( 'c', 8 );
		$result = new DetectionResult( Status::Generated, array( $signal, $tool ), '<script>alert(1)</script>', new DateTimeImmutable( '2026-01-02T03:04:05+00:00' ), C2paPresence::None, SignatureState::Unsigned, '0.1.0', null, true, null, '1.0' );
		$this->repository->save( $id, new Analysis( $result, '2026/12/photo.jpg', new FileFingerprint( 2048, 1, $hash ), new DateTimeImmutable() ) );

		$html = ( new AnalysisPanel( $this->repository ) )->summary( $id );

		$this->assertStringContainsString( '<dt>Signal type</dt><dd>Digital Source Type</dd>', $html );
		$this->assertStringContainsString( '<dt>Confidence</dt><dd>High</dd>', $html );
		$this->assertStringContainsString( '<dt>IPTC Digital Source Type</dt><dd><code>http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia</code></dd>', $html );
		$this->assertStringContainsString( '<dt>Tool</dt><dd>&lt;script&gt;alert(1)&lt;/script&gt;</dd>', $html );
		$this->assertStringContainsString( '<dt>Creation date</dt>', $html );
		$this->assertStringContainsString( '<dt>C2PA</dt><dd>None found</dd>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );

		// Signals are a list: type, then "container · confidence · scope", then the value on its own line.
		$this->assertStringNotContainsString( '<table', $html );
		$this->assertStringContainsString( '<ul class="aimi-analysis__signals"><li><strong class="aimi-analysis__signal-type">Digital Source Type</strong><span class="aimi-analysis__signal-meta">XMP · High · This file</span><code class="aimi-analysis__signal-value">http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia</code></li>', $html );
		$this->assertStringContainsString( '<span class="aimi-analysis__signal-meta">EXIF · Low · This file</span><code class="aimi-analysis__signal-value">&lt;img src=x onerror=alert(1)&gt;</code>', $html );

		// The file name once, as the path in the technical details; the hash shortened on screen but whole in the text.
		$this->assertSame( 1, substr_count( $html, 'photo.jpg' ) );
		$this->assertStringContainsString( 'Analysed file: 2026/12/photo.jpg', $html );
		$this->assertStringContainsString( 'Rules version: 1.0', $html );
		$this->assertStringContainsString( 'SHA-256: <code class="aimi-analysis__hash" title="' . $hash . '">aaaaaaaa<span class="aimi-analysis__hash-middle">' . str_repeat( 'b', 48 ) . '</span>cccccccc</code>', $html );
		$this->assertStringNotContainsString( '<a ', $html, 'The hash is never a link.' );
	}

	public function test_summary_shows_only_rows_with_something_to_say(): void {
		$id = $this->attachment();
		$this->store( $id, self::result( Status::Generated ) );
		$panel = new AnalysisPanel( $this->repository );

		$html = $panel->summary( $id );
		$this->assertStringContainsString( '<dt>Status</dt><dd><strong class="aimi-analysis__status">Generated with AI</strong></dd>', $html );
		foreach ( array( 'Detected status', 'Tool', 'Creation date', 'Signal type', 'Confidence', '—' ) as $absent ) {
			$this->assertStringNotContainsString( $absent, $html, $absent );
		}

		$this->repository->save_manual_choice( $id, ManualChoice::Generated, 1 );
		$this->assertStringNotContainsString( 'Detected status', $panel->summary( $id ), 'A Manual choice that agrees changes nothing to show.' );

		$this->repository->save_manual_choice( $id, ManualChoice::NotAi, 1 );
		$this->assertStringContainsString( '<dt>Detected status</dt><dd>Generated with AI</dd>', $panel->summary( $id ) );
	}

	public function test_the_section_is_a_field_of_images_for_users_who_can_edit_them(): void {
		$image = $this->attachment();
		$pdf   = self::factory()->attachment->create_object(
			array(
				'file'           => 'doc.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = $this->section( $image );
		$this->assertStringContainsString( 'data-aimi-analysis', $html );
		$this->assertStringContainsString( 'data-aimi-iptc-url', $html );
		$this->assertStringContainsString( 'data-aimi-origin', $html );
		$this->assertStringContainsString( 'data-aimi-ai-system', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertMatchesRegularExpression( '/data-aimi-rescan-url="[^"]*_locale=user"/', $html, 'Answers come in the user’s language, like the screen.' );
		$this->assertStringNotContainsString( ' name=', $html, 'No input the modal or the edit form would submit.' );
		$this->assertStringContainsString( '<button type="button" class="button" data-aimi-save aria-disabled="true">', $html, 'The select shows the stored choice: nothing to save yet.' );
		$this->assertStringContainsString( '<h3 id="aimi-iptc-title-', $html, 'IPTC controls have their own section.' );
		$this->assertStringContainsString( 'aimi-analysis__iptc-fields', $html, 'IPTC fields have a clear vertical layout.' );

		$generated = $this->attachment();
		$this->store( $generated, self::result( Status::Generated ) );
		$generated_html = $this->section( $generated );
		$this->assertStringNotContainsString( 'data-aimi-origin', $generated_html, 'Do not offer a redundant IPTC copy for an automatically generated image.' );
		$this->assertStringNotContainsString( 'Write IPTC metadata on a copy', $generated_html );
		$this->assertSame( '', $this->section( $pdf ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', $this->section( $image ) );
	}

	public function test_list_filter_matches_the_effective_status(): void {
		$generated = $this->attachment();
		$declared  = $this->attachment();
		$overruled = $this->attachment();
		$review    = $this->attachment();
		$never     = self::factory()->attachment->create_object(
			array(
				'file'           => 'never.txt',
				'post_mime_type' => 'text/plain',
			)
		);
		$this->store( $generated, self::result( Status::Generated ) );
		$this->store( $declared, self::result( Status::NoMarker ) );
		$this->store( $overruled, self::result( Status::Generated ) );
		$this->store( $review, self::result( Status::Review ) );
		$this->repository->save_manual_choice( $declared, ManualChoice::Generated, 1 );
		$this->repository->save_manual_choice( $overruled, ManualChoice::NotAi, 1 );
		$this->repository->save_manual_choice( $review, ManualChoice::Auto, 1 );

		$all = array( $generated, $declared, $overruled, $review, $never );
		$this->assertSame( array( $generated, $declared ), $this->filtered( EffectiveStatus::Generated, $all ) );
		$this->assertSame( array( $overruled ), $this->filtered( EffectiveStatus::NotAi, $all ) );
		$this->assertSame( array( $review ), $this->filtered( EffectiveStatus::Review, $all ) );
		$this->assertSame( array( $never ), $this->filtered( EffectiveStatus::NotScanned, $all ) );
		$this->assertSame( array(), $this->filtered( EffectiveStatus::NoMarker, $all ) );
	}

	public function test_the_list_filter_applies_to_the_media_library_main_query_only(): void {
		$generated = $this->attachment();
		$other     = $this->attachment();
		$this->store( $generated, self::result( Status::Generated ) );
		$this->store( $other, self::result( Status::Review ) );
		set_current_screen( 'upload' );
		$GLOBALS['pagenow']        = 'upload.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the Media Library list.
		$_GET[ MediaList::FILTER ] = 'generated';
		$query                     = new WP_Query();
		$GLOBALS['wp_the_query']   = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Makes it the main query.
		$args                      = array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit',
			'post__in'    => array( $generated, $other ),
			'fields'      => 'ids',
		);

		$this->assertSame( array( $generated ), array_map( 'intval', $query->query( $args ) ) );

		ob_start();
		do_action( 'restrict_manage_posts', 'attachment', 'bar' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, as the media list fires it.
		$this->assertStringContainsString( '<option value="generated" selected=\'selected\'>Generated with AI</option>', (string) ob_get_clean() );

		$_GET[ MediaList::FILTER ] = 'bogus';
		$query                     = new WP_Query();
		$GLOBALS['wp_the_query']   = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Same.
		$this->assertCount( 2, $query->query( $args ), 'An unknown status is ignored.' );
	}

	/**
	 * Dispatches a request to one of the plugin's routes.
	 *
	 * @param string               $method HTTP method.
	 * @param int                  $id     Attachment ID.
	 * @param string               $route  Route after the ID.
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function call( string $method, int $id, string $route, array $params = array() ): WP_REST_Response {
		return rest_get_server()->dispatch( $this->request( $method, $id, $route, $params ) );
	}

	/**
	 * A request to one of the plugin's routes, optionally as a given user.
	 *
	 * @param string               $method HTTP method.
	 * @param int                  $id     Attachment ID.
	 * @param string               $route  Route after the ID.
	 * @param array<string, mixed> $params Body parameters.
	 * @param int|null             $user   User to act as.
	 * @return WP_REST_Request<array<string, mixed>>
	 */
	private function request( string $method, int $id, string $route, array $params = array(), ?int $user = null ): WP_REST_Request {
		if ( null !== $user ) {
			wp_set_current_user( $user );
		}

		$request = new WP_REST_Request( $method, '/aimi/v1/attachments/' . $id . '/' . $route );
		if ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return $request;
	}

	/**
	 * An image attachment with no file on disk.
	 *
	 * @param int $author Author.
	 */
	private function attachment( int $author = 1 ): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => 'missing-' . wp_generate_password( 6, false ) . '.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_author'    => $author,
			)
		);
	}

	/**
	 * Stores an Analysis with $result.
	 *
	 * @param int             $id          Attachment ID.
	 * @param DetectionResult $result      Result.
	 * @param bool            $provisional Whether it read only a processed version.
	 */
	private function store( int $id, DetectionResult $result, bool $provisional = false ): void {
		$this->repository->save( $id, new Analysis( $result, 'x.jpg', null, new DateTimeImmutable(), $provisional ) );
	}

	/**
	 * The section's HTML among the attachment's fields, '' when absent.
	 *
	 * @param int $id Attachment ID.
	 */
	private function section( int $id ): string {
		$post = get_post( $id );
		$this->assertInstanceOf( WP_Post::class, $post );
		$html = get_attachment_fields_to_edit( $post )['aimi_analysis']['html'] ?? '';

		return is_string( $html ) ? $html : '';
	}

	/**
	 * A plain Detection result with $status.
	 *
	 * @param Status $status Detected status.
	 */
	private static function result( Status $status ): DetectionResult {
		return new DetectionResult( $status, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' );
	}

	/**
	 * The list column's text for an attachment.
	 *
	 * @param int $id Attachment ID.
	 */
	private function column( int $id ): string {
		ob_start();
		( new MediaList( $this->repository ) )->render_column( MediaList::COLUMN, $id );

		return (string) ob_get_clean();
	}

	/**
	 * Which of $ids the list filter keeps for $status, in ID order.
	 *
	 * @param EffectiveStatus $status Effective status.
	 * @param int[]           $ids    Candidates.
	 * @return int[]
	 */
	private function filtered( EffectiveStatus $status, array $ids ): array {
		$found = ( new WP_Query() )->query(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'post__in'    => $ids,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'fields'      => 'ids',
				'meta_query'  => MediaList::meta_query( $status ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The filter under test.
			)
		);

		return array_map( 'intval', $found );
	}

	/**
	 * A 1×1 JPEG with an XMP Digital Source Type, or with no metadata.
	 *
	 * @param string|null $dst_code Digital Source Type code, or null for none.
	 */
	private static function jpeg( ?string $dst_code ): string {
		$frame = F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" );

		return null === $dst_code ? F::jpeg( $frame ) : F::jpeg( F::jpeg_exif( F::tiff( 'Camera' ) ), F::jpeg_xmp( F::xmp( $dst_code ) ), $frame );
	}

	/** A valid image large enough for WordPress to generate a sub-size. */
	private static function real_jpeg(): string {
		$image = imagecreatetruecolor( 320, 240 );
		ob_start();
		imagejpeg( $image, null, 85 );
		$bytes = (string) ob_get_clean();
		imagedestroy( $image );
		return $bytes;
	}

	/** A valid PNG used to verify unsupported-format handling. */
	private static function real_png(): string {
		$image = imagecreatetruecolor( 32, 24 );
		ob_start();
		imagepng( $image );
		$bytes = (string) ob_get_clean();
		imagedestroy( $image );
		return $bytes;
	}

	/**
	 * Uploads $bytes as a new attachment.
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
	 * Tracks the original, WordPress source image and generated sizes for cleanup.
	 *
	 * @param int $attachment_id The attachment whose files will be removed.
	 */
	private function track_attachment_files( int $attachment_id ): void {
		$main = get_attached_file( $attachment_id, true );
		if ( ! is_string( $main ) ) {
			return;
		}
		$this->written[] = $main;
		$metadata        = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) ) {
			return;
		}
		if ( isset( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) ) {
			$this->written[] = dirname( $main ) . '/' . $metadata['original_image'];
		}
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) ) {
				$this->written[] = dirname( $main ) . '/' . $size['file'];
			}
		}
	}
}
