<?php
/**
 * Status column in the Media Library list view, and status and provenance filters in both views.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Admin;

use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\ProvenanceFilter;
use Imprinta\Domain\Status;
use Imprinta\Storage\AnalysisCodec;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\ProvenanceQuery;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the Effective status in `upload.php` (list mode) and filters by it in
 * both modes. The filter matches what the column shows: a Provisional
 * `no_marker` is listed under "Provisional", never under "No marker found".
 * The provenance filter is a second axis, combined with the first (ADR 0017).
 * The two views share the controls' content and restrict(), so a filter
 * keeps the same images in both.
 */
final class MediaList {

	public const COLUMN = 'imprinta_status';

	/**
	 * Query argument of the status filter.
	 */
	public const FILTER = 'imprinta_status';

	/**
	 * Query argument of the provenance filter.
	 */
	public const PROVENANCE_FILTER = 'imprinta_provenance';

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
		add_filter( 'media_view_settings', array( $this, 'add_grid_filters' ) );
		add_filter( 'ajax_query_attachments_args', array( $this, 'read_grid_filters' ) );
	}

	/**
	 * Adds the status column.
	 *
	 * @param array<string, string>|mixed $columns Columns.
	 * @return array<string, string>|mixed The columns.
	 */
	public function add_column( $columns ) {
		if ( is_array( $columns ) ) {
			$columns[ self::COLUMN ] = __( 'AI analysis', 'imprinta-ai-image-provenance' );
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
			echo '<br><span class="imprinta-manual">' . esc_html__( 'Manual choice', 'imprinta-ai-image-provenance' ) . '</span>';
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

		foreach ( self::controls() as $control ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like core's own list filters.
			$current = self::value( $_GET, $control['name'] );
			printf(
				'<label for="%1$s" class="screen-reader-text">%2$s</label><select name="%3$s" id="%1$s"><option value="">%4$s</option>',
				esc_attr( $control['id'] ),
				esc_html( $control['label'] ),
				esc_attr( $control['name'] ),
				esc_html( $control['all'] )
			);
			foreach ( $control['options'] as $option ) {
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $option['value'] ),
					selected( $option['value'], $current, false ),
					esc_html( $option['label'] )
				);
			}
			echo '</select>';
		}
	}

	/**
	 * Gives the script the filters of the grid view. Only the Media Library
	 * page gets them: without them the script adds no control, so the media
	 * modal of the editors stays as core makes it.
	 *
	 * @param array<string, mixed>|mixed $settings Settings of core's media views.
	 * @return array<string, mixed>|mixed The settings.
	 */
	public function add_grid_filters( $settings ) {
		if ( is_array( $settings ) && is_admin() && 'upload.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			$settings['imprintaFilters'] = self::controls();
		}

		return $settings;
	}

	/**
	 * Carries the filters of a `query-attachments` request, which core drops
	 * from its arguments, over to the query that filter_query() restricts.
	 * Only the grid's own controls send them. Core has already checked
	 * `upload_files`.
	 *
	 * @param array<string, mixed>|mixed $args Query arguments.
	 * @return array<string, mixed>|mixed The arguments.
	 */
	public function read_grid_filters( $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- A read-only filter of a core request without a nonce; value() sanitizes what is read.
		$request = $_REQUEST['query'] ?? null;
		if ( ! is_array( $args ) || ! is_array( $request ) ) {
			return $args;
		}

		foreach ( array(
			self::FILTER            => self::status( $request ),
			self::PROVENANCE_FILTER => self::provenance( $request ),
		) as $name => $filter ) {
			if ( null !== $filter ) {
				$args[ $name ] = $filter->value;
			}
		}

		return $args;
	}

	/**
	 * Restricts the Media Library, in either view, to the requested Effective
	 * status and provenance metadata.
	 *
	 * @param WP_Query|mixed $query Query.
	 */
	public function filter_query( $query ): void {
		if ( ! $query instanceof WP_Query || ! is_admin() ) {
			return;
		}

		if ( wp_doing_ajax() ) {
			// Set by read_grid_filters() alone.
			$this->restrict( $query, self::status( $query->query_vars ), self::provenance( $query->query_vars ) );
		} elseif ( $query->is_main_query() && 'upload.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like core's own list filters.
			$this->restrict( $query, self::status( $_GET ), self::provenance( $_GET ) );
		}
	}

	/**
	 * Adds the conditions of the two filters to $query.
	 *
	 * @param WP_Query              $query      Query of attachments.
	 * @param EffectiveStatus|null  $status     Effective status to keep, or null for all.
	 * @param ProvenanceFilter|null $provenance Provenance metadata to keep, or null for all.
	 */
	private function restrict( WP_Query $query, ?EffectiveStatus $status, ?ProvenanceFilter $provenance ): void {
		if ( null !== $provenance ) {
			$condition = ( new ProvenanceQuery( $this->repository ) )->condition( $provenance );
			add_filter( 'posts_where', static fn( $where, $current ) => $current === $query ? $where . ' AND ' . $condition : $where, 10, 2 );
		}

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
	 * The two filters, in order, with translated labels: the same in both views.
	 *
	 * @return list<array{name: string, id: string, label: string, all: string, options: list<array{value: string, label: string}>}>
	 */
	private static function controls(): array {
		return array(
			array(
				'name'    => self::FILTER,
				'id'      => 'imprinta-status-filter',
				'label'   => __( 'Filter by AI analysis', 'imprinta-ai-image-provenance' ),
				'all'     => __( 'All AI analysis statuses', 'imprinta-ai-image-provenance' ),
				'options' => array_map(
					static fn( EffectiveStatus $status ): array => array(
						'value' => $status->value,
						'label' => Wording::effective( $status ),
					),
					EffectiveStatus::cases()
				),
			),
			array(
				'name'    => self::PROVENANCE_FILTER,
				'id'      => 'imprinta-provenance-filter',
				'label'   => __( 'Filter by provenance metadata', 'imprinta-ai-image-provenance' ),
				'all'     => __( 'All provenance metadata', 'imprinta-ai-image-provenance' ),
				'options' => array_map(
					static fn( ProvenanceFilter $filter ): array => array(
						'value' => $filter->value,
						'label' => Wording::provenance( $filter ),
					),
					ProvenanceFilter::cases()
				),
			),
		);
	}

	/**
	 * The status $source asks for, from the allow-list, or null.
	 *
	 * @param array<int|string, mixed> $source Request data or query variables.
	 */
	private static function status( array $source ): ?EffectiveStatus {
		return EffectiveStatus::tryFrom( self::value( $source, self::FILTER ) );
	}

	/**
	 * The provenance entry $source asks for, from the allow-list, or null.
	 *
	 * @param array<int|string, mixed> $source Request data or query variables.
	 */
	private static function provenance( array $source ): ?ProvenanceFilter {
		return ProvenanceFilter::tryFrom( self::value( $source, self::PROVENANCE_FILTER ) );
	}

	/**
	 * One sanitized value of $source; empty when missing or not a string.
	 *
	 * @param array<int|string, mixed> $source Request data or query variables.
	 * @param string                   $name   Name of the filter.
	 */
	private static function value( array $source, string $name ): string {
		$value = $source[ $name ] ?? '';

		return is_string( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';
	}
}
