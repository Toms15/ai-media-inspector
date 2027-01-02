<?php
/**
 * REST endpoints of a single media item's Analysis.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Rest;

use Imprinta\Admin\AnalysisPanel;
use Imprinta\Admin\Wording;
use Imprinta\Analysis\Analyzer;
use Imprinta\Domain\IptcOrigin;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\WriteMode;
use Imprinta\Domain\WriteRecord;
use Imprinta\Metadata\MarkerWriting;
use Imprinta\Metadata\Refusal;
use Imprinta\Metadata\WriteOutcome;
use Imprinta\Metadata\WriteRefused;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\ManualChoices;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `imprinta/v1/attachments/<id>/analysis` (read), `/rescan`, `/manual-choice`
 * and `/write-marker` (Marker writing, ADR 0018).
 * Every route needs `upload_files` plus `edit_post` on the attachment; with
 * cookie authentication WordPress also requires the `wp_rest` nonce
 * (`X-WP-Nonce`), without which the request runs as a logged-out user and is
 * refused. The data is private: none of it reaches the public REST API.
 */
final class AnalysisController {

	public const NAMESPACE = 'imprinta/v1';

	/**
	 * Builds the controller.
	 *
	 * @param Analyzer           $analyzer   Runs Analyses.
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 * @param ManualChoices      $choices    Records Manual choices.
	 * @param AnalysisPanel      $panel      Renders the representation.
	 * @param MarkerWriting      $writing    Marker writing.
	 */
	public function __construct(
		private readonly Analyzer $analyzer,
		private readonly AnalysisRepository $repository,
		private readonly ManualChoices $choices,
		private readonly AnalysisPanel $panel,
		private readonly MarkerWriting $writing,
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
					'choice'  => array(
						'type'     => 'string',
						'enum'     => array_column( ManualChoice::cases(), 'value' ),
						'required' => true,
					),
					// Values for other plugins; ManualChoices checks their shape.
					'context' => array(
						'type'    => 'object',
						'default' => array(),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			$base . '/write-marker',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'write_marker' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => $id + array(
					'origin'       => array(
						'type'     => 'string',
						'enum'     => array_column( IptcOrigin::cases(), 'value' ),
						'required' => true,
					),
					// Checked raw in the callback, so a refusal says why in its own message.
					'ai_system'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'names_system' => array(
						'type'    => 'boolean',
						'default' => false,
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
			'imprinta_rest_forbidden',
			__( 'Sorry, you are not allowed to change the AI analysis of this media item.', 'imprinta-ai-image-provenance' ),
			array( 'status' => rest_authorization_required_code() )
		);

		if ( ! current_user_can( 'upload_files' ) ) {
			return $forbidden;
		}

		$attachment_id = self::id( $request );
		// Only images are analysed: another file stays `not_scanned` (ADR 0011).
		if ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'imprinta_rest_invalid_id', __( 'Invalid media item ID.', 'imprinta-ai-image-provenance' ), array( 'status' => 404 ) );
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
		$this->analyzer->analyse_again( $attachment_id );

		/* translators: %s: status of the media item after the analysis. */
		$message = sprintf( __( 'Analysis updated. Status: %s.', 'imprinta-ai-image-provenance' ), Wording::effective( $this->repository->effective_status( $attachment_id ) ) );

		return new WP_REST_Response( $this->panel->data( $attachment_id, $message ) );
	}

	/**
	 * Stores the Manual choice with the current user and date. When another
	 * plugin refuses it, nothing is stored and its error is the response.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function set_manual_choice( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$attachment_id = self::id( $request );
		$recorded      = $this->choices->record( $attachment_id, (string) $request->get_param( 'choice' ), get_current_user_id(), (array) $request->get_param( 'context' ) );
		if ( is_wp_error( $recorded ) ) {
			return self::with_status( $recorded );
		}

		/* translators: %s: status of the media item after the choice. */
		$message = sprintf( __( 'Manual choice saved. Status: %s.', 'imprinta-ai-image-provenance' ), Wording::effective( $this->repository->effective_status( $attachment_id ) ) );

		return new WP_REST_Response( $this->panel->data( $attachment_id, $message ) );
	}

