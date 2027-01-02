<?php
/**
 * Analyses images when they are uploaded, replaced or finalized.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Analysis;

use Throwable;
use WP_HTTP_Response;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress hooks that start an Analysis (ADR 0004):
 * - `wp_handle_upload_prefilter` and `wp_handle_sideload_prefilter`, before
 *   any other callback: the temporary file is read before a plugin can
 *   rewrite it. `pre_move_uploaded_file` and `wp_handle_upload` then only
 *   follow the file to its final path (UploadReads);
 * - `add_attachment`: once per new attachment on every upload path;
 * - `update_attached_file`: only a signal to check size and mtime again,
 *   or the file of a new attachment inserted with none;
 * - `wp_generate_attachment_metadata`: the Original file may now be known
 *   (`source_image`, `original_image`), a replacer re-ran it, an
 *   optimizer rewrote the file there, or an importer wrote the file of a
 *   new attachment straight to post meta: it runs after every other callback;
 * - `wp_update_attachment_metadata`: the last step of an upload, or a
 *   replacement whose file was set without `update_attached_file`;
 * - a REST upload from the block editor's upload queue (`generate_sub_sizes`
 *   sent in the body) with no marker: the file may be a browser-made JPEG,
 *   so the Analysis is provisional;
 * - a client-side `/sideload` of the `source_original`: the analysed file
 *   was a browser-made JPEG, so the Analysis is provisional;
 * - a client-side `/finalize`: without `source_image` the provisional
 *   Analysis becomes final, unless the upload sent `convert_format`
 *   (a HEIC-derived JPEG still waiting for its HEIC) (ADR 0011);
 * - the WP-Cron event of the Signature verifier pass (ADR 0006).
 * Files the browser sends to `/sideload` fire the upload hooks too, but are
 * derivatives of an upload already analysed: they are not followed.
 * Every callback swallows its own failures: an upload never breaks here.
 */
final class UploadHooks {

	/**
	 * Routes of the client-side sideload and finalize endpoints (WordPress 7.1+).
	 */
	private const CLIENT_SIDE_ROUTE = '#^/wp/v2/media/(\d+)/(sideload|finalize)$#D';

	/**
	 * Route that creates an attachment.
	 */
	private const UPLOAD_ROUTE = '/wp/v2/media';

	/**
	 * The upload-queue request under way whose attachment is still to be
	 * created: whether it sent `convert_format`, and the uploaded file once
	 * known. Null when there is none.
	 *
	 * @var array{converted: bool, path: string}|null
	 */
	private ?array $queued = null;

	/**
	 * Client-side sideload requests under way.
	 *
	 * @var int
	 */
	private int $sideloads = 0;

	/**
	 * New image attachments, by site and ID, that have no file yet.
	 *
	 * @var array<string, true>
	 */
	private array $fileless = array();

