<?php
/**
 * REST endpoints of the Library scan.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Rest;

use Imprinta\Admin\ScanPage;
use Imprinta\Domain\ScanScope;
use Imprinta\Scan\LibraryScanner;
use Imprinta\Scan\ScanConflict;
use DomainException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `imprinta/v1/scan` (read, start) and `/batch`, `/pause`, `/resume`,
 * `/cancel`. Every route needs `manage_options`; with cookie authentication
 * WordPress also requires the `wp_rest` nonce. The holder token comes back
 * from start and resume, and the batch and pause requests must send it.
 */
final class ScanController {

	public const NAMESPACE = AnalysisController::NAMESPACE;

	/**
	 * A holder token as LibraryScanner::token() makes it.
	 */
	private const TOKEN_PATTERN = '^[A-Za-z0-9]{32}$';

	/**
	 * Builds the controller.
	 *
	 * @param LibraryScanner $scanner Library scan service.
	 * @param ScanPage       $page    Renders the representation.
	 */
	public function __construct(
		private readonly LibraryScanner $scanner,
		private readonly ScanPage $page,
	) {}

	/**
	 * Registers the routes (`rest_api_init`).
	 */
	public function register_routes(): void {
		$token = array(
			'type'     => 'string',
			'pattern'  => self::TOKEN_PATTERN,
			'required' => true,
		);

		$routes = array(
			''        => array(
				array(
					'methods'  => WP_REST_Server::READABLE,
					'callback' => array( $this, 'status' ),
				),
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( $this, 'start' ),
					'args'     => array(
						'scope' => array(
							'type'    => 'string',
							'enum'    => array_column( ScanScope::cases(), 'value' ),
							'default' => ScanScope::Pending->value,
						),
					),
				),
			),
			'/batch'  => array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( $this, 'batch' ),
					'args'     => array(
						'token' => $token,
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => LibraryScanner::MAX_BATCH,
							'default' => LibraryScanner::BATCH_SIZE,
						),
					),
				),
			),
			'/pause'  => array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( $this, 'pause' ),
					'args'     => array( 'token' => $token ),
				),
			),
			'/resume' => array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( $this, 'resume' ),
					'args'     => array( 'token' => array( 'required' => false ) + $token ),
				),
			),
			'/cancel' => array(
				array(
					'methods'  => WP_REST_Server::CREATABLE,
					'callback' => array( $this, 'cancel' ),
				),
			),
		);

		foreach ( $routes as $path => $endpoints ) {
			foreach ( $endpoints as $index => $endpoint ) {
				$endpoints[ $index ] = $endpoint + array( 'permission_callback' => array( $this, 'can_scan' ) );
			}

			register_rest_route( self::NAMESPACE, '/scan' . $path, $endpoints );
		}
	}

	/**
	 * Whether the current user may run Library scans: `manage_options`.
	 *
	 * @return true|WP_Error
	 */
	public function can_scan() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new WP_Error(
			'imprinta_rest_forbidden',
			__( 'Sorry, you are not allowed to run the AI analysis library scan.', 'imprinta-ai-image-provenance' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * The current or last scan.
	 *
	 * @return WP_REST_Response
	 */
	public function status(): WP_REST_Response {
		return new WP_REST_Response( $this->page->data( $this->scanner->current(), '', null ) );
	}

	/**
	 * Starts a scan.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function start( WP_REST_Request $request ) {
		$scope = ScanScope::from( (string) $request->get_param( 'scope' ) );
		$token = LibraryScanner::token();

		return $this->attempt( fn() => $this->scanner->start( $scope, $token ), $token, __( 'Scan started.', 'imprinta-ai-image-provenance' ) );
	}

	/**
	 * Runs the next batch.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function batch( WP_REST_Request $request ) {
		$token = (string) $request->get_param( 'token' );
		$limit = (int) $request->get_param( 'limit' );

		return $this->attempt( fn() => $this->scanner->run_batch( $token, $limit ), $token );
	}

	/**
	 * Pauses the scan.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function pause( WP_REST_Request $request ) {
		$token = (string) $request->get_param( 'token' );

		return $this->attempt( fn() => $this->scanner->pause( $token ), null );
	}

	/**
	 * Resumes the scan under the token sent (a reloaded page keeps its
	 * own), or under a new one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function resume( WP_REST_Request $request ) {
		$sent  = $request->get_param( 'token' );
		$token = is_string( $sent ) && '' !== $sent ? $sent : LibraryScanner::token();

		return $this->attempt( fn() => $this->scanner->resume( $token ), $token, __( 'Scan resumed.', 'imprinta-ai-image-provenance' ) );
	}

	/**
	 * Cancels the scan, whoever drives it.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel() {
		return $this->attempt( fn() => $this->scanner->cancel(), null );
	}

	/**
	 * Runs a scanner call and returns the scan, or a 409 that says why not.
	 *
	 * @param callable    $call    The scanner call; returns the job.
	 * @param string|null $token   Holder token to send back, if any.
	 * @param string      $message What to announce; the progress line when empty.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param callable(): \Imprinta\Domain\ScanJob $call
	 */
	private function attempt( callable $call, ?string $token, string $message = '' ) {
		try {
			$job = $call();
		} catch ( ScanConflict | DomainException $conflict ) {
			$reason = $conflict instanceof ScanConflict ? $conflict->reason : ScanConflict::STATE;
			$text   = match ( $reason ) {
				ScanConflict::ACTIVE => __( 'A scan is already in progress. Resume or cancel it first.', 'imprinta-ai-image-provenance' ),
				ScanConflict::LOCKED => __( 'The scan is being run from another window or by WP-CLI. Wait for it, or cancel it.', 'imprinta-ai-image-provenance' ),
				default              => __( 'The scan is not in a state that allows this. Reload the page.', 'imprinta-ai-image-provenance' ),
			};

			return new WP_Error( 'imprinta_scan_' . $reason, $text, array( 'status' => 409 ) + $this->page->data( $this->scanner->current(), $text, null ) );
		}

		$data = $this->page->data( $job, '', $token );
		if ( '' !== $message ) {
			$data['message'] = trim( $message . ' ' . $data['message'] );
		}

		return new WP_REST_Response( $data );
	}
}
