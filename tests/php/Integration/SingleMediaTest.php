<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Admin\AnalysisPanel;
use Imprinta\Admin\MediaList;
use Imprinta\Detection\PhpDetector;
use Imprinta\Domain\Analysis;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\Confidence;
use Imprinta\Domain\Container;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\FileFingerprint;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\Signal;
use Imprinta\Domain\SignalKind;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\SkippedText;
use Imprinta\Domain\Status;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Tests\Fixtures\FixtureFactory as F;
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

	public function test_rescan_analyses_the_file_again_and_keeps_the_manual_choice(): void {
		$id = $this->upload( 'rescan.jpg', self::jpeg( null ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$data = $this->call( 'GET', $id, 'analysis' )->get_data();
		$this->assertSame( 'no_marker', $data['status'] );
		$this->assertStringContainsString( '<dt>IPTC (Digital Source Type)</dt><dd>None found</dd>', $data['html'] );

		file_put_contents( (string) get_attached_file( $id ), self::jpeg( 'trainedAlgorithmicMedia' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The file changes behind WordPress.
		$data = $this->call( 'POST', $id, 'rescan' )->get_data();

		$this->assertSame( 'generated', $data['status'] );
		$this->assertSame( Status::Generated, $this->repository->detected_status( $id ) );
		$this->assertStringContainsString( 'Analysis updated', $data['message'] );
		$this->assertStringContainsString( '<dt>IPTC (Digital Source Type)</dt><dd>Declares AI</dd>', $data['html'], 'The rows and the groups come back with the new status.' );
		$this->assertStringContainsString( '>Deciding signal</p>', $data['html'] );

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
		$this->assertStringContainsString( '<dd><strong class="imprinta-analysis__status">Generated with AI</strong> (provisional: only a processed version of the upload was analysed)</dd>', ( new AnalysisPanel( $this->repository ) )->summary( $marker ), 'A provisional Marker keeps its status and says it is provisional in the summary.' );
	}

	public function test_remote_reference_and_unreadable_c2pa_are_never_shown_as_absent_or_read(): void {
		$remote     = $this->attachment();
		$unreadable = $this->attachment();
		$this->store( $remote, new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::RemoteReference, SignatureState::NotVerified, '0.1.0', null, true, 'https://cai-manifests.example.com/manifests/abc?x=1' ) );
		$this->store( $unreadable, new DetectionResult( Status::NoMarker, array(), null, null, C2paPresence::Embedded, SignatureState::NotVerified, '0.1.0', null, false ) );

		$panel = new AnalysisPanel( $this->repository );
		$html  = $panel->summary( $remote );
		$this->assertStringContainsString( 'Content Credentials: reference to a remote manifest, not retrieved or verified <code class="imprinta-analysis__uri">https://cai-manifests.example.com/manifests/abc?x=1</code>', $html );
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
		$this->assertStringContainsString( '<dt>Tool</dt><dd>&lt;script&gt;alert(1)&lt;/script&gt;</dd>', $html );
		$this->assertStringContainsString( '<dt>Creation date</dt>', $html );
		$this->assertStringContainsString( '<dt>C2PA</dt><dd>None found</dd>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );

		// Signals are a list: type, then "container · confidence · scope", then the value on its own line.
		$this->assertStringNotContainsString( '<table', $html );
		$this->assertStringContainsString( '<p class="imprinta-analysis__group" id="imprinta-deciding-' . $id . '">Deciding signal</p><ul class="imprinta-analysis__signals" role="list" aria-labelledby="imprinta-deciding-' . $id . '"><li><strong class="imprinta-analysis__signal-type">Digital Source Type</strong><span class="imprinta-analysis__signal-meta">XMP · High · This file</span><code class="imprinta-analysis__signal-value">http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia</code></li>', $html );
		$this->assertStringContainsString( '<span class="imprinta-analysis__signal-meta">EXIF · Low · This file</span><code class="imprinta-analysis__signal-value">&lt;img src=x onerror=alert(1)&gt;</code>', $html );

		$this->assertStringContainsString( '>Confirmations</p>', $html );
		$this->assertStringNotContainsString( 'Other AI traces', $html );
		$this->assertStringNotContainsString( 'Other information', $html, 'An empty group is left out.' );

		// The file name once, as the path in the technical details; the hash shortened on screen but whole in the text.
		$this->assertSame( 1, substr_count( $html, 'photo.jpg' ) );
		$this->assertStringContainsString( 'Analysed file: 2026/12/photo.jpg', $html );
		$this->assertStringContainsString( 'Rules version: 1.0', $html );
		$this->assertStringContainsString( 'SHA-256: <code class="imprinta-analysis__hash" title="' . $hash . '">aaaaaaaa<span class="imprinta-analysis__hash-middle">' . str_repeat( 'b', 48 ) . '</span>cccccccc</code>', $html );
		$this->assertStringNotContainsString( '<a ', $html, 'The hash is never a link.' );
	}

	public function test_iptc_and_c2pa_each_say_in_words_what_they_contribute(): void {
		$id        = $this->attachment();
		$source    = static fn( string $code, Container $container ): Signal => new Signal( SignalKind::DigitalSourceType, 'http://cv.iptc.org/newscodes/digitalsourcetype/' . $code, $container, Confidence::High );
		$parameter = new Signal( SignalKind::GenerationParameters, 'parameters', Container::PngText, Confidence::Medium );
		$mention   = new Signal( SignalKind::AiMention, 'AI generated', Container::Xmp, Confidence::Low, field: 'title' );
		$panel     = new AnalysisPanel( $this->repository );
		$store     = fn( Status $status, array $signals, string $rules ) => $this->store( $id, new DetectionResult( $status, $signals, null, null, C2paPresence::Embedded, SignatureState::NotVerified, '0.1.0', rules_version: $rules ) );

		$store( Status::Generated, array( $parameter, $mention, $source( 'digitalCapture', Container::C2pa ) ), PhpDetector::RULES_VERSION );
		$html = $panel->summary( $id );
		$this->assertStringContainsString( '<dt>IPTC (Digital Source Type)</dt><dd>None found</dd><dt>C2PA</dt><dd>Present, does not declare AI</dd><dt>Signature</dt><dd>Not verified</dd>', $html );
		$this->assertMatchesRegularExpression( '#>Deciding signal</p>.*Generation parameters.*>Other AI traces</p>.*AI mention.*>Other information</p>.*digitalCapture</code><span class="imprinta-analysis__signal-reason">This value is not an AI marker</span>.*>About this analysis</p><ul class="imprinta-analysis__about" role="list" aria-labelledby="imprinta-about-' . $id . '">.*Rules version#s', $html );
		$this->assertStringNotContainsString( 'Confirmations', $html );

		$store( Status::Review, array( $source( 'composite', Container::Xmp ) ), PhpDetector::RULES_VERSION );
		$this->assertStringContainsString( '<dt>IPTC (Digital Source Type)</dt><dd>Present, does not clearly declare AI</dd>', $panel->summary( $id ) );

		// The reason names the Detected status, so it stays true after a Manual choice.
		$store( Status::Edited, array( $source( 'compositeWithTrainedAlgorithmicMedia', Container::Xmp ), $parameter ), PhpDetector::RULES_VERSION );
		$this->repository->save_manual_choice( $id, ManualChoice::Generated, 1 );
		$this->assertStringContainsString( '>Conflicts with the detected status: Edited with AI</span>', $panel->summary( $id ) );
		$this->repository->save_manual_choice( $id, ManualChoice::Auto, 1 );

		// An AI disclosure is information only, but the manifest is not said to declare nothing.
		$store( Status::NoMarker, array( new Signal( SignalKind::AiDisclosure, 'present', Container::C2pa, Confidence::Low ) ), PhpDetector::RULES_VERSION );
		$html = $panel->summary( $id );
		$this->assertStringContainsString( '<dt>C2PA</dt><dd>Present, with an AI disclosure (information only: the plugin does not use it to set the detected status)</dd>', $html );
		$this->assertStringContainsString( '<strong class="imprinta-analysis__status">No marker found</strong>', $html );

		// Earlier rules: what was found is still said, and nothing is called absent.
		$store( Status::Generated, array( $source( 'trainedAlgorithmicMedia', Container::Xmp ) ), '1.0' );
		$this->assertStringContainsString( '<dt>IPTC (Digital Source Type)</dt><dd>Declares AI (to analyse again: read with earlier detection rules)</dd>', $panel->summary( $id ) );
		$store( Status::NoMarker, array(), '1.0' );
		$this->assertStringContainsString( '<dt>IPTC (Digital Source Type)</dt><dd>To analyse again: read with earlier detection rules</dd>', $panel->summary( $id ) );
	}

	public function test_technical_details_show_the_field_of_a_mention_and_the_skipped_text(): void {
		$id      = $this->attachment();
		$mention = new Signal( SignalKind::AiMention, 'AI generated', Container::JpegComment, Confidence::Low, field: 'Comment' );
		$this->store( $id, new DetectionResult( Status::Review, array( $mention ), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0', skipped_text: array( new SkippedText( Container::PngText, 'Description' ) ) ) );

		$html = ( new AnalysisPanel( $this->repository ) )->summary( $id );

		$this->assertStringContainsString( '<dt>Signal type</dt><dd>AI mention in free text</dd>', $html );
		$this->assertStringContainsString( '<span class="imprinta-analysis__signal-meta">JPEG comment · Low · This file</span><code class="imprinta-analysis__signal-value">Comment: AI generated</code>', $html );
		$this->assertStringContainsString( 'Metadata that could not be read and was skipped: Description (PNG text chunk).', $html );
		$this->assertStringNotContainsString( '<dt>Error</dt>', $html );
	}

	public function test_an_aigc_label_is_named_so_and_says_in_words_what_it_states(): void {
		$id     = $this->attachment();
		$labels = array( new Signal( SignalKind::AigcLabel, 'generated', Container::Xmp, Confidence::Medium ), new Signal( SignalKind::AigcLabel, 'uncertain', Container::PngText, Confidence::Low ) );
		$this->store( $id, new DetectionResult( Status::Generated, $labels, null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' ) );

		$html = ( new AnalysisPanel( $this->repository ) )->summary( $id );

		$this->assertStringContainsString( '<dt>Signal type</dt><dd>AIGC label</dd>', $html );
		$this->assertStringContainsString( '<code class="imprinta-analysis__signal-value">States generated or synthesised content</code>', $html );
		$this->assertStringContainsString( '<code class="imprinta-analysis__signal-value">Does not state generated content with certainty, or cannot be read</code>', $html );
	}

	public function test_a_declared_watermark_is_said_to_be_declared_not_seen_and_not_a_sign_of_ai(): void {
		$id    = $this->attachment();
		$marks = array( new Signal( SignalKind::DeclaredWatermark, 'com.adobe.trustmark.P', Container::C2pa, Confidence::Low ), new Signal( SignalKind::DeclaredWatermark, '', Container::C2pa, Confidence::Low ) );
		$this->store( $id, new DetectionResult( Status::NoMarker, $marks, null, null, C2paPresence::Embedded, SignatureState::NotVerified, '0.1.0' ) );

		$html = ( new AnalysisPanel( $this->repository ) )->summary( $id );

		$this->assertStringContainsString( '<strong class="imprinta-analysis__status">No marker found</strong>', $html );
		$this->assertStringNotContainsString( '<dt>Signal type</dt>', $html, 'It decides nothing.' );
		$this->assertStringContainsString( '<strong class="imprinta-analysis__signal-type">Watermark declared in the Content Credentials (information only)</strong>', $html );
		$this->assertStringContainsString( '<code class="imprinta-analysis__signal-value">com.adobe.trustmark.P</code>', $html );
		$this->assertStringContainsString( '<code class="imprinta-analysis__signal-value">Algorithm not named</code>', $html );
		$this->assertStringContainsString( 'The plugin does not look for it in the pixels, and it does not mean the image is AI.', $html );
	}

	public function test_summary_shows_only_rows_with_something_to_say(): void {
		$id = $this->attachment();
		$this->store( $id, self::result( Status::Generated ) );
		$panel = new AnalysisPanel( $this->repository );

		$html = $panel->summary( $id );
		$this->assertStringContainsString( '<dt>Status</dt><dd><strong class="imprinta-analysis__status">Generated with AI</strong></dd>', $html );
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
		$this->assertStringContainsString( 'data-imprinta-analysis', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertMatchesRegularExpression( '/data-imprinta-rescan-url="[^"]*_locale=user"/', $html, 'Answers come in the user’s language, like the screen.' );
		$this->assertStringNotContainsString( ' name=', $html, 'No input the modal or the edit form would submit.' );
		$this->assertStringContainsString( '<button type="button" class="button" data-imprinta-save aria-disabled="true">', $html, 'The select shows the stored choice: nothing to save yet.' );
		$this->assertStringContainsString( '<a href="' . esc_url( admin_url( 'upload.php?page=imprinta-scan&tab=how-it-works' ) ) . '">How the analysis works</a>', $html, 'A link to the How it works tab.' );
		$this->assertSame( '', $this->section( $pdf ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', $this->section( $image ) );
	}

	public function test_other_plugins_add_content_between_the_choice_and_its_button(): void {
		$id = $this->attachment();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertStringContainsString( '</select> <button type="button" class="button" data-imprinta-save', $this->section( $id ), 'With nothing added, the section is unchanged.' );
		$this->assertStringNotContainsString( 'data-imprinta-added', $this->section( $id ) );
		$this->assertNull( $this->call( 'GET', $id, 'analysis' )->get_data()['added_html'] );

		add_action(
			'imprinta_analysis_section',
			static function ( int $attachment_id ): void {
				printf( '<input data-imprinta-context="my_reason"> Image %d: %s', (int) $attachment_id, esc_html( imprinta_get_status( $attachment_id ) ) );
			}
		);

		$this->assertStringContainsString( '</select> <div class="imprinta-analysis__added" data-imprinta-added><input data-imprinta-context="my_reason"> Image ' . $id . ': error</div> <button type="button" class="button" data-imprinta-save', $this->section( $id ) );
		$this->assertSame(
			'<input data-imprinta-context="my_reason"> Image ' . $id . ': edited',
			$this->call( 'POST', $id, 'manual-choice', array( 'choice' => 'edited' ) )->get_data()['added_html'],
			'Rendered again after the save.'
		);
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

		$request = new WP_REST_Request( $method, '/imprinta/v1/attachments/' . $id . '/' . $route );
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
		$html = get_attachment_fields_to_edit( $post )['imprinta_analysis']['html'] ?? '';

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
}
