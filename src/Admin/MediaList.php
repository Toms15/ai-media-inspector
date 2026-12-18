<?php
/**
 * Status column and status filter in the Media Library list view.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use WP_Query;

use const AiMediaInspector\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Shows and filters the Effective status in `upload.php` (list mode). The
 * filter matches what the column shows: a Provisional `no_marker` is listed
 * under "Provisional", never under "No marker found".
 */
final class MediaList {

	public const COLUMN = 'aimi_status';

	/**
	 * Query argument of the filter.
	 */
	public const FILTER = 'aimi_status';

	/**
	 * Builds the list integration.
	 *
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 */
	public function __construct( private readonly AnalysisRepository $repository ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'manage_media_columns', array( $this, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'render_filter' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'filter_query' ) );
	}

	/**
	 * Adds the status column.
	 *
	 * @param array<string, string>|mixed $columns Columns.
	 * @return array<string, string>|mixed The columns.
	 */
	public function add_column( $columns ) {
		if ( is_array( $columns ) ) {
			$columns[ self::COLUMN ] = __( 'AI analysis', 'ai-media-inspector' );
		}

		return $columns;
	}

	/**
	 * Prints the Effective status of one row, as text.
	 *
	 * @param string|mixed $column        Column name.
	 * @param int|mixed    $attachment_id Attachment ID.
	 */
	public function render_column( $column, $attachment_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$attachment_id = (int) $attachment_id;
		$status        = $this->repository->effective_status( $attachment_id );
		if ( in_array( $status, array( EffectiveStatus::Generated, EffectiveStatus::Edited ), true ) ) {
			printf(
				'<span class="aimi-status-icon aimi-status-icon--list" aria-hidden="true">'
				. '<img src="%s" alt=""></span>',
				esc_url( plugins_url( 'assets/images/aimi-star-four-fill.svg', PLUGIN_FILE ) )
			);
		}
		echo esc_html( Wording::effective( $status ) );
		if ( ManualChoice::Auto !== $this->repository->manual_choice( $attachment_id )->choice ) {
			echo '<br><span class="aimi-manual">' . esc_html__( 'Manual choice', 'ai-media-inspector' ) . '</span>';
		}
	}

	/**
	 * Prints the status filter above the media list.
	 *
	 * @param string|mixed $post_type Post type of the list.
	 * @param string|mixed $which     Where the controls go: the media list prints its filters in the `bar`.
	 */
	public function render_filter( $post_type, $which = 'bar' ): void {
		if ( 'attachment' !== $post_type || 'bar' !== $which ) {
			return;
		}

		$current = self::requested();
		echo '<label for="aimi-status-filter" class="screen-reader-text">' . esc_html__( 'Filter by AI analysis', 'ai-media-inspector' ) . '</label>';
		echo '<select name="' . esc_attr( self::FILTER ) . '" id="aimi-status-filter">';
		echo '<option value="">' . esc_html__( 'All AI analysis statuses', 'ai-media-inspector' ) . '</option>';
		foreach ( EffectiveStatus::cases() as $status ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $status->value ),
				selected( $status->value, $current?->value, false ),
				esc_html( Wording::effective( $status ) )
			);
		}
		echo '</select>';
	}

	/**
	 * Restricts the Media Library list to the requested Effective status.
	 *
	 * @param WP_Query|mixed $query Query.
	 */
	public function filter_query( $query ): void {
		if (
			! $query instanceof WP_Query
			|| ! is_admin()
			|| ! $query->is_main_query()
			|| 'upload.php' !== ( $GLOBALS['pagenow'] ?? '' )
		) {
			return;
		}

		$status = self::requested();
		if ( null === $status ) {
			return;
		}

		$existing = $query->get( 'meta_query' );
		$clause   = self::meta_query( $status );
		if ( is_array( $existing ) && array() !== $existing ) {
			$clause = array(
				'relation' => 'AND',
				$existing,
				$clause,
			);
		}

		$query->set( 'meta_query', $clause );
	}

	/**
	 * The meta query of attachments whose Effective status is $status.
	 *
	 * @param EffectiveStatus $status Effective status.
	 * @return array<int|string, mixed>
	 */
	public static function meta_query( EffectiveStatus $status ): array {
		$choice = AnalysisRepository::MANUAL_CHOICE;
		$auto   = array(
			'relation' => 'OR',
			array(
				'key'     => $choice,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'   => $choice,
				'value' => ManualChoice::Auto->value,
			),
		);

		$detected = static fn( Status $value ): array => array(
			'key'   => AnalysisCodec::STATUS,
			'value' => $value->value,
		);

		return match ( $status ) {
			EffectiveStatus::NotAi       => array(
				array(
					'key'   => $choice,
					'value' => ManualChoice::NotAi->value,
				),
			),
			EffectiveStatus::Generated,
			EffectiveStatus::Edited      => array(
				'relation' => 'OR',
				array(
					'key'   => $choice,
					'value' => $status->value,
				),
				array(
					'relation' => 'AND',
					$auto,
					$detected( Status::from( $status->value ) ),
				),
			),
			EffectiveStatus::NotScanned  => array(
				'relation' => 'AND',
				$auto,
				array(
					'key'     => AnalysisCodec::STATUS,
					'compare' => 'NOT EXISTS',
				),
			),
			EffectiveStatus::NoMarker    => array(
				'relation' => 'AND',
				$auto,
				$detected( Status::NoMarker ),
				array(
					'relation' => 'OR',
					array(
						'key'     => AnalysisCodec::PROCESSED_ONLY,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => AnalysisCodec::PROCESSED_ONLY,
						'value'   => '1',
						'compare' => '!=',
					),
				),
			),
			EffectiveStatus::Provisional => array(
				'relation' => 'AND',
				$auto,
				$detected( Status::NoMarker ),
				array(
					'key'   => AnalysisCodec::PROCESSED_ONLY,
					'value' => '1',
				),
			),
			default                      => array(
				'relation' => 'AND',
				$auto,
				$detected( Status::from( $status->value ) ),
			),
		};
	}

	/**
	 * The status the list is filtered by, from the allow-list, or null.
	 */
	private static function requested(): ?EffectiveStatus {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like core's own list filters.
		$value = isset( $_GET[ self::FILTER ] ) && is_string( $_GET[ self::FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER ] ) ) : '';

		return EffectiveStatus::tryFrom( $value );
	}
}
