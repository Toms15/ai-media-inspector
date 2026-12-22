<?php
/**
 * The Scan tab of Media > AI analysis: what needs attention, the counts and the Library scan.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Analysis\DetectorFactory;
use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\CsvLine;
use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\ProvenanceFilter;
use AiMediaInspector\Domain\ScanJob;
use AiMediaInspector\Domain\ScanScope;
use AiMediaInspector\Domain\ScanState;
use AiMediaInspector\Rest\ScanController;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AiToolsQuery;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\ProvenanceQuery;
use WP_Query;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The Scan tab of Media > AI analysis (`manage_options`, AdminPage): what
 * needs attention, images per Effective status and per Provenance
 * combination, each count linked to the Media Library filtered by it, the
 * AI tools mentioned most, and the Library scan with its progress, final
 * report and CSV export. As in the single-media section, every piece
 * of HTML is rendered and escaped here; the script only swaps it in and moves
 * focus (ADR 0012, ADR 0013). Nothing is scanned until someone presses
 * "Start scan": there is no scan on activation.
 */
final class ScanPage {

	/**
	 * Script module ID and style handle.
	 */
	public const HANDLE = 'aimi-library-scan';

	/**
	 * `admin-post.php` action and nonce action of the CSV export.
	 */
	public const REPORT_ACTION = 'aimi_scan_report';

	/**
	 * Query argument that opens the page with a scan scope selected; it
	 * starts nothing.
	 */
	public const SCOPE = 'aimi_scope';

	/**
	 * HTML id of the Library scan's heading, where links to a scope land.
	 */
	private const SCAN_ID = 'aimi-library-scan';

	/**
	 * AI tools listed.
	 */
	private const TOP_TOOLS = 10;

	/**
	 * Images read per query while writing the CSV export.
	 */
	private const REPORT_PAGE = 200;

