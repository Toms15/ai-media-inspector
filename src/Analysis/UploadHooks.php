<?php
/**
 * Analyses images when they are uploaded, replaced or finalized.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Storage\AnalysisRepository;
use Throwable;
use WP_HTTP_Response;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress hooks that start an Analysis (ADR 0004):
 * - `add_attachment`: once per new attachment on every upload path;
 * - `update_attached_file`: only a signal to check size and mtime again;
 * - `wp_generate_attachment_metadata`: the Original file may now be known
 *   (`source_image`, `original_image`), or a replacer re-ran it;
 * - a REST upload from the block editor's upload queue (`generate_sub_sizes`
 *   sent in the body) with no marker: the file may be a browser-made JPEG,
 *   so the Analysis is provisional;
 * - a client-side `/sideload` of the `source_original`: the analysed file
 *   was a browser-made JPEG, so the Analysis is provisional;
 * - a client-side `/finalize`: without `source_image` the provisional
 *   Analysis becomes final, unless the upload sent `convert_format`
 *   (a HEIC-derived JPEG still waiting for its HEIC) (ADR 0011);
 * - the WP-Cron event of the Signature verifier pass (ADR 0006).
 * Every callback swallows its own failures: an upload never breaks here.
 */
final class UploadHooks {

	/**
	 * Routes of the client-side sideload and finalize endpoints (WordPress 7.1+).
	 */
	private const CLIENT_SIDE_ROUTE = '#^/wp/v2/media/(\d+)/(sideload|finalize)$#D';

	/**
	 * Builds the hooks.
	 *
	 * @param Analyzer           $analyzer   Runs Analyses.
	 * @param AnalysisRepository $repository Stored Analyses.
	 */
	public function __construct(
		private readonly Analyzer $analyzer,
		private readonly AnalysisRepository $repository,
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'add_attachment', array( $this, 'on_add_attachment' ) );
		add_filter( 'update_attached_file', array( $this, 'on_update_attached_file' ), 10, 2 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_generate_metadata' ), 20, 2 );
		add_action( 'rest_after_insert_attachment', array( $this, 'on_rest_insert' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'on_rest_response' ), 10, 3 );
		add_action( SignaturePass::HOOK, array( $this, 'on_verify_signature' ) );
	}

	/**
	 * Runs the Signature verifier pass asked for after an upload.
	 *
	 * @param int|mixed $attachment_id Attachment ID.
	 */
	public function on_verify_signature( $attachment_id ): void {
		self::safely( fn() => $this->analyzer->verify_signature( (int) $attachment_id ) );
	}

	/**
	 * Analyses a new image attachment.
	 *
	 * @param int $attachment_id New attachment.
	 */
	public function on_add_attachment( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		if ( ! str_starts_with( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
			return;
		}

		self::safely( fn() => $this->analyzer->analyse( $attachment_id, upload: true ) );
	}

	/**
	 * Re-checks a stored Analysis when the attached file is set.
	 *
	 * @param string|mixed $file          Attached file being set.
	 * @param int|mixed    $attachment_id Attachment ID.
	 * @return string|mixed The file, unchanged.
	 */
	public function on_update_attached_file( $file, $attachment_id ) {
		if ( is_string( $file ) ) {
			self::safely( fn() => $this->analyzer->recheck( (int) $attachment_id, $file ) );
		}

		return $file;
	}

	/**
	 * Re-analyses or re-checks when attachment metadata is generated.
	 *
	 * @param array<string, mixed>|mixed $metadata      Metadata about to be saved.
	 * @param int|mixed                  $attachment_id Attachment ID.
	 * @return array<string, mixed>|mixed The metadata, unchanged.
	 */
	public function on_generate_metadata( $metadata, $attachment_id ) {
		if ( is_array( $metadata ) ) {
			self::safely( fn() => $this->analyzer->metadata_changed( (int) $attachment_id, $metadata ) );
		}

		return $metadata;
	}

	/**
	 * Marks provisional a queue upload with no marker, after `add_attachment`
	 * has analysed it (the request is not reachable there). The block
	 * editor's upload-media queue always sends `generate_sub_sizes` in the
	 * body (`false` for browser processing, `true` for a HEIC canvas JPEG);
	 * the legacy media-utils upload never does, and the REST default does
	 * not count. `convert_format` in the body marks a HEIC-derived JPEG (or
	 * a file the browser does not process), which waits for `source_image`
	 * (ADR 0011).
	 *
	 * @param WP_Post|mixed         $attachment Inserted attachment.
	 * @param WP_REST_Request|mixed $request    Request.
	 * @param bool|mixed            $creating   Whether the attachment was created, not updated.
	 */
	public function on_rest_insert( $attachment, $request, $creating ): void {
		if ( true !== $creating || ! $attachment instanceof WP_Post || ! $request instanceof WP_REST_Request ) {
			return;
		}

		$body = $request->get_body_params();
		if ( array_key_exists( 'generate_sub_sizes', $body ) ) {
			self::safely( fn() => $this->analyzer->queue_upload( $attachment->ID, array_key_exists( 'convert_format', $body ) ) );
		}
	}

	/**
	 * Marks the Analysis provisional when the browser sideloads the source
	 * original (HEIC): the file read on upload was a browser-made JPEG.
	 * Settles it when `/finalize` has run.
	 *
	 * @param WP_HTTP_Response|\WP_Error|mixed $response Response.
	 * @param array<string, mixed>|mixed       $handler  Route handler.
	 * @param WP_REST_Request|mixed            $request  Request.
	 * @return WP_HTTP_Response|\WP_Error|mixed The response, unchanged.
	 */
	public function on_rest_response( $response, $handler, $request ) {
		unset( $handler );
		if (
			! $request instanceof WP_REST_Request
			|| 'POST' !== $request->get_method()
			|| is_wp_error( $response )
			|| ! preg_match( self::CLIENT_SIDE_ROUTE, $request->get_route(), $match )
		) {
			return $response;
		}

		$attachment_id = (int) $match[1];
		if ( 'finalize' === $match[2] ) {
			self::safely( fn() => $this->analyzer->finalized( $attachment_id ) );
		} elseif ( 'source_original' === $request->get_param( 'image_size' ) ) {
			self::safely( fn() => $this->repository->mark_processed_only( $attachment_id ) );
		}

		return $response;
	}

	/**
	 * Runs $work, swallowing any failure: the upload must go on.
	 *
	 * @param callable $work Work to run.
	 */
	private static function safely( callable $work ): void {
		try {
			$work();
		} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Never block an upload; the Analysis records its own errors.
		}
	}
}
