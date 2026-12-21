<?php
/**
 * Status column, and status and provenance filters, in the Media Library list view.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\ProvenanceFilter;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\ProvenanceQuery;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Shows and filters the Effective status in `upload.php` (list mode). The
 * filter matches what the column shows: a Provisional `no_marker` is listed
 * under "Provisional", never under "No marker found". The provenance filter
 * is a second axis, combined with the first (ADR 0017).
 */
final class MediaList {

	public const COLUMN = 'aimi_status';

	/**
	 * Query argument of the status filter.
	 */
	public const FILTER = 'aimi_status';

	/**
	 * Query argument of the provenance filter.
	 */
	public const PROVENANCE_FILTER = 'aimi_provenance';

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
		echo esc_html( Wording::effective( $this->repository->effective_status( $attachment_id ) ) );
		if ( ManualChoice::Auto !== $this->repository->manual_choice( $attachment_id )->choice ) {
			echo '<br><span class="aimi-manual">' . esc_html__( 'Manual choice', 'ai-media-inspector' ) . '</span>';
		}
	}

	/**
	 * Prints the status and provenance filters above the media list.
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

		$current = self::requested_provenance();
		echo '<label for="aimi-provenance-filter" class="screen-reader-text">' . esc_html__( 'Filter by provenance metadata', 'ai-media-inspector' ) . '</label>';
		echo '<select name="' . esc_attr( self::PROVENANCE_FILTER ) . '" id="aimi-provenance-filter">';
		echo '<option value="">' . esc_html__( 'All provenance metadata', 'ai-media-inspector' ) . '</option>';
		foreach ( ProvenanceFilter::cases() as $filter ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $filter->value ),
				selected( $filter->value, $current?->value, false ),
				esc_html( Wording::provenance( $filter ) )
			);
		}
		echo '</select>';
	}

	/**
	 * Restricts the Media Library list to the requested Effective status and
	 * provenance metadata.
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

		$provenance = self::requested_provenance();
		if ( null !== $provenance ) {
			$condition = ( new ProvenanceQuery( $this->repository ) )->condition( $provenance );
			add_filter( 'posts_where', static fn( $where, $current ) => $current === $query ? $where . ' AND ' . $condition : $where, 10, 2 );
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

	/**
	 * The provenance entry the list is filtered by, from the allow-list, or null.
	 */
	private static function requested_provenance(): ?ProvenanceFilter {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like core's own list filters.
		$value = isset( $_GET[ self::PROVENANCE_FILTER ] ) && is_string( $_GET[ self::PROVENANCE_FILTER ] ) ? sanitize_key( wp_unslash( $_GET[ self::PROVENANCE_FILTER ] ) ) : '';

		return ProvenanceFilter::tryFrom( $value );
	}
}