	/**
	 * Builds the page.
	 *
	 * @param LibraryScanner     $scanner    Library scan service.
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 */
	public function __construct(
		private readonly LibraryScanner $scanner,
		private readonly AnalysisRepository $repository,
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::REPORT_ACTION, array( $this, 'export' ) );
	}

	/**
	 * Loads the script module and style; AdminPage calls it on the Scan tab only.
	 */
	public function enqueue(): void {
		wp_enqueue_script_module( self::HANDLE, plugins_url( 'assets/js/library-scan.js', PLUGIN_FILE ), array(), VERSION );
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/library-scan.css', PLUGIN_FILE ), array(), VERSION );
	}

	/**
	 * Prints the Scan tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$job   = $this->scanner->current();
		$state = $this->data( $job, '', null );

		$selected = self::requested_scope();
		$scopes   = '';
		foreach ( ScanScope::cases() as $scope ) {
			$scopes .= sprintf(
				'<p><label><input type="radio" name="aimi-scope" value="%s"%s> %s</label></p>',
				esc_attr( $scope->value ),
				checked( $selected->value, $scope->value, false ),
				esc_html( Wording::scan_scope( $scope ) )
			);
		}

		$active = true === $job?->is_active();
		$urls   = array();
		foreach ( array(
			'start'  => '',
			'batch'  => '/batch',
			'pause'  => '/pause',
			'resume' => '/resume',
			'cancel' => '/cancel',
		) as $action => $path ) {
			$urls[ $action ] = esc_url_raw( AnalysisPanel::rest_url( ScanController::NAMESPACE . '/scan' . $path ) );
		}
		$strings = array(
			'failed'     => __( 'The request failed. The scan has stopped in this window; press Resume to go on.', 'ai-media-inspector' ),
			'notStarted' => __( 'The request failed: the server could not be reached or did not answer as expected. Press Start scan to try again.', 'ai-media-inspector' ),
			'pausing'    => __( 'Pausing after the current batch…', 'ai-media-inspector' ),
			'cancelling' => __( 'Cancelling after the current batch…', 'ai-media-inspector' ),
			'starting'   => __( 'Starting the scan…', 'ai-media-inspector' ),
		);

		printf(
			'<div class="aimi-scan" data-aimi-scan data-aimi-urls="%1$s" data-aimi-nonce="%2$s" data-aimi-state="%3$s" data-aimi-strings="%4$s">'
				. '<div data-aimi-summary>%5$s</div>'
				. '<h2 id="%6$s" tabindex="-1">%7$s</h2>'
				. '<p>%8$s</p>'
				. '<div data-aimi-start-form%9$s>'
				. '<fieldset><legend class="aimi-scan__legend">%10$s</legend>%11$s</fieldset>'
				. '<p><button type="button" class="button button-primary" data-aimi-start>%12$s</button></p>'
				. '</div>'
				. '<div data-aimi-job>%13$s</div>'
				. '<p class="aimi-scan__controls">'
				. '<button type="button" class="button" data-aimi-pause hidden>%14$s</button> '
				. '<button type="button" class="button button-primary" data-aimi-resume%15$s>%16$s</button> '
				. '<button type="button" class="button" data-aimi-cancel%15$s>%17$s</button>'
				. '</p>'
				. '<p class="aimi-scan__message" role="status" aria-live="polite" aria-atomic="true" data-aimi-message></p>'
				. '<h2>%18$s</h2>'
				. '<p>%19$s</p>'
				. '<p><a class="button" href="%20$s">%21$s</a></p>'
				. '</div>',
			esc_attr( self::json_attribute( $urls ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			esc_attr( self::json_attribute( $state ) ),
			esc_attr( self::json_attribute( $strings ) ),
			$state['summary'] ?? $this->summary(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in summary().
			esc_attr( self::SCAN_ID ),
			esc_html__( 'Library scan', 'ai-media-inspector' ),
			esc_html__( 'The scan analyses images in small batches while this page is open. You can pause it, close the page and resume it later. A manual choice is never changed by a scan.', 'ai-media-inspector' ),
			$active ? ' hidden' : '',
			esc_html__( 'Images to analyse', 'ai-media-inspector' ),
			$scopes, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			esc_html__( 'Start scan', 'ai-media-inspector' ),
			$this->job_html( $job ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in job_html().
			esc_html__( 'Pause', 'ai-media-inspector' ),
			$active ? '' : ' hidden',
			esc_html__( 'Resume', 'ai-media-inspector' ),
			esc_html__( 'Cancel scan', 'ai-media-inspector' ),
			esc_html__( 'Report', 'ai-media-inspector' ),
			esc_html__( 'One row per image with its current status, manual choice, analysis date, provenance metadata and AI tools named. It never contains prompts, other text from the file or addresses of remote manifests.', 'ai-media-inspector' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::REPORT_ACTION ), self::REPORT_ACTION ) ),
			esc_html__( 'Download the report (CSV)', 'ai-media-inspector' )
		);
	}

	/**
	 * The scan scope the URL asks to select, from the allow-list; the
	 * default one otherwise.
	 */
	private static function requested_scope(): ScanScope {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects a radio button; starting a scan is a REST request with its own nonce.
		$value = isset( $_GET[ self::SCOPE ] ) && is_string( $_GET[ self::SCOPE ] ) ? sanitize_key( wp_unslash( $_GET[ self::SCOPE ] ) ) : '';

		return ScanScope::tryFrom( $value ) ?? ScanScope::Pending;
	}

	/**
	 * $value as JSON safe in an HTML attribute: quotes, ampersands and angle
	 * brackets become \u escapes, so no entity in escaped HTML or a
	 * translation is decoded into the JSON by the browser.
	 *
	 * @param mixed $value Value to encode.
	 */
	private static function json_attribute( mixed $value ): string {
		return (string) wp_json_encode( $value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
	}

	/**
	 * The REST representation of the scan: codes for the script, the HTML
	 * of the job (and of the counts when no batch is running) and a message
	 * for the live region.
	 *
	 * @param ScanJob|null $job     Current or last job.
	 * @param string       $message What to announce; the progress line when empty and a job exists.
	 * @param string|null  $token   Caller's holder token, if any, returned only to its holder.
	 * @return array<string, mixed>
	 */
	public function data( ?ScanJob $job, string $message, ?string $token ): array {
		$running = ScanState::Running === $job?->state;
		$data    = array(
			'state'    => $job?->state->value ?? 'none',
			'active'   => true === $job?->is_active(),
			'progress' => $job?->progress() ?? 0,
			'locked'   => $this->scanner->held_by_other( $token ),
			'job'      => $job?->to_array(),
			'html'     => $this->job_html( $job ),
			'summary'  => $running ? null : $this->summary(),
			'message'  => '' === $message && null !== $job ? self::progress_line( $job ) : $message,
		);

		if ( null !== $token ) {
			$data['token'] = $token;
		}

		return $data;
	}

	/**
	 * What needs attention, then images per Effective status, each linked to
	 * the list view filtered by it, the number of Earlier-rules analyses when
	 * there are any, the images per Provenance combination and the AI tools
	 * mentioned most (ADR 0017). Status counts read the Effective status, as
	 * the column and filter do.
	 */
	public function summary(): string {
		$rows   = '';
		$counts = array();
		foreach ( EffectiveStatus::cases() as $status ) {
			$query = new WP_Query(
				array(
					'post_type'              => 'attachment',
					'post_status'            => LibraryScanner::POST_STATUSES,
					'post_mime_type'         => 'image',
					'fields'                 => 'ids',
					'posts_per_page'         => 1,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The same query as the list filter, once per status.
					'meta_query'             => MediaList::meta_query( $status ),
				)
			);

			$counts[ $status->value ] = $query->found_posts;

			$rows .= self::count_row( MediaList::FILTER, $status->value, Wording::effective( $status ), $query->found_posts );
		}

		$provenance = ( new ProvenanceQuery( $this->repository ) )->counts();
		$earlier    = $provenance[ ProvenanceFilter::EarlierRules->value ];

		return self::attention( $counts, $earlier ) . sprintf(
			'<h2>%s</h2><table class="widefat striped aimi-scan__summary"><thead><tr><th scope="col">%s</th><th scope="col">%s</th></tr></thead><tbody>%s</tbody></table>%s',
			esc_html__( 'Images by status', 'ai-media-inspector' ),
			esc_html__( 'Status', 'ai-media-inspector' ),
			esc_html__( 'Images', 'ai-media-inspector' ),
			$rows,
			0 === $earlier ? '' : '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of images. */
					_n(
						'Analysed with earlier detection rules: %s image. Its status stays as it is until a scan analyses it again; nothing is scanned automatically.',
						'Analysed with earlier detection rules: %s images. Their status stays as it is until a scan analyses them again; nothing is scanned automatically.',
						$earlier,
						'ai-media-inspector'
					),
					number_format_i18n( $earlier )
				)
			) . '</p>'
		) . self::provenance( $provenance ) . self::ai_tools( ( new AiToolsQuery( DetectorFactory::known_generators() ) )->top( self::TOP_TOOLS ), $earlier );
	}

	/**
	 * What a person should look at, from the counts of the tables below: only
	 * entries with images, each a link that says where it leads. When there
	 * are none it says so and no more: that is not an "all clear", since no
	 * Marker does not mean no AI (ADR 0017).
	 *
	 * @param array<string, int> $counts  Images per Effective status value.
	 * @param int                $earlier Number of Earlier-rules analyses.
	 */
	private static function attention( array $counts, int $earlier ): string {
		$review  = $counts[ EffectiveStatus::Review->value ] ?? 0;
		$errors  = $counts[ EffectiveStatus::Error->value ] ?? 0;
		$never   = $counts[ EffectiveStatus::NotScanned->value ] ?? 0;
		$entries = array(
			array(
				$review,
				/* translators: %s: number of images. */
				_n( '%s image to review', '%s images to review', $review, 'ai-media-inspector' ),
				self::list_url( MediaList::FILTER, EffectiveStatus::Review->value ),
			),
			array(
				$errors,
				/* translators: %s: number of images. */
				_n( '%s image whose analysis ended with an error', '%s images whose analysis ended with an error', $errors, 'ai-media-inspector' ),
				self::list_url( MediaList::FILTER, EffectiveStatus::Error->value ),
			),
			array(
				$never,
				/* translators: %s: number of images. */
				_n( '%s image never analysed', '%s images never analysed', $never, 'ai-media-inspector' ),
				self::list_url( MediaList::FILTER, EffectiveStatus::NotScanned->value ),
			),
			array(
				$earlier,
				/* translators: %s: number of images. The link leads to the scan form, with these images selected; it does not start the scan. */
				_n( '%s image analysed with earlier detection rules: go to the library scan', '%s images analysed with earlier detection rules: go to the library scan', $earlier, 'ai-media-inspector' ),
				add_query_arg( self::SCOPE, ScanScope::EarlierRules->value, AdminPage::url( AdminPage::TAB_SCAN ) ) . '#' . self::SCAN_ID,
			),
		);

		$items = '';
		foreach ( $entries as [ $count, $text, $url ] ) {
			if ( $count > 0 ) {
				$items .= sprintf( '<li><a href="%s">%s</a></li>', esc_url( $url ), esc_html( sprintf( $text, number_format_i18n( $count ) ) ) );
			}
		}

		return sprintf(
			'<div class="aimi-scan__attention" data-aimi-attention><h2 tabindex="-1">%s</h2>%s</div>',
			esc_html__( 'What needs attention', 'ai-media-inspector' ),
			'' === $items ? '<p>' . esc_html__( 'No image waiting for review', 'ai-media-inspector' ) . '</p>' : '<ul>' . $items . '</ul>'
		);
	}

	/**
	 * The AI tools mentioned in most images. No count is a link: there is no
	 * filter by tool (ADR 0017). Earlier-rules analyses are in no count.
	 *
	 * @param array<array-key, int> $tools   Images per tool, in order.
	 * @param int                   $earlier Number of Earlier-rules analyses.
	 */
	private static function ai_tools( array $tools, int $earlier ): string {
		$rows = '';
		foreach ( $tools as $tool => $count ) {
			$rows .= sprintf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( (string) $tool ), esc_html( number_format_i18n( $count ) ) );
		}

		return sprintf(
			'<h2>%s</h2><p>%s</p>%s%s',
			esc_html__( 'AI tools mentioned in the metadata', 'ai-media-inspector' ),
			esc_html__( 'The ten names found in most images, among the AI tools the plugin knows. A name does not prove that the tool was used. An image counts once for each tool it names; for an image changed by another plugin after it was read, the names are those found before the change.', 'ai-media-inspector' ),
			'' === $rows
				? '<p>' . esc_html__( 'No AI tool name was found in the images analysed with the current detection rules. This does not mean that no AI was used.', 'ai-media-inspector' ) . '</p>'
				: sprintf(
					'<table class="widefat striped aimi-scan__summary"><thead><tr><th scope="col">%s</th><th scope="col">%s</th></tr></thead><tbody>%s</tbody></table>',
					esc_html__( 'AI tool', 'ai-media-inspector' ),
					esc_html__( 'Images', 'ai-media-inspector' ),
					$rows
				),
			0 === $earlier ? '' : sprintf(
				'<p><a href="%s">%s</a>: %s. %s</p>',
				esc_url( self::list_url( MediaList::PROVENANCE_FILTER, ProvenanceFilter::EarlierRules->value ) ),
				esc_html( Wording::provenance( ProvenanceFilter::EarlierRules ) ),
				esc_html( number_format_i18n( $earlier ) ),
				esc_html__( 'Analysed with earlier detection rules, which did not record the AI tools as these do: they are not counted here.', 'ai-media-inspector' )
			)
		);
	}

	/**
	 * Images per Provenance combination, plus the Earlier-rules analyses,
	 * which are in none, and under the table the subset with C2PA online only.
	 *
	 * @param array<string, int> $counts Images per ProvenanceFilter value.
	 */
	private static function provenance( array $counts ): string {
		$rows = '';
		foreach ( array( ...ProvenanceFilter::COMBINATIONS, ProvenanceFilter::EarlierRules ) as $filter ) {
			$rows .= self::count_row( MediaList::PROVENANCE_FILTER, $filter->value, Wording::provenance( $filter ), $counts[ $filter->value ] );
		}

		$online = ProvenanceFilter::C2paOnline;

		return sprintf(
			'<h2>%1$s</h2><p>%2$s %11$s</p>'
				. '<table class="widefat striped aimi-scan__summary"><thead><tr><th scope="col">%3$s</th><th scope="col">%4$s</th></tr></thead><tbody>%5$s</tbody></table>'
				. '<p><a href="%6$s">%7$s</a>: %8$s. %9$s</p><p>%10$s</p>',
			esc_html__( 'Images by provenance metadata', 'ai-media-inspector' ),
			esc_html__( 'It says the metadata is there, not that it declares AI: cameras and editing software write it too.', 'ai-media-inspector' ),
			esc_html__( 'Provenance metadata', 'ai-media-inspector' ),
			esc_html__( 'Images', 'ai-media-inspector' ),
			$rows,
			esc_url( self::list_url( MediaList::PROVENANCE_FILTER, $online->value ) ),
			esc_html( Wording::provenance( $online ) ),
			esc_html( number_format_i18n( $counts[ $online->value ] ) ),
			esc_html__( 'The file only points to a manifest stored elsewhere. These images are already counted above.', 'ai-media-inspector' ),
			esc_html__( '“Neither” does not mean an image is not AI. Images not analysed yet, not supported, not fully read or read only in a processed version are not counted there.', 'ai-media-inspector' ),
			esc_html__( 'For an image changed by another plugin after it was read, the counts show what was found before the change.', 'ai-media-inspector' )
		);
	}

	/**
	 * A table row with a label linked to the filtered list view, and a count.
	 *
	 * @param string $filter Query argument of the filter.
	 * @param string $value  Its value.
	 * @param string $label  Label, not escaped.
	 * @param int    $count  Images.
	 */
	private static function count_row( string $filter, string $value, string $label, int $count ): string {
		return sprintf(
			'<tr><th scope="row"><a href="%s">%s</a></th><td>%s</td></tr>',
			esc_url( self::list_url( $filter, $value ) ),
			esc_html( $label ),
			esc_html( number_format_i18n( $count ) )
		);
	}

	/**
	 * The Media Library list view, images only, with one filter set.
	 *
	 * @param string $filter Query argument of the filter.
	 * @param string $value  Its value.
	 */
	private static function list_url( string $filter, string $value ): string {
		return add_query_arg(
			array(
				'mode'           => 'list',
				'post_mime_type' => 'image',
				$filter          => $value,
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * The job: state, a progress bar, and the counts, which become the final
	 * report once the scan is complete or cancelled.
	 *
	 * @param ScanJob|null $job Current or last job.
	 */
	public function job_html( ?ScanJob $job ): string {
		if ( null === $job ) {
			return '<p>' . esc_html__( 'No scan has run yet.', 'ai-media-inspector' ) . '</p>';
		}

		$final = ! $job->is_active();
		$rows  = array(
			__( 'State', 'ai-media-inspector' )    => Wording::scan_state( $job->state ),
			__( 'Images to analyse', 'ai-media-inspector' ) => Wording::scan_scope( $job->scope ),
			__( 'Analysed', 'ai-media-inspector' ) => number_format_i18n( $job->analysed ),
			__( 'Skipped, already up to date', 'ai-media-inspector' ) => number_format_i18n( $job->skipped ),
			__( 'Could not be processed', 'ai-media-inspector' ) => number_format_i18n( $job->failed ),
		);

		$fields = '';
		foreach ( $rows as $label => $value ) {
			$fields .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}

		$statuses = '';
		foreach ( EffectiveStatus::cases() as $status ) {
			$count = $job->counts[ $status->value ] ?? 0;
			if ( $count > 0 ) {
				$statuses .= '<li>' . esc_html( Wording::effective( $status ) ) . ': ' . esc_html( number_format_i18n( $count ) ) . '</li>';
			}
		}

		return sprintf(
			'<h3>%1$s</h3>'
				. '<p><label for="aimi-scan-progress">%2$s</label> <progress id="aimi-scan-progress" max="100" value="%3$d" data-aimi-progress>%3$d%%</progress></p>'
				. '<dl class="aimi-scan__fields">%4$s</dl>'
				. '%5$s',
			esc_html( $final ? __( 'Final report', 'ai-media-inspector' ) : __( 'Progress', 'ai-media-inspector' ) ),
			esc_html( self::examined_line( $job ) ),
			$job->progress(),
			$fields,
			'' === $statuses ? '' : '<p>' . esc_html__( 'Analysed images by status:', 'ai-media-inspector' ) . '</p><ul class="aimi-scan__statuses">' . $statuses . '</ul>'
		);
	}

	/**
	 * Streams the CSV export (`admin-post.php`), for `manage_options` with
	 * the export nonce.
	 */
	public function export(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export the AI analysis report.', 'ai-media-inspector' ), 403 );
		}

		check_admin_referer( self::REPORT_ACTION );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ai-media-inspector-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the download.
		if ( false !== $out ) {
			$this->report( $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream above.
		}

		exit;
	}

	/**
	 * Writes the CSV report: one row per image, ID ascending, read by ID
	 * cursor. File names and errors are untrusted text, so every text cell
	 * goes through CsvLine, which neutralises formulas.
	 *
	 * @param resource $out Writable stream.
	 */
	public function report( $out ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes to the export stream.
		fwrite( $out, "\xEF\xBB\xBF" );
		fwrite(
			$out,
			CsvLine::of(
				array(
					__( 'ID', 'ai-media-inspector' ),
					__( 'File', 'ai-media-inspector' ),
					__( 'Status', 'ai-media-inspector' ),
					__( 'Status code', 'ai-media-inspector' ),
					__( 'Manual choice', 'ai-media-inspector' ),
					__( 'Detected status', 'ai-media-inspector' ),
					__( 'Analysed at (UTC)', 'ai-media-inspector' ),
					__( 'Error', 'ai-media-inspector' ),
					__( 'IPTC', 'ai-media-inspector' ),
					__( 'C2PA', 'ai-media-inspector' ),
					__( 'Signature', 'ai-media-inspector' ),
					__( 'AI tool', 'ai-media-inspector' ),
					__( 'Deciding signal', 'ai-media-inspector' ),
					__( 'Confidence', 'ai-media-inspector' ),
					__( 'Rules version', 'ai-media-inspector' ),
				)
			)
		);

		$tools  = new AiToolsQuery( DetectorFactory::known_generators() );
		$cursor = 0;
		do {
			$ids = $this->scanner->ids_after( ScanScope::All, $cursor, self::REPORT_PAGE );
			update_meta_cache( 'post', $ids ); // One query per page, not one per image.
			foreach ( $ids as $id ) {
				$cursor   = $id;
				$analysis = $this->repository->find( $id );
				$status   = $this->repository->effective_status( $id );
				$file     = get_post_meta( $id, '_wp_attached_file', true );

				fwrite(
					$out,
					CsvLine::of(
						array(
							$id,
							is_string( $file ) ? $file : '',
							Wording::effective( $status ),
							$status->value,
							$this->repository->manual_choice( $id )->choice->value,
							null === $analysis ? 'not_scanned' : $analysis->result->status->value,
							$analysis?->analysed_at->format( 'Y-m-d H:i:s' ),
							null === $analysis?->result->error ? null : ErrorText::of( $analysis->result->error ),
							...( null === $analysis ? array_fill( 0, 7, '' ) : self::provenance_cells( $analysis, $tools ) ),
						)
					)
				);
			}
			$found = count( $ids );
		} while ( self::REPORT_PAGE === $found );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	/**
	 * The provenance and Signal cells of an analysed image (ADR 0017): IPTC,
	 * C2PA, signature, AI tool, deciding Signal, confidence, Rules version.
	 * They never hold text of the file: not a Signal's value, the first
	 * software found or the address of a Remote manifest reference. What was
	 * not found is called absent only when the file was read in full; an AI
	 * tool, only when no text that could name one was skipped or unreadable
	 * and the current rules looked for it.
	 *
	 * @param Analysis     $analysis Stored Analysis.
	 * @param AiToolsQuery $tools    Names the AI tools.
	 * @return list<string>
	 */
	private static function provenance_cells( Analysis $analysis, AiToolsQuery $tools ): array {
		$result  = $analysis->result;
		$verdict = $result->verdict();
		$full    = $analysis->read_in_full();
		$again   = AnalysisRepository::is_earlier_rules( $analysis ) ? Wording::provenance( ProvenanceFilter::EarlierRules ) : null;
		$unknown = __( 'Not known', 'ai-media-inspector' );
		$absent  = $full ? __( 'None found', 'ai-media-inspector' ) : $unknown;
		$c2pa    = $full || C2paPresence::None !== $result->c2pa_presence;
		$looked  = $full && array() === $result->skipped_text && $result->c2pa_readable && AnalysisRepository::is_current_rules( $result->rules_version ?? '' );
		$names   = implode( ', ', $tools->of( $analysis ) );

		return array(
			$again ?? ( $result->iptc_present ? __( 'Present', 'ai-media-inspector' ) : $absent ),
			$c2pa ? Wording::c2pa( $result ) : $unknown,
			$c2pa ? Wording::signature( $result->signature_state ) : $unknown,
			$again ?? ( '' !== $names ? $names : ( $looked ? $absent : $unknown ) ),
			null === $verdict?->signal ? '' : Wording::signal_source( $verdict->signal ),
			null === $verdict?->confidence ? '' : Wording::confidence( $verdict->confidence ),
			$result->rules_version ?? __( 'Unknown', 'ai-media-inspector' ),
		);
	}

	/**
	 * "Examined X of Y images (N%)."
	 *
	 * @param ScanJob $job Job.
	 */
	private static function examined_line( ScanJob $job ): string {
		return sprintf(
			/* translators: 1: images examined, 2: images in scope, 3: percentage. */
			__( 'Examined %1$s of %2$s images (%3$d%%).', 'ai-media-inspector' ),
			number_format_i18n( $job->examined ),
			number_format_i18n( max( $job->total, $job->examined ) ),
			$job->progress()
		);
	}

	/**
	 * The live-region line of a job: its state when it is not running, the
	 * progress, and the counts.
	 *
	 * @param ScanJob $job Job.
	 */
	public static function progress_line( ScanJob $job ): string {
		$state = match ( $job->state ) {
			ScanState::Running   => '',
			ScanState::Paused    => __( 'Scan paused.', 'ai-media-inspector' ),
			ScanState::Cancelled => __( 'Scan cancelled.', 'ai-media-inspector' ),
			ScanState::Completed => __( 'Scan complete.', 'ai-media-inspector' ),
		};

		$counts = sprintf(
			/* translators: 1: images analysed, 2: images skipped as up to date, 3: images that could not be processed. */
			__( 'Analysed %1$s, up to date %2$s, could not be processed %3$s.', 'ai-media-inspector' ),
			number_format_i18n( $job->analysed ),
			number_format_i18n( $job->skipped ),
			number_format_i18n( $job->failed )
		);

		return trim( $state . ' ' . self::examined_line( $job ) . ' ' . $counts );
	}
}
