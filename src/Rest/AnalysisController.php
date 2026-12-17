<?php
/**
 * REST endpoints of a single media item's Analysis.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Rest;

use AiMediaInspector\Admin\AnalysisPanel;
use AiMediaInspector\Admin\Wording;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Storage\AnalysisRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `aimi/v1/attachments/<id>/analysis` (read), `/rescan` and `/manual-choice`.
 * Every route needs `upload_files` plus `edit_post` on the attachment; with
 * cookie authentication WordPress also requires the `wp_rest` nonce
 * (`X-WP-Nonce`), without which the request runs as a logged-out user and is
 * refused. The data is private: none of it reaches the public REST API.
 */
final class AnalysisController {

	public const NAMESPACE = 'aimi/v1';

	/**
	 * Builds the controller.
	 *
	 * @param Analyzer           $analyzer   Runs Analyses.
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 * @param AnalysisPanel      $panel      Renders the representation.
	 */
	public function __construct(
		private readonly Analyzer $analyzer,
		private readonly AnalysisRepository $repository,
		private readonly AnalysisPanel $panel,
	) {}

	/**
	 * Registers the routes (`rest_api_init`).
	 */
	public function register_routes(): void {
		$base = '/attachments/(?P<id>[\d]+)';
		$id   = array(
			'id' => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			$base . '/analysis',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_analysis' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => $id,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			$base . '/rescan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rescan' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => $id,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			$base . '/manual-choice',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_manual_choice' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => $id + array(
					// No lenient sanitizer: the schema's allow-list validates and sanitizes it as sent.
					'choice' => array(
						'type'     => 'string',
						'enum'     => array_column( ManualChoice::cases(), 'value' ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Whether the current user may read and change this attachment's
	 * Analysis: `upload_files` plus `edit_post` on an existing image attachment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function can_edit( WP_REST_Request $request ) {
		$forbidden = new WP_Error(
			'aimi_rest_forbidden',
			__( 'Sorry, you are not allowed to change the AI analysis of this media item.', 'ai-media-inspector' ),
			array( 'status' => rest_authorization_required_code() )
		);

		if ( ! current_user_can( 'upload_files' ) ) {
			return $forbidden;
		}

		$attachment_id = self::id( $request );
		// Only images are analysed: another file stays `not_scanned` (ADR 0011).
		if ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'aimi_rest_invalid_id', __( 'Invalid media item ID.', 'ai-media-inspector' ), array( 'status' => 404 ) );
		}

		return current_user_can( 'edit_post', $attachment_id ) ? true : $forbidden;
	}

	/**
	 * The stored Analysis and Manual choice.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_analysis( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->panel->data( self::id( $request ) ) );
	}

	/**
	 * Analyses the file again now. The Manual choice stays.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function rescan( WP_REST_Request $request ): WP_REST_Response {
		$attachment_id = self::id( $request );
		$this->analyzer->analyse( $attachment_id, verify: true );

		/* translators: %s: status of the media item after the analysis. */
		$message = sprintf( __( 'Analysis updated. Status: %s.', 'ai-media-inspector' ), Wording::effective( $this->repository->effective_status( $attachment_id ) ) );

		return new WP_REST_Response( $this->panel->data( $attachment_id, $message ) );
	}

	/**
	 * Stores the Manual choice with the current user and date.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function set_manual_choice( WP_REST_Request $request ): WP_REST_Response {
		$attachment_id = self::id( $request );
		$choice        = ManualChoice::from( (string) $request->get_param( 'choice' ) );
		$this->repository->save_manual_choice( $attachment_id, $choice, get_current_user_id() );

		/* translators: %s: status of the media item after the choice. */
		$message = sprintf( __( 'Manual choice saved. Status: %s.', 'ai-media-inspector' ), Wording::effective( $this->repository->effective_status( $attachment_id ) ) );

		return new WP_REST_Response( $this->panel->data( $attachment_id, $message ) );
	}

	/**
	 * The attachment ID of the route.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function id( WP_REST_Request $request ): int {
		return absint( $request->get_param( 'id' ) );
	}
}
