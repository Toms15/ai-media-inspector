<?php
/**
 * Puts the "AI analysis" section in the media modal and edit screen.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use WP_Post;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * One `attachment_fields_to_edit` field reaches both places: the Media
 * Library modal's compat fields and the attachment edit screen. The field
 * has no form input of its own, so neither the modal's compat save nor the
 * edit form ever submits it; the script talks to the REST API instead.
 */
final class MediaFields {

	/**
	 * Script module ID and style handle.
	 */
	public const HANDLE = 'aimi-media-analysis';

	/**
	 * Builds the fields.
	 *
	 * @param AnalysisPanel $panel Renders the section.
	 */
	public function __construct( private readonly AnalysisPanel $panel ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'attachment_fields_to_edit', array( $this, 'add_field' ), 10, 2 );
		add_action( 'wp_enqueue_media', array( $this, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_on_edit_screen' ) );
	}

	/**
	 * Adds the section to an image's fields, for users who can edit it.
	 *
	 * @param array<string, mixed>|mixed $fields     Attachment fields.
	 * @param WP_Post|mixed              $attachment Attachment.
	 * @return array<string, mixed>|mixed The fields.
	 */
	public function add_field( $fields, $attachment ) {
		if (
			! is_array( $fields )
			|| ! $attachment instanceof WP_Post
			|| ! wp_attachment_is_image( $attachment )
			|| ! current_user_can( 'upload_files' )
			|| ! current_user_can( 'edit_post', $attachment->ID )
		) {
			return $fields;
		}

		$fields['aimi_analysis'] = array(
			'label'         => __( 'AI analysis', 'ai-media-inspector' ),
			'input'         => 'html',
			'html'          => $this->panel->render( $attachment->ID ),
			'show_in_edit'  => true,
			'show_in_modal' => true,
		);

		return $fields;
	}

	/**
	 * Loads the script module and style wherever the media modal loads.
	 */
	public function enqueue(): void {
		if ( ! is_admin() ) {
			return;
		}

		wp_enqueue_script_module( self::HANDLE, plugins_url( 'assets/js/media-analysis.js', PLUGIN_FILE ), array(), VERSION );
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/media-analysis.css', PLUGIN_FILE ), array(), VERSION );
	}

	/**
	 * Loads them on the attachment edit screen too.
	 */
	public function enqueue_on_edit_screen(): void {
		$screen = get_current_screen();
		if ( null !== $screen && 'post' === $screen->base && 'attachment' === $screen->post_type ) {
			$this->enqueue();
		}
	}
}
