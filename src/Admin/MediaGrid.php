<?php
/**
 * Adds the effective AI status indicator to Media Library grid thumbnails.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Storage\AnalysisRepository;
use WP_Post;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Enriches admin media data and decorates thumbnails for the two AI statuses.
 */
final class MediaGrid {

	/**
	 * Script and style handles.
	 */
	public const HANDLE = 'aimi-media-grid';

	/**
	 * Builds the grid integration.
	 *
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 */
	public function __construct( private readonly AnalysisRepository $repository ) {}

	/**
	 * Adds hooks used by the Media Library grid.
	 */
	public function register(): void {
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'add_status' ), 10, 2 );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the Effective status to the authenticated admin media response.
	 * For an image the user may upload, `aimiStatus` and `aimiStatusLabel`
	 * are always present, and empty unless the status is "Generated with AI"
	 * or "Edited with AI", so a refreshed model drops a badge that no longer
	 * applies.
	 *
	 * @param array<string, mixed>|mixed $response   Attachment data.
	 * @param WP_Post|mixed              $attachment Attachment.
	 * @return array<string, mixed>|mixed Attachment data.
	 */
	public function add_status( $response, $attachment ) {
		if (
			! is_admin()
			|| ! is_array( $response )
			|| ! $attachment instanceof WP_Post
			|| ! wp_attachment_is_image( $attachment )
			|| ! current_user_can( 'upload_files' )
		) {
			return $response;
		}

		$status    = $this->repository->effective_status( $attachment->ID );
		$ai_status = EffectiveStatus::is_labelled( $status );

		$response['aimiStatus']      = $ai_status ? $status->value : '';
		$response['aimiStatusLabel'] = $ai_status ? Wording::effective( $status ) : '';

		return $response;
	}

	/**
	 * Loads the grid decorator wherever core enqueues the media library.
	 */
	public function enqueue(): void {
		if ( ! is_admin() ) {
			return;
		}

		wp_enqueue_script_module( self::HANDLE, plugins_url( 'assets/js/media-grid.js', PLUGIN_FILE ), array(), VERSION );
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/media-grid.css', PLUGIN_FILE ), array(), VERSION );
	}
}