	/**
	 * The error with an HTTP error status: 422 when another plugin's refusal
	 * carries none, or one outside 400-599 that the section's script could
	 * take for success.
	 *
	 * @param WP_Error $error Error.
	 */
	private static function with_status( WP_Error $error ): WP_Error {
		$data   = $error->get_error_data();
		$data   = is_array( $data ) ? $data : array();
		$status = $data['status'] ?? null;
		if ( ! is_numeric( $status ) || (int) $status < 400 || (int) $status > 599 ) {
			$error->add_data( array( 'status' => 422 ) + $data );
		}

		return $error;
	}

	/**
	 * Marker writing: on a Marked copy (201, with a link to it) or, when the
	 * site turned it on, on this attachment's files (200, with the section
	 * data). A refusal changes nothing and says why.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function write_marker( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$attachment_id = self::id( $request );
		$origin        = IptcOrigin::from( (string) $request->get_param( 'origin' ) );
		$raw           = $request->get_param( 'ai_system' );
		if ( ! self::valid_ai_system( $raw ) ) {
			return self::invalid_ai_system();
		}
		$ai_system = trim( sanitize_text_field( (string) $raw ) );

		try {
			$outcome = $this->writing->write( $attachment_id, $origin, '' === $ai_system ? null : $ai_system, true === $request->get_param( 'names_system' ) );
		} catch ( WriteRefused $refusal ) {
			return self::refused( $refusal );
		} catch ( \InvalidArgumentException ) {
			return self::invalid_ai_system();
		}

		$message = self::written( $outcome );
		if ( WriteMode::Original === $outcome->mode || ! $outcome->written ) {
			return new WP_REST_Response( $this->panel->data( $attachment_id, $message ) );
		}

		return new WP_REST_Response(
			array(
				'id'      => $outcome->attachment_id,
				'url'     => get_edit_post_link( $outcome->attachment_id, 'raw' ),
				'link'    => __( 'Open the marked copy', 'imprinta-ai-image-provenance' ),
				'message' => $message,
			),
			201
		);
	}

	/**
	 * Whether an AI system name may be written: plain text, no control
	 * character, within the byte budget of the Label texts. The writer
	 * applies the same rule.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function valid_ai_system( mixed $value ): bool {
		$valid = is_string( $value )
			&& 1 === preg_match( '/^[^\p{Cc}]*$/uD', $value )
			&& strlen( trim( sanitize_text_field( $value ) ) ) <= WriteRecord::MAX_AI_SYSTEM_BYTES;

		return $valid;
	}

	/**
	 * The error for an AI system name that cannot be written.
	 */
	private static function invalid_ai_system(): WP_Error {
		return new WP_Error(
			'rest_invalid_param',
			sprintf(
				/* translators: %d: maximum length in bytes. */
				__( 'The AI system name must be plain text on one line, at most %d bytes long (letters with accents count as two bytes or more). Nothing was changed.', 'imprinta-ai-image-provenance' ),
				WriteRecord::MAX_AI_SYSTEM_BYTES
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * The message after a Marker writing.
	 *
	 * @param WriteOutcome $outcome What was done.
	 */
	private static function written( WriteOutcome $outcome ): string {
		if ( ! $outcome->written ) {
			return __( 'The file already carries this Digital Source Type: nothing was written.', 'imprinta-ai-image-provenance' );
		}

		$message = WriteMode::Copy === $outcome->mode
			? __( 'A marked copy was created in the Media Library. This image was not changed.', 'imprinta-ai-image-provenance' )
			: __( 'The Digital Source Type was written to this image’s files.', 'imprinta-ai-image-provenance' );
		if ( array() !== $outcome->skipped ) {
			$message .= ' ' . sprintf(
				/* translators: %s: comma-separated file names of image sizes. */
				__( 'These sizes do not carry it, because their format cannot be written or they could not be read: %s.', 'imprinta-ai-image-provenance' ),
				implode( ', ', array_keys( $outcome->skipped ) )
			);
		}

		return $message;
	}

	/**
	 * A refusal as a REST error: what was found and why nothing changed.
	 * A different AI system name comes back as `existing_ai_system`, so the
	 * form can show and prefill it.
	 *
	 * @param WriteRefused $refusal Refusal.
	 */
	private static function refused( WriteRefused $refusal ): WP_Error {
		$format   = '' === $refusal->format ? __( 'image', 'imprinta-ai-image-provenance' ) : $refusal->format;
		$existing = (string) $refusal->existing;
		$nothing  = __( 'Nothing was changed.', 'imprinta-ai-image-provenance' );
		$data     = array();

		switch ( $refusal->reason ) {
			case Refusal::AlreadyMarked:
				$status  = 409;
				$message = __( 'This image is already detected as generated or edited with AI: there is nothing to add.', 'imprinta-ai-image-provenance' );
				break;
			case Refusal::UnsupportedFormat:
				$status  = 415;
				$message = '' === $refusal->format
					? __( 'Writing is possible only on JPEG, PNG and WebP images.', 'imprinta-ai-image-provenance' )
					/* translators: %s: image format, AVIF or HEIC. */
					: sprintf( __( 'Writing is possible only on JPEG, PNG and WebP images, not on %s.', 'imprinta-ai-image-provenance' ), $refusal->format );
				break;
			case Refusal::C2pa:
				$status  = 409;
				$message = __( 'This image has C2PA provenance (an embedded manifest or a remote manifest reference). Writing would invalidate its signature, so it is never written.', 'imprinta-ai-image-provenance' );
				break;
			case Refusal::DifferentSourceType:
				$status = 409;
				/* translators: %s: Digital Source Type found in the file. */
				$message = sprintf( __( 'The file already carries another Digital Source Type: %s. The plugin only adds and never replaces it.', 'imprinta-ai-image-provenance' ), $existing );
				break;
			case Refusal::DifferentAiSystem:
				$status                     = 409;
				$data['existing_ai_system'] = $existing;
				/* translators: %s: AI system name found in the file. */
				$message = sprintf( __( 'The file already names another AI system: %s. The field now shows it; write again with this name or leave the field empty.', 'imprinta-ai-image-provenance' ), $existing );
				break;
			case Refusal::ExtendedXmp:
				$status = 422;
				/* translators: %s: image format, JPEG, PNG or WebP. */
				$message = sprintf( __( 'This %s has Extended XMP, which the plugin does not rewrite.', 'imprinta-ai-image-provenance' ), $format );
				break;
			case Refusal::MultiplePackets:
				$status = 422;
				/* translators: %s: image format, JPEG, PNG or WebP. */
				$message = sprintf( __( 'This %s has more than one XMP packet, so it is unclear which one to change.', 'imprinta-ai-image-provenance' ), $format );
				break;
			case Refusal::PictureIndex:
				$status  = 422;
				$message = __( 'This JPEG holds other pictures, such as a preview, with their index before the XMP metadata. Writing would make the index wrong, and other programs could no longer find them.', 'imprinta-ai-image-provenance' );
				break;
			case Refusal::TooLarge:
				$status = 422;
				/* translators: %s: image format, JPEG, PNG or WebP. */
				$message = sprintf( __( 'The XMP metadata of this %s is too large to rewrite safely.', 'imprinta-ai-image-provenance' ), $format );
				break;
			case Refusal::SizeMismatch:
				$status = 422;
				/* translators: %s: image format, WebP. */
				$message = sprintf( __( 'The size stated inside this %s is not the one WordPress recorded for it, so it cannot be written safely.', 'imprinta-ai-image-provenance' ), $format );
				break;
			case Refusal::Malformed:
				$status = 422;
				/* translators: %s: image format, JPEG, PNG or WebP. */
				$message = sprintf( __( 'This %s has a damaged structure or unreadable XMP metadata, so it cannot be written safely.', 'imprinta-ai-image-provenance' ), $format );
				break;
			default:
				$status  = 500;
				$message = __( 'The image files could not be read or saved.', 'imprinta-ai-image-provenance' );
		}

		if ( '' !== $refusal->file_name ) {
			/* translators: %s: file name of the image or of one of its sizes. */
			$message .= ' ' . sprintf( __( 'File: %s.', 'imprinta-ai-image-provenance' ), $refusal->file_name );
		}

		return new WP_Error( 'imprinta_write_' . $refusal->reason->value, $message . ' ' . $nothing, array( 'status' => $status ) + $data );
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