	/**
	 * Builds the hooks.
	 *
	 * @param Analyzer $analyzer Runs Analyses.
	 */
	public function __construct( private readonly Analyzer $analyzer ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		foreach ( array( 'wp_handle_upload_prefilter', 'wp_handle_sideload_prefilter' ) as $prefilter ) {
			add_filter( $prefilter, array( $this, 'on_prefilter_start' ), PHP_INT_MIN );
			add_filter( $prefilter, array( $this, 'on_prefilter_end' ), PHP_INT_MAX );
		}
		add_filter( 'pre_move_uploaded_file', array( $this, 'on_move' ), PHP_INT_MIN, 3 );
		add_filter( 'wp_handle_upload', array( $this, 'on_upload_start' ), PHP_INT_MIN );
		add_filter( 'wp_handle_upload', array( $this, 'on_upload_end' ), PHP_INT_MAX );
		add_action( 'add_attachment', array( $this, 'on_add_attachment' ), PHP_INT_MIN );
		add_filter( 'update_attached_file', array( $this, 'on_update_attached_file' ), 10, 2 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_generate_metadata' ), PHP_INT_MAX, 2 );
		add_action( 'rest_after_insert_attachment', array( $this, 'on_rest_insert' ), 10, 3 );
		add_filter( 'wp_update_attachment_metadata', array( $this, 'on_save_metadata' ), PHP_INT_MAX, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'on_rest_request' ), PHP_INT_MIN, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'on_rest_response' ), 10, 3 );
		add_action( SignaturePass::HOOK, array( $this, 'on_verify_signature' ) );
	}

	/**
	 * Reads an upload's temporary file before any other plugin sees it.
	 *
	 * @param array<string, mixed>|mixed $file One entry of `$_FILES`, or alike.
	 * @return array<string, mixed>|mixed The entry, unchanged.
	 */
	public function on_prefilter_start( $file ) {
		self::safely(
			function () use ( $file ): void {
				if ( 0 === $this->sideloads ) {
					$path = self::path( $file, 'tmp_name' );
					$this->analyzer->uploads->prefilter_starts( $path, $this->analyzer->read_upload( $path ) );
				}
			}
		);

		return $file;
	}

	/**
	 * Notes the temporary file the other callbacks left.
	 *
	 * @param array<string, mixed>|mixed $file One entry of `$_FILES`, or alike.
	 * @return array<string, mixed>|mixed The entry, unchanged.
	 */
	public function on_prefilter_end( $file ) {
		if ( 0 === $this->sideloads ) {
			self::safely( fn() => $this->analyzer->uploads->prefilter_ends( self::path( $file, 'tmp_name' ) ) );
		}

		return $file;
	}

	/**
	 * Notes where core moves the temporary file.
	 *
	 * @param mixed                      $move     Short-circuit value of the filter.
	 * @param array<string, mixed>|mixed $file     One entry of `$_FILES`, or alike.
	 * @param string|mixed               $new_file Path in the uploads directory.
	 * @return mixed The value, unchanged.
	 */
	public function on_move( $move, $file, $new_file ) {
		if ( 0 === $this->sideloads && is_string( $new_file ) ) {
			self::safely( fn() => $this->analyzer->uploads->moves( self::path( $file, 'tmp_name' ), $new_file ) );
		}

		return $move;
	}

	/**
	 * Recognizes the uploaded file before other callbacks move or convert it.
	 *
	 * @param array<string, mixed>|mixed $upload Uploaded file: `file`, `url`, `type`.
	 * @return array<string, mixed>|mixed The upload, unchanged.
	 */
	public function on_upload_start( $upload ) {
		if ( 0 === $this->sideloads ) {
			self::safely( fn() => $this->analyzer->uploads->handling_starts( self::path( $upload, 'file' ) ) );
		}

		return $upload;
	}

	/**
	 * Notes the path the other callbacks left the uploaded file at.
	 *
	 * @param array<string, mixed>|mixed $upload Uploaded file: `file`, `url`, `type`, or `error`.
	 * @return array<string, mixed>|mixed The upload, unchanged.
	 */
	public function on_upload_end( $upload ) {
		if ( 0 === $this->sideloads ) {
			self::safely(
				function () use ( $upload ): void {
					$path = self::path( $upload, 'file' );
					if ( null !== $this->queued && '' === $this->queued['path'] ) {
						$this->queued['path'] = $path;
					}
					$from = $this->analyzer->uploads->handling_ends( $path );
					if ( null !== $from ) {
						$this->analyzer->replaced( $from, $path );
					}
				}
			);
		}

		return $upload;
	}

	/**
	 * Notes a client-side request before it runs: a `/sideload` sends a
	 * derivative, whose upload hooks are ignored, and `/finalize` ends the
	 * upload, so what rewrites the file there is still part of it. An upload
	 * from the block editor's upload queue is noted too, so its first Analysis
	 * is never stored, nor told to other plugins, as a final `no_marker`.
	 *
	 * @param WP_HTTP_Response|\WP_Error|mixed $response Response.
	 * @param array<string, mixed>|mixed       $handler  Route handler.
	 * @param WP_REST_Request|mixed            $request  Request.
	 * @return WP_HTTP_Response|\WP_Error|mixed The response, unchanged.
	 */
	public function on_rest_request( $response, $handler, $request ) {
		unset( $handler );
		$match = self::client_side( $request );
		if ( 'sideload' === ( $match['step'] ?? null ) ) {
			++$this->sideloads;
		} elseif ( null !== $match ) {
			$this->analyzer->uploads->uploading( $match['id'] );
		} elseif ( self::is_queue_upload( $request ) ) {
			$this->queued = array(
				'converted' => array_key_exists( 'convert_format', $request->get_body_params() ),
				'path'      => '',
			);
		}

		return $response;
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
	 * Analyses a new image attachment, before another plugin can rewrite the
	 * file there: what it does later is still part of the upload.
	 *
	 * @param int $attachment_id New attachment.
	 */
	public function on_add_attachment( $attachment_id ): void {
		$attachment_id = (int) $attachment_id;
		$this->analyzer->uploads->created( $attachment_id );
		if ( ! str_starts_with( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
			return;
		}

		if ( '' === (string) get_attached_file( $attachment_id, true ) ) {
			$this->fileless[ self::key( $attachment_id ) ] = true; // Another plugin may set the file in a moment.
			return;
		}

		$converted = $this->queue_request_of( $attachment_id );
		self::safely( fn() => $this->analyzer->analyse( $attachment_id, upload: true, converted: $converted ) );
	}

	/**
	 * For the attachment of the upload-queue request under way, recognized by
	 * its file, whether the request sent `convert_format`; null for any other,
	 * such as one another plugin creates meanwhile, even on the same file.
	 *
	 * @param int $attachment_id New attachment.
	 */
	private function queue_request_of( int $attachment_id ): ?bool {
		if (
			null === $this->queued
			|| '' === $this->queued['path']
			|| wp_normalize_path( $this->queued['path'] ) !== wp_normalize_path( (string) get_attached_file( $attachment_id, true ) )
		) {
			return null;
		}

		$converted    = $this->queued['converted'];
		$this->queued = null;

		return $converted;
	}

	/**
	 * Re-checks a stored Analysis when the attached file is set, or analyses
	 * a new attachment that got its file only now.
	 *
	 * @param string|mixed $file          Attached file being set.
	 * @param int|mixed    $attachment_id Attachment ID.
	 * @return string|mixed The file, unchanged.
	 */
	public function on_update_attached_file( $file, $attachment_id ) {
		$key = self::key( (int) $attachment_id );
		if ( is_string( $file ) && '' !== $file && isset( $this->fileless[ $key ] ) ) {
			unset( $this->fileless[ $key ] );
			self::safely( fn() => $this->analyzer->analyse( (int) $attachment_id, null, $file, upload: true ) );
		} elseif ( is_string( $file ) ) {
			self::safely( fn() => $this->analyzer->recheck( (int) $attachment_id, $file ) );
		}

		return $file;
	}

	/**
	 * Re-analyses or re-checks when attachment metadata is generated, or
	 * analyses a new attachment whose file an importer wrote straight to
	 * post meta.
	 *
	 * @param array<string, mixed>|mixed $metadata      Metadata about to be saved.
	 * @param int|mixed                  $attachment_id Attachment ID.
	 * @return array<string, mixed>|mixed The metadata, unchanged.
	 */
	public function on_generate_metadata( $metadata, $attachment_id ) {
		if ( is_array( $metadata ) ) {
			if ( ! $this->adopts_file( (int) $attachment_id, $metadata ) ) {
				self::safely( fn() => $this->analyzer->metadata_changed( (int) $attachment_id, $metadata ) );
			}
			$this->analyzer->uploads->metadata_generated( (int) $attachment_id );
		}

		return $metadata;
	}

	/**
	 * Ends an upload when its generated metadata is saved, after the plugins
	 * that rewrite the file there, and notices a file replaced meanwhile.
	 * A new attachment whose file was written straight to post meta is
	 * analysed here when its metadata was never generated. Any other save
	 * is ignored.
	 *
	 * @param array<string, mixed>|mixed $metadata      Metadata about to be saved.
	 * @param int|mixed                  $attachment_id Attachment ID.
	 * @return array<string, mixed>|mixed The metadata, unchanged.
	 */
	public function on_save_metadata( $metadata, $attachment_id ) {
		if ( is_array( $metadata ) ) {
			if ( $this->adopts_file( (int) $attachment_id, $metadata ) ) {
				$this->analyzer->uploads->ended( (int) $attachment_id );
			} else {
				self::safely( fn() => $this->analyzer->metadata_saved( (int) $attachment_id, $metadata ) );
			}
		}

		return $metadata;
	}

	/**
	 * Marks provisional a queue upload with no marker, if `add_attachment`
	 * did not already (see queue_request_of()). The block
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

		if ( self::is_queue_upload( $request ) ) {
			self::safely( fn() => $this->analyzer->queue_upload( $attachment->ID, array_key_exists( 'convert_format', $request->get_body_params() ) ) );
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
		if ( self::is_queue_upload( $request ) ) {
			$this->queued = null; // Also when the upload failed.
		}

		$match = self::client_side( $request );
		if ( 'sideload' === ( $match['step'] ?? null ) ) {
			$this->sideloads = max( 0, $this->sideloads - 1 );
		}

		if ( 'finalize' === ( $match['step'] ?? null ) ) {
			$this->analyzer->uploads->ended( $match['id'] );
		}

		if ( null === $match || is_wp_error( $response ) ) {
			return $response;
		}

		$attachment_id = $match['id'];
		if ( 'finalize' === $match['step'] ) {
			self::safely( fn() => $this->analyzer->finalized( $attachment_id ) );
		} elseif ( 'source_original' === $request->get_param( 'image_size' ) ) {
			self::safely( fn() => $this->analyzer->source_sideloaded( $attachment_id ) );
		}

		return $response;
	}

	/**
	 * Whether a request uploads a file from the block editor's upload queue
	 * (ADR 0011): only the body tells, not the REST default.
	 *
	 * @param WP_REST_Request|mixed $request Request.
	 *
	 * @phpstan-assert-if-true =WP_REST_Request $request
	 */
	private static function is_queue_upload( $request ): bool {
		return $request instanceof WP_REST_Request
			&& 'POST' === $request->get_method()
			&& self::UPLOAD_ROUTE === $request->get_route()
			&& array_key_exists( 'generate_sub_sizes', $request->get_body_params() );
	}

	/**
	 * The attachment and the step of a client-side upload request.
	 *
	 * @param WP_REST_Request|mixed $request Request.
	 * @return array{id: int, step: string}|null Null for any other request.
	 */
	private static function client_side( $request ): ?array {
		if (
			! $request instanceof WP_REST_Request
			|| 'POST' !== $request->get_method()
			|| ! preg_match( self::CLIENT_SIDE_ROUTE, $request->get_route(), $match )
		) {
			return null;
		}

		return array(
			'id'   => (int) $match[1],
			'step' => $match[2],
		);
	}

	/**
	 * Analyses a new image attachment inserted with no file, once it has one
	 * that never went through `update_attached_file`: some importers write
	 * `_wp_attached_file` straight to post meta, then generate the metadata
	 * (ADR 0004). An attachment that never gets a file stays `not_scanned`.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $metadata      Metadata about to be saved.
	 * @return bool Whether it was such an attachment, now analysed.
	 */
	private function adopts_file( int $attachment_id, array $metadata ): bool {
		$key = self::key( $attachment_id );
		if ( ! isset( $this->fileless[ $key ] ) || '' === (string) get_attached_file( $attachment_id, true ) ) {
			return false;
		}

		unset( $this->fileless[ $key ] );
		self::safely( fn() => $this->analyzer->analyse( $attachment_id, $metadata, upload: true ) );

		return true;
	}

	/**
	 * An attachment as a key: IDs repeat across the sites of a network.
	 *
	 * @param int $attachment_id Attachment ID on the current site.
	 */
	private static function key( int $attachment_id ): string {
		return get_current_blog_id() . ':' . $attachment_id;
	}

	/**
	 * A path in an upload array, or '' when there is none.
	 *
	 * @param array<string, mixed>|mixed $upload Upload array.
	 * @param string                     $key    Its key: `tmp_name` or `file`.
	 */
	private static function path( $upload, string $key ): string {
		$path = is_array( $upload ) ? $upload[ $key ] ?? null : null;

		return is_string( $path ) ? $path : '';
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
