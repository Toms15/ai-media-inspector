<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisRepository;
use DateTimeImmutable;
use WP_UnitTestCase;

/**
 * The Effective status added to the media library's attachment models.
 */
final class MediaGridTest extends WP_UnitTestCase {

	/**
	 * Stored Analyses.
	 *
	 * @var AnalysisRepository
	 */
	private AnalysisRepository $repository;

	public function set_up(): void {
		parent::set_up();
		$this->repository = new AnalysisRepository();
		set_current_screen( 'upload' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_only_generated_and_edited_effective_statuses_get_a_badge(): void {
		$cases = array(
			'detected generated'   => array( Status::Generated, ManualChoice::Auto, false, 'generated', 'Generated with AI' ),
			'detected edited'      => array( Status::Edited, ManualChoice::Auto, false, 'edited', 'Edited with AI' ),
			'manual generated'     => array( Status::NoMarker, ManualChoice::Generated, false, 'generated', 'Generated with AI' ),
			'manual edited'        => array( Status::Review, ManualChoice::Edited, false, 'edited', 'Edited with AI' ),
			'review'               => array( Status::Review, ManualChoice::Auto, false, '', '' ),
			'no marker'            => array( Status::NoMarker, ManualChoice::Auto, false, '', '' ),
			'provisional'          => array( Status::NoMarker, ManualChoice::Auto, true, '', '' ),
			'error'                => array( Status::Error, ManualChoice::Auto, false, '', '' ),
			'unsupported'          => array( Status::Unsupported, ManualChoice::Auto, false, '', '' ),
			'not AI over a Marker' => array( Status::Generated, ManualChoice::NotAi, false, '', '' ),
			'not scanned'          => array( null, ManualChoice::Auto, false, '', '' ),
		);

		foreach ( $cases as $name => [ $detected, $choice, $provisional, $status, $label ] ) {
			$id = $this->attachment( 'image/jpeg' );
			if ( null !== $detected ) {
				$result = new DetectionResult( $detected, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' );
				$this->repository->save( $id, new Analysis( $result, 'x.jpg', null, new DateTimeImmutable(), $provisional ) );
			}
			$this->repository->save_manual_choice( $id, $choice, 1 );

			$data = wp_prepare_attachment_for_js( $id );
			$this->assertIsArray( $data );
			$this->assertSame( $status, $data['aimiStatus'] ?? null, $name );
			$this->assertSame( $label, $data['aimiStatusLabel'] ?? null, $name );
		}
	}

	public function test_nothing_is_added_without_upload_files_or_for_other_files(): void {
		$image = $this->attachment( 'image/jpeg' );
		$pdf   = $this->attachment( 'application/pdf' );
		$this->repository->save_manual_choice( $image, ManualChoice::Generated, 1 );
		$this->repository->save_manual_choice( $pdf, ManualChoice::Generated, 1 );

		$this->assertArrayNotHasKey( 'aimiStatus', (array) wp_prepare_attachment_for_js( $pdf ), 'Not an image.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertArrayNotHasKey( 'aimiStatus', (array) wp_prepare_attachment_for_js( $image ), 'No upload_files.' );
	}

	/**
	 * An attachment with no file on disk.
	 *
	 * @param string $mime MIME type.
	 */
	private function attachment( string $mime ): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => 'grid-' . wp_generate_password( 6, false ) . ( 'image/jpeg' === $mime ? '.jpg' : '.pdf' ),
				'post_mime_type' => $mime,
			)
		);
	}
}
