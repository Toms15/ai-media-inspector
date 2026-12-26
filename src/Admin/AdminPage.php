<?php
/**
 * Media > AI analysis: the plugin's one admin page, with Scan, Settings and How it works tabs.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Admin;

use const Imprinta\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * The page under Media and its tabs, plain links with the core
 * `nav-tab-wrapper` markup (ADR 0019). The page opens for `upload_files`;
 * Scan and Settings each check `manage_options` again, here and in their
 * own render, so opening the page never widens access to them. A person
 * with `manage_options` sees Scan (the default), Settings and How it works;
 * anyone else sees only How it works, whatever tab the URL asks for. The
 * tabs print their own content; the Settings form still saves through
 * `options.php` (`manage_options`), whose referer brings it back to the
 * Settings tab.
 */
final class AdminPage {

	public const SLUG = 'imprinta-scan';

	public const TAB_SCAN = 'scan';

	public const TAB_SETTINGS = 'settings';

	public const TAB_HOW_IT_WORKS = 'how-it-works';

	/**
	 * Hook suffix of the page, once registered.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Builds the page.
	 *
	 * @param ScanPage       $scan     The Scan tab.
	 * @param SettingsPage   $settings The Settings tab.
	 * @param HowItWorksPage $how      The How it works tab.
	 */
	public function __construct(
		private readonly ScanPage $scan,
		private readonly SettingsPage $settings,
		private readonly HowItWorksPage $how,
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
			__( 'AI analysis', 'imprinta-ai-image-provenance' ),
			__( 'AI analysis', 'imprinta-ai-image-provenance' ),
			'upload_files',
			self::SLUG,
			array( $this, 'render' )
		);

		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Loads each tab's assets on that tab only: the scan's script and style,
	 * or the How it works stylesheet.
	 *
	 * @param string|mixed $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' === $this->hook || $this->hook !== $hook_suffix ) {
			return;
		}

		$tab = self::tab();
		if ( self::TAB_SCAN === $tab ) {
			$this->scan->enqueue();
		} elseif ( self::TAB_HOW_IT_WORKS === $tab ) {
			$this->how->enqueue();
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
					esc_html__( 'Settings', 'imprinta-ai-image-provenance' )
				),
			),
			$links
		);
	}

	/**
	 * The URL of a tab. Without a tab, the page opens on the person's default.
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
	 * The tab to show: How it works for anyone without `manage_options`,
	 * whatever the URL asks for; otherwise the tab asked for, and anything
	 * unknown is the Scan tab.
	 */
	public static function tab(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::TAB_HOW_IT_WORKS;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the tab to show.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return in_array( $tab, array( self::TAB_SETTINGS, self::TAB_HOW_IT_WORKS ), true ) ? $tab : self::TAB_SCAN;
	}

	/**
	 * The tabs the current person may open, with their labels, in order.
	 *
	 * @return array<string, string>
	 */
	private static function tabs(): array {
		$tabs = array();
		if ( current_user_can( 'manage_options' ) ) {
			$tabs[ self::TAB_SCAN ]     = __( 'Scan', 'imprinta-ai-image-provenance' );
			$tabs[ self::TAB_SETTINGS ] = __( 'Settings', 'imprinta-ai-image-provenance' );
		}
		$tabs[ self::TAB_HOW_IT_WORKS ] = __( 'How it works', 'imprinta-ai-image-provenance' );

		return $tabs;
	}

	/**
	 * Prints the page: the heading, the tabs and the current tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		$current = self::tab();
		$tabs    = '';
		foreach ( self::tabs() as $tab => $label ) {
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
			esc_html__( 'AI analysis', 'imprinta-ai-image-provenance' ),
			esc_attr__( 'AI analysis sections', 'imprinta-ai-image-provenance' ),
			$tabs // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);

		if ( self::TAB_SCAN === $current ) {
			$this->scan->render();
		} elseif ( self::TAB_SETTINGS === $current ) {
			$this->settings->render();
		} else {
			$this->how->render();
		}

		echo '</div>';
	}
}
