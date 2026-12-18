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
use AiMediaInspector\Domain\IptcOrigin;
use AiMediaInspector\Metadata\IptcXmpWriter;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;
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
	 * @param SettingsStore|null $settings   Per-site settings.
	 */
	public function __construct(
		private readonly Analyzer $analyzer,
		private readonly AnalysisRepository $repository,
		private readonly AnalysisPanel $panel,
		private readonly ?SettingsStore $settings = null,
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
			$base . '/iptc-copy',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_iptc_copy' ),
				'permission_callback' => array( $this, 'can_edit' ),
				'args'                => $id + array(
					'origin'        => array(
						'type'     => 'string',
						'enum'     => array_column( IptcOrigin::cases(), 'value' ),
						'required' => true,
					),
					'ai_system'     => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'public_notice' => array(
						'type'     => 'boolean',
						'required' => false,
					),
				),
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
	 * Writes the declaration to the existing attachment and each WordPress
	 * image size. A temporary backup of every file allows rollback if any write
	 * fails partway through.
	 *
	 * @param int             $attachment_id Attachment being updated.
	 * @param string          $source        Main attached file.
	 * @param IptcOrigin      $origin        Declared origin.
	 * @param string          $ai_system     Optional AI system name.
	 * @param WP_REST_Request $request       Request values for the public notice.
	 */
	private function update_original_iptc( int $attachment_id, string $source, IptcOrigin $origin, string $ai_system, WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$paths    = array( $source );
		$base     = dirname( $source );
		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $metadata ) ) {
			if ( isset( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) ) {
				$paths[] = trailingslashit( $base ) . wp_basename( $metadata['original_image'] );
			}
			foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
				if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) ) {
					$paths[] = trailingslashit( $base ) . wp_basename( $size['file'] );
				}
			}
		}

		try {
			$this->write_iptc_transaction( array_unique( array_filter( $paths, 'is_file' ) ), $origin, $ai_system );
		} catch ( \RuntimeException ) {
			return new WP_Error( 'aimi_iptc_write_failed', __( 'The original or one of its generated sizes could not be safely updated. No changes were kept.', 'ai-media-inspector' ), array( 'status' => 415 ) );
		}

		$this->analyzer->analyse( $attachment_id );
		$choice = match ( $origin ) {
			IptcOrigin::Generated => ManualChoice::Generated,
			IptcOrigin::Edited    => ManualChoice::Edited,
			IptcOrigin::NoAi      => ManualChoice::NotAi,
			IptcOrigin::Unknown   => ManualChoice::Auto,
		};
		$this->repository->save_manual_choice( $attachment_id, $choice, get_current_user_id() );
		update_post_meta( $attachment_id, AnalysisRepository::PUBLIC_NOTICE, true === $request->get_param( 'public_notice' ) ? '1' : '0' );

		$message = null === $origin->digital_source_type()
			? __( 'The original media file was updated. No Digital Source Type value was written for this origin.', 'ai-media-inspector' )
			: __( 'The original media file and its generated sizes were updated with IPTC metadata.', 'ai-media-inspector' );

		return new WP_REST_Response(
			array(
				'id'         => $attachment_id,
				'url'        => get_edit_post_link( $attachment_id, 'raw' ),
				'open_label' => __( 'Open this media item', 'ai-media-inspector' ),
				'message'    => $message,
			),
			200
		);
	}

	/**
	 * Writes all image files as one best-effort transaction with rollback.
	 *
	 * @param string[]   $paths     Existing image paths.
	 * @param IptcOrigin $origin    Declared origin.
	 * @param string     $ai_system Optional AI system name.
	 * @throws \RuntimeException When a write fails; prior files are restored.
	 */
	private function write_iptc_transaction( array $paths, IptcOrigin $origin, string $ai_system ): void {
		$backups = array();
		try {
			foreach ( $paths as $path ) {
				$backup = tempnam( dirname( $path ), '.aimi-backup-' );
				if ( false === $backup ) {
					throw new \RuntimeException( 'Could not back up an image before writing IPTC.' );
				}
				if ( ! copy( $path, $backup ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Creates a rollback copy next to the original.
					wp_delete_file( $backup );
					throw new \RuntimeException( 'Could not back up an image before writing IPTC.' );
				}
				$mode = fileperms( $path );
				if ( false !== $mode ) {
					chmod( $backup, $mode & 0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve the source mode for rollback.
				}
				$backups[ $path ] = $backup;
			}

			$writer = new IptcXmpWriter();
			foreach ( $paths as $path ) {
				$writer->write( $path, $origin->digital_source_type(), '' !== $ai_system ? $ai_system : null );
			}
		} catch ( \Throwable ) {
			foreach ( $backups as $path => $backup ) {
				if ( is_file( $backup ) && ! rename( $backup, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- The rollback file is in the same directory, so replacement is atomic.
					copy( $backup, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Fallback to restore the backed-up image.
					wp_delete_file( $backup );
				}
			}
			throw new \RuntimeException( 'IPTC write failed; image files were restored.' );
		}

		foreach ( $backups as $backup ) {
			wp_delete_file( $backup );
		}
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
	 * Creates a new JPEG attachment copy, writes IPTC XMP on its original and
	 * generated image sizes, and optionally sets the plugin's public label choice.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_iptc_copy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$source_id = self::id( $request );
		$origin    = IptcOrigin::from( (string) $request->get_param( 'origin' ) );
		$ai_system = wp_html_excerpt( sanitize_text_field( (string) $request->get_param( 'ai_system' ) ), 255, '' );
		if ( null === $origin->digital_source_type() ) {
			$ai_system = '';
		}
		$mime_type = get_post_mime_type( $source_id );
		if ( ! in_array( $mime_type, array( 'image/jpeg', 'image/png' ), true ) ) {
			return new WP_Error( 'aimi_iptc_unsupported', __( 'IPTC writing currently supports JPEG and PNG images. This image was not changed.', 'ai-media-inspector' ), array( 'status' => 415 ) );
		}

		$source = get_attached_file( $source_id, true );
		$post   = get_post( $source_id );
		if ( ! is_string( $source ) || ! is_file( $source ) || ! $post instanceof \WP_Post ) {
			return new WP_Error( 'aimi_iptc_source_missing', __( 'The source image file is missing.', 'ai-media-inspector' ), array( 'status' => 400 ) );
		}
		if ( ( $this->settings ?? new SettingsStore() )->get()->iptc_update_original ) {
			return $this->update_original_iptc( $source_id, $source, $origin, $ai_system, $request );
		}
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || ! wp_mkdir_p( $uploads['path'] ) ) {
			return new WP_Error( 'aimi_iptc_upload_dir', __( 'The Media Library upload folder is not writable.', 'ai-media-inspector' ), array( 'status' => 500 ) );
		}
		$filename = wp_unique_filename( $uploads['path'], wp_basename( $source ) );
		$target   = trailingslashit( $uploads['path'] ) . $filename;
		if ( ! copy( $source, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Creates the requested copy in the Media Library.
			return new WP_Error( 'aimi_iptc_copy_failed', __( 'The source image could not be copied.', 'ai-media-inspector' ), array( 'status' => 500 ) );
		}

		/* translators: %s: the source image title. */
		$title  = sprintf( __( '%s (IPTC copy)', 'ai-media-inspector' ), $post->post_title );
		$new_id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime_type,
				'post_title'     => $title,
				'post_content'   => $post->post_content,
				'post_excerpt'   => $post->post_excerpt,
				'post_status'    => 'inherit',
				'post_author'    => get_current_user_id(),
			),
			$target,
			(int) $post->post_parent,
			true
		);
		if ( is_wp_error( $new_id ) ) {
			wp_delete_file( $target );
			return $new_id;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		// XMP shares JPEG's APP1 marker; PHP's EXIF reader warns on a non-EXIF
		// APP1 segment when copying an image that already contains XMP.
		$previous_handler = null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Suppress only the known XMP/EXIF warning during core thumbnail generation; delegate all other warnings.
		$previous_handler = set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ) use ( &$previous_handler ): bool {
				if ( str_contains( $message, 'Incorrect APP1 Exif Identifier Code' ) ) {
					return true;
				}
				return is_callable( $previous_handler ) ? (bool) $previous_handler( $severity, $message, $file, $line ) : false;
			}
		);
		try {
			$metadata = wp_generate_attachment_metadata( $new_id, $target );
		} finally {
			restore_error_handler();
		}
		if ( ! is_array( $metadata ) ) {
			wp_delete_attachment( $new_id, true );
			return new WP_Error( 'aimi_iptc_metadata_failed', __( 'WordPress could not generate image sizes for the copy.', 'ai-media-inspector' ), array( 'status' => 500 ) );
		}
		wp_update_attachment_metadata( $new_id, $metadata );

		$paths = array( get_attached_file( $new_id, true ) );
		$base  = dirname( (string) $paths[0] );
		if ( isset( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) ) {
			$paths[] = trailingslashit( $base ) . wp_basename( $metadata['original_image'] );
		}
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) ) {
				$paths[] = trailingslashit( $base ) . wp_basename( $size['file'] );
			}
		}
		try {
			$writer = new IptcXmpWriter();
			foreach ( array_unique( array_filter( $paths, 'is_string' ) ) as $path ) {
				if ( is_file( $path ) ) {
					$writer->write( $path, $origin->digital_source_type(), '' !== $ai_system ? $ai_system : null );
				}
			}
		} catch ( \RuntimeException ) {
			wp_delete_attachment( $new_id, true );
			return new WP_Error( 'aimi_iptc_write_failed', __( 'The copy or one of its generated sizes could not be safely updated. No new attachment was kept.', 'ai-media-inspector' ), array( 'status' => 415 ) );
		}
		$this->analyzer->analyse( $new_id );

		$choice = match ( $origin ) {
			IptcOrigin::Generated => ManualChoice::Generated,
			IptcOrigin::Edited    => ManualChoice::Edited,
			IptcOrigin::NoAi      => ManualChoice::NotAi,
			IptcOrigin::Unknown   => ManualChoice::Auto,
		};
		if ( IptcOrigin::Unknown !== $origin ) {
			$this->repository->save_manual_choice( $new_id, $choice, get_current_user_id() );
		}
		update_post_meta( $new_id, AnalysisRepository::PUBLIC_NOTICE, true === $request->get_param( 'public_notice' ) ? '1' : '0' );

		$message = null === $origin->digital_source_type()
			? __( 'A new Media Library copy was created. No Digital Source Type value was written for this origin.', 'ai-media-inspector' )
			: __( 'A new Media Library copy was created with IPTC metadata.', 'ai-media-inspector' );

		return new WP_REST_Response(
			array(
				'id'         => $new_id,
				'url'        => get_edit_post_link( $new_id, 'raw' ),
				'open_label' => __( 'Open the new copy', 'ai-media-inspector' ),
				'message'    => $message,
			),
			201
		);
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
