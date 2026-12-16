<?php
/**
 * Media > AI analysis: the plugin's one admin page, with Scan and Settings tabs.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use const AiMediaInspector\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * The page under Media (`manage_options`) and its two tabs, plain links
 * with the core `nav-tab-wrapper` markup: Scan, the default, and Settings.
 * The tabs print their own content; the Settings form still saves through
 * `options.php`, whose referer brings it back to the Settings tab.
 */
final class AdminPage {

	public const SLUG = 'aimi-scan';

	public const TAB_SCAN = 'scan';

	public const TAB_SETTINGS = 'settings';

	/**
	 * Hook suffix of the page, once registered.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Builds the page.
	 *
	 * @param ScanPage     $scan     The Scan tab.
	 * @param SettingsPage $settings The Settings tab.
	 */
	public function __construct(
		private readonly ScanPage $scan,
		private readonly SettingsPage $settings,
	) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds the page under Media.
	 */
	public function add_page(): void {
		$hook = add_media_page(
			__( 'AI analysis', 'ai-media-inspector' ),
			__( 'AI analysis', 'ai-media-inspector' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);

		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Loads the scan's script and style on the Scan tab only.
	 *
	 * @param string|mixed $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' !== $this->hook && $this->hook === $hook_suffix && self::TAB_SCAN === self::tab() ) {
			$this->scan->enqueue();
		}
	}

	/**
	 * Adds "Settings" to the plugin's row on the Plugins screen.
	 *
	 * @param array<int|string, string>|mixed $links Action links.
	 * @return array<int|string, string>
	 */
	public function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();

		return array_merge(
			array(
				'settings' => sprintf(
					'<a href="%s">%s</a>',
					esc_url( self::url( self::TAB_SETTINGS ) ),
					esc_html__( 'Settings', 'ai-media-inspector' )
				),
			),
			$links
		);
	}

	/**
	 * The URL of a tab.
	 *
	 * @param string $tab Tab.
	 */
	public static function url( string $tab ): string {
		$args = array( 'page' => self::SLUG );
		if ( self::TAB_SCAN !== $tab ) {
			$args['tab'] = $tab;
		}

		return add_query_arg( $args, admin_url( 'upload.php' ) );
	}

	/**
	 * The tab asked for; anything unknown is the Scan tab.
	 */
	public static function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the tab to show.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return self::TAB_SETTINGS === $tab ? self::TAB_SETTINGS : self::TAB_SCAN;
	}

	/**
	 * Prints the page: the heading, the tabs and the current tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$current = self::tab();
		$tabs    = '';
		foreach ( array(
			self::TAB_SCAN     => __( 'Scan', 'ai-media-inspector' ),
			self::TAB_SETTINGS => __( 'Settings', 'ai-media-inspector' ),
		) as $tab => $label ) {
			$active = $tab === $current;
			$tabs  .= sprintf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( self::url( $tab ) ),
				$active ? ' nav-tab-active' : '',
				$active ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}

		printf(
			'<div class="wrap"><h1>%s</h1><nav class="nav-tab-wrapper wp-clearfix" aria-label="%s">%s</nav>',
			esc_html__( 'AI analysis', 'ai-media-inspector' ),
			esc_attr__( 'AI analysis sections', 'ai-media-inspector' ),
			$tabs // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);

		if ( self::TAB_SETTINGS === $current ) {
			$this->settings->render();
		} else {
			$this->scan->render();
		}

		echo '</div>';
	}
}
