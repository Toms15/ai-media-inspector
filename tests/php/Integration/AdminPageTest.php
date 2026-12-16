<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\AdminPage;
use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Admin\SettingsPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;
use WP_UnitTestCase;

use const AiMediaInspector\PLUGIN_FILE;

/**
 * Media > AI analysis: one page under Media with Scan and Settings tabs (#39).
 */
final class AdminPageTest extends WP_UnitTestCase {

	/**
	 * REQUEST_URI before the test.
	 *
	 * @var mixed
	 */
	private $request_uri;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved to be put back as it was.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	public function tear_down(): void {
		unset( $_GET['tab'], $_GET['settings-updated'] );
		wp_dequeue_style( ScanPage::HANDLE );
		$_SERVER['REQUEST_URI']    = $this->request_uri;
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Back to no admin screen.
		parent::tear_down();
	}

	public function test_one_page_under_media_and_none_under_settings(): void {
		$this->build_admin_menu();

		$slugs = static fn( string $menu ): array => array_column( $GLOBALS['submenu'][ $menu ] ?? array(), 2 );
		$this->assertContains( AdminPage::SLUG, $slugs( 'upload.php' ) );
		$this->assertSame( array(), $slugs( 'options-general.php' ), 'No entry under Settings.' );
	}

	public function test_the_scan_assets_load_only_on_the_scan_tab(): void {
		$this->build_admin_menu();
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		set_current_screen( 'media_page_' . AdminPage::SLUG );

		$_GET['tab'] = 'settings';
		do_action( 'admin_enqueue_scripts', 'media_page_' . AdminPage::SLUG ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the page would.
		$this->assertFalse( wp_style_is( ScanPage::HANDLE ), 'Not on the Settings tab.' );

		unset( $_GET['tab'] );
		do_action( 'admin_enqueue_scripts', 'media_page_' . AdminPage::SLUG ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the page would.
		$this->assertTrue( wp_style_is( ScanPage::HANDLE ), 'On the Scan tab.' );
	}

	public function test_the_plugins_screen_links_to_the_settings_tab(): void {
		$links = apply_filters( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( 'deactivate' => '<a>Deactivate</a>' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, applied as the Plugins screen does.

		$this->assertSame( array( 'settings', 'deactivate' ), array_keys( $links ) );
		$this->assertSame( '<a href="' . admin_url( 'upload.php?page=aimi-scan&#038;tab=settings' ) . '">Settings</a>', $links['settings'] );
	}

	public function test_tabs_are_links_and_scan_is_the_default(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'class="nav-tab nav-tab-active" aria-current="page">Scan</a>', $html );
		$this->assertStringContainsString( '<a href="' . admin_url( 'upload.php?page=aimi-scan&#038;tab=settings' ) . '" class="nav-tab">Settings</a>', $html );
		$this->assertStringContainsString( 'data-aimi-scan', $html );
		$this->assertStringNotContainsString( 'options.php', $html );

		$_GET['tab'] = 'settings';
		$html        = $this->render();
		$this->assertStringContainsString( '<a href="' . admin_url( 'upload.php?page=aimi-scan' ) . '" class="nav-tab">Scan</a>', $html );
		$this->assertStringContainsString( 'class="nav-tab nav-tab-active" aria-current="page">Settings</a>', $html );
		$this->assertStringNotContainsString( 'data-aimi-scan', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render(), 'Both tabs need manage_options.' );
	}

	public function test_saving_settings_lands_on_the_settings_tab_with_the_core_notice(): void {
		$tab                    = '/wp-admin/upload.php?page=aimi-scan&tab=settings';
		$_SERVER['REQUEST_URI'] = $tab;
		$_GET['tab']            = 'settings';

		$html = $this->render();
		$this->assertStringContainsString( '<form method="post" action="options.php">', $html );
		$this->assertStringContainsString( "name='option_page' value='" . SettingsStore::GROUP . "'", $html );
		$this->assertStringContainsString( 'name="_wpnonce" value="' . wp_create_nonce( SettingsStore::GROUP . '-options' ) . '"', $html );
		$this->assertStringContainsString( 'name="_wp_http_referer" value="' . esc_url( $tab ) . '"', $html, 'options.php goes back to this referer.' );

		// What options.php leaves for the page it redirects to.
		add_settings_error( 'general', 'settings_updated', __( 'Settings saved.' ), 'success' ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core's own string.
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A new request.
		$_GET['settings-updated']      = 'true';

		$this->assertSame( 1, substr_count( $this->render(), '<p><strong>Settings saved.</strong></p>' ), 'The notice, once.' );
	}

	/**
	 * Builds the admin menu as an admin request would.
	 */
	private function build_admin_menu(): void {
		$GLOBALS['submenu']          = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh admin menu.
		$GLOBALS['admin_page_hooks'] = array( 'upload.php' => 'media' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/menu.php sets it.

		do_action( 'admin_menu' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as an admin request would.
	}

	/**
	 * Prints the page and returns it.
	 */
	private function render(): string {
		$repository = new AnalysisRepository();
		$page       = new AdminPage(
			new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ),
			new SettingsPage( new SettingsStore() )
		);

		ob_start();
		$page->render();

		return (string) ob_get_clean();
	}
}
