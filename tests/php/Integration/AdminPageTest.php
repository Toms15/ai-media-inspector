<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\AdminPage;
use AiMediaInspector\Admin\HowItWorksPage;
use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Admin\SettingsPage;
use AiMediaInspector\Admin\Wording;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;
use WP_REST_Request;
use WP_UnitTestCase;
use WPDieException;

use const AiMediaInspector\PLUGIN_FILE;

/**
 * Media > AI analysis: one page under Media with Scan and Settings tabs (#39),
 * and How it works, open to everyone who uploads (#88, ADR 0019).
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
		wp_dequeue_style( HowItWorksPage::HANDLE );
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

	public function test_each_tab_loads_only_its_own_assets(): void {
		$this->build_admin_menu();
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		set_current_screen( 'media_page_' . AdminPage::SLUG );

		$_GET['tab'] = 'settings';
		do_action( 'admin_enqueue_scripts', 'media_page_' . AdminPage::SLUG ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the page would.
		$this->assertFalse( wp_style_is( ScanPage::HANDLE ), 'Not on the Settings tab.' );
		$this->assertFalse( wp_style_is( HowItWorksPage::HANDLE ), 'Not on the Settings tab.' );

		$_GET['tab'] = 'how-it-works';
		do_action( 'admin_enqueue_scripts', 'media_page_' . AdminPage::SLUG ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the page would.
		$this->assertTrue( wp_style_is( HowItWorksPage::HANDLE ), 'On the How it works tab.' );
		$this->assertFalse( wp_style_is( ScanPage::HANDLE ), 'Not on the How it works tab.' );
		wp_dequeue_style( HowItWorksPage::HANDLE );

		unset( $_GET['tab'] );
		do_action( 'admin_enqueue_scripts', 'media_page_' . AdminPage::SLUG ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the page would.
		$this->assertTrue( wp_style_is( ScanPage::HANDLE ), 'On the Scan tab.' );
		$this->assertFalse( wp_style_is( HowItWorksPage::HANDLE ), 'Not on the Scan tab.' );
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
		$this->assertSame( array( 'Scan', 'Settings', 'How it works' ), $this->tab_labels( $html ), 'Scan first.' );
		$this->assertStringContainsString( 'data-aimi-scan', $html );
		$this->assertStringNotContainsString( 'options.php', $html );

		$_GET['tab'] = 'settings';
		$html        = $this->render();
		$this->assertStringContainsString( '<a href="' . admin_url( 'upload.php?page=aimi-scan' ) . '" class="nav-tab">Scan</a>', $html );
		$this->assertStringContainsString( 'class="nav-tab nav-tab-active" aria-current="page">Settings</a>', $html );
		$this->assertStringNotContainsString( 'data-aimi-scan', $html );

		$_GET['tab'] = 'how-it-works';
		$html        = $this->render();
		$this->assertStringContainsString( '<a href="' . admin_url( 'upload.php?page=aimi-scan&#038;tab=how-it-works' ) . '" class="nav-tab nav-tab-active" aria-current="page">How it works</a>', $html );
		$this->assertStringNotContainsString( 'data-aimi-scan', $html );
		$this->assertStringNotContainsString( 'options.php', $html );
	}

	public function test_with_only_upload_files_the_page_opens_on_how_it_works_and_never_on_scan_or_settings(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'upload_files' ) );
		$this->assertFalse( current_user_can( 'manage_options' ) );

		$this->build_admin_menu();
		$this->assertContains( AdminPage::SLUG, array_column( $GLOBALS['submenu']['upload.php'] ?? array(), 2 ), 'The page is in their Media menu.' );

		foreach ( array( null, 'scan', 'settings', 'how-it-works', 'unknown' ) as $tab ) {
			unset( $_GET['tab'] );
			if ( null !== $tab ) {
				$_GET['tab'] = $tab;
			}
			$html = $this->render();
			$this->assertSame( array( 'How it works' ), $this->tab_labels( $html ), (string) $tab );
			$this->assertStringContainsString( 'aria-current="page">How it works</a>', $html, (string) $tab );
			$this->assertStringContainsString( 'What it cannot tell', $html, (string) $tab );
			$this->assertStringNotContainsString( 'data-aimi-scan', $html, (string) $tab );
			$this->assertStringNotContainsString( 'options.php', $html, (string) $tab );
			$this->assertStringNotContainsString( 'option_page', $html, (string) $tab );
		}

		// The Scan tab's assets, asked for directly.
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		set_current_screen( 'media_page_' . AdminPage::SLUG );
		$_GET['tab'] = 'scan';
		do_action( 'admin_enqueue_scripts', 'media_page_' . AdminPage::SLUG ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as the page would.
		$this->assertFalse( wp_style_is( ScanPage::HANDLE ), 'No scan assets.' );

		// Each tab on its own, as if the page let them through.
		$repository = new AnalysisRepository();
		ob_start();
		( new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ) )->render();
		( new SettingsPage( new SettingsStore() ) )->render();
		$this->assertSame( '', ob_get_clean() );

		// Saving settings: options.php checks this capability for the group.
		$this->assertSame( 'manage_options', apply_filters( 'option_page_capability_' . SettingsStore::GROUP, 'manage_options' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, applied as options.php does.

		// The scan's REST routes and the CSV export.
		foreach ( array( array( 'GET', '/scan' ), array( 'POST', '/scan' ), array( 'POST', '/scan/batch' ), array( 'POST', '/scan/pause' ), array( 'POST', '/scan/resume' ), array( 'POST', '/scan/cancel' ) ) as [ $method, $route ] ) {
			$request = new WP_REST_Request( $method, '/aimi/v1' . $route );
			$request->set_param( 'token', str_repeat( 'a', 32 ) );
			$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status(), $method . ' ' . $route );
		}
		try {
			( new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ) )->export();
			$this->fail( 'The export must stop.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
	}

	public function test_without_upload_files_there_is_no_page(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->build_admin_menu();
		$this->assertNotContains( AdminPage::SLUG, array_column( $GLOBALS['submenu']['upload.php'] ?? array(), 2 ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_how_it_works_has_a_contents_nav_the_formats_a_card_per_kind_and_its_limits(): void {
		$html = $this->how_it_works();

		$this->assertMatchesRegularExpression( '#<nav class="aimi-how__toc" aria-labelledby="aimi-how-toc-title"><p class="aimi-how__toc-title" id="aimi-how-toc-title">On this page</p>#', $html );
		preg_match_all( '#<li><a href="\#(aimi-how-[a-z]+)">#', $html, $links );
		preg_match_all( '#<section class="aimi-how__section" id="(aimi-how-[a-z]+)" aria-labelledby="\1-title"><h2 id="\1-title">[^<]+</h2><p class="aimi-how__lead">[^<]+</p>#', $html, $sections );
		$this->assertCount( 5, $sections[1], 'Each section opens with its one h2 and a lead sentence.' );
		$this->assertSame( $sections[1], $links[1], 'The contents link to every section, in order.' );
		$this->assertSame( 5, substr_count( $html, '<h2' ), 'One h2 per section.' );

		$this->assertStringContainsString( '<ul class="aimi-how__format-list" role="list" aria-labelledby="aimi-how-formats"><li>JPEG</li><li>PNG</li><li>WebP</li><li>AVIF</li><li>HEIC/HEIF</li></ul>', $html );
		$this->assertLessThan( strpos( $html, '<section' ), strpos( $html, 'aimi-how__formats' ), 'The formats come before the first section.' );

		$this->assertSame( count( SignalKind::cases() ), substr_count( $html, '<div class="aimi-how__card">' ), 'One card per kind.' );
		foreach ( SignalKind::cases() as $kind ) {
			$this->assertStringContainsString( '<div class="aimi-how__card"><h3>' . esc_html( Wording::kind( $kind ) ) . '</h3>', $html, $kind->value );
		}
		$this->assertStringContainsString( '<li class="aimi-how__tag aimi-how__tag--generated">Generated with AI</li>', $html );
		$this->assertStringContainsString( '<li class="aimi-how__tag">Confidence up to High</li>', $html );
		$this->assertStringContainsString( 'Information only: never changes the status', $html );
		$this->assertStringContainsString( 'Only the field’s name, never its text', $html );
		$this->assertStringContainsString( '<h3>AIGC label</h3>', $html );
		$this->assertStringContainsString( 'It is separate from IPTC and C2PA, and it is not the label this plugin can show on the site.', $html );
		$this->assertStringContainsString( 'the claim generator and the software agent of its actions', $html );
		$this->assertStringContainsString( 'The Content Credentials declare the watermark; the plugin does not look for it in the pixels.', $html );
		$this->assertStringContainsString( 'The built-in list of names is: ' . esc_html( implode( ', ', KnownGenerators::DEFAULTS ) ) . '.', $html );
		$this->assertSame( 8, substr_count( (string) strstr( (string) strstr( $html, '<ol class="aimi-how__steps" role="list">' ), '</ol>', true ), '<li>' ), 'The eight steps of the ladder.' );
		foreach ( array( 'C2PA: yes', 'C2PA: no', 'IPTC: yes', 'IPTC: no' ) as $header ) {
			$this->assertStringContainsString( 'scope="' . ( str_starts_with( $header, 'C2PA' ) ? 'col' : 'row' ) . '">' . $header . '</th>', $html );
		}
		foreach ( array( 'IPTC and C2PA', 'IPTC only', 'C2PA only', 'Neither' ) as $combination ) {
			$this->assertStringContainsString( '<strong>' . $combination . '</strong>', $html );
		}
		foreach ( array( 'SynthID', 'never uses the network', '“No marker found” never means the image is not AI.', 'Only a Manual choice', 'It does not guarantee compliance' ) as $words ) {
			$this->assertStringContainsString( $words, $html );
		}
	}

	public function test_how_it_works_shows_nothing_from_the_site(): void {
		$before = $this->how_it_works();

		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'site-image.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Site image title',
			)
		);
		( new AnalysisRepository() )->save_manual_choice( $image, ManualChoice::Generated, get_current_user_id() );

		$this->assertSame( $before, $this->how_it_works() );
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
	 * The labels of the tabs in a printed page.
	 *
	 * @param string $html Printed page.
	 * @return list<string>
	 */
	private function tab_labels( string $html ): array {
		preg_match_all( '/<a href="[^"]*" class="nav-tab[^"]*"[^>]*>([^<]+)<\/a>/', $html, $matches );

		return $matches[1];
	}

	/**
	 * Prints the How it works tab and returns it.
	 */
	private function how_it_works(): string {
		ob_start();
		( new HowItWorksPage() )->render();

		return (string) ob_get_clean();
	}

	/**
	 * Prints the page and returns it.
	 */
	private function render(): string {
		$repository = new AnalysisRepository();
		$page       = new AdminPage(
			new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ),
			new SettingsPage( new SettingsStore() ),
			new HowItWorksPage()
		);

		ob_start();
		$page->render();

		return (string) ob_get_clean();
	}
}
