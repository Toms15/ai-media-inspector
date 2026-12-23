<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\MediaFields;
use AiMediaInspector\Admin\MediaGrid;
use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisRepository;
use WP_Script_Modules;
use WP_UnitTestCase;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

/**
 * The script modules load from the domain of the page (#162).
 */
final class ScriptModuleTest extends WP_UnitTestCase {

	/**
	 * Script module and style of each feature: file name by handle.
	 */
	private const FILES = array(
		MediaGrid::HANDLE   => 'media-grid',
		MediaFields::HANDLE => 'media-analysis',
		ScanPage::HANDLE    => 'library-scan',
	);

	/**
	 * Script modules before the test.
	 *
	 * @var WP_Script_Modules
	 */
	private WP_Script_Modules $modules;

	public function set_up(): void {
		parent::set_up();
		$this->modules                = wp_script_modules();
		$GLOBALS['wp_script_modules'] = new WP_Script_Modules(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core global. An empty queue, put back in tear_down().
		$this->forget_styles();
		set_current_screen( 'upload' );
	}

	public function tear_down(): void {
		$GLOBALS['wp_script_modules'] = $this->modules; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core global. Back to what it was.
		$this->forget_styles();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_modules_are_root_relative_and_styles_keep_their_url(): void {
		$path = (string) wp_parse_url( plugins_url( 'assets/js/', PLUGIN_FILE ), PHP_URL_PATH );

		$this->assertEquals( $this->expected( $path ), $this->printed_sources() );
		foreach ( self::FILES as $handle => $file ) {
			$this->assertSame( plugins_url( "assets/css/$file.css", PLUGIN_FILE ), wp_styles()->registered[ $handle ]->src );
		}
	}

	public function test_modules_are_root_relative_on_a_sub_site_with_its_own_domain(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		// Plugin URLs stay on the main site, here in a sub-directory.
		add_filter( 'plugins_url', static fn( string $url, string $path ): string => 'https://main.example/network/wp-content/plugins/ai-media-inspector/' . $path, 10, 2 );
		$site = self::factory()->blog->create( array( 'domain' => 'dedicated.example' ) );

		switch_to_blog( $site );
		$host    = wp_parse_url( home_url(), PHP_URL_HOST );
		$sources = $this->printed_sources();
		restore_current_blog();

		$this->assertSame( 'dedicated.example', $host );
		$this->assertEquals( $this->expected( '/network/wp-content/plugins/ai-media-inspector/assets/js/' ), $sources );
	}

	/**
	 * The src expected for each module.
	 *
	 * @param string $path Path of the JavaScript folder.
	 * @return array<string, string> Src by module ID.
	 */
	private function expected( string $path ): array {
		return array_map( static fn( string $file ): string => $path . $file . '.js?ver=' . VERSION, self::FILES );
	}

	/**
	 * Enqueues the three modules and reads the src WordPress prints.
	 *
	 * @return array<string, string> Src by module ID.
	 */
	private function printed_sources(): array {
		$repository = new AnalysisRepository();
		do_action( 'wp_enqueue_media' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as wp_enqueue_media() does.
		( new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ) )->enqueue();

		ob_start();
		wp_script_modules()->print_enqueued_script_modules();
		$tags = new \WP_HTML_Tag_Processor( (string) ob_get_clean() );

		$sources = array();
		while ( $tags->next_tag( 'script' ) ) {
			$sources[ str_replace( '-js-module', '', (string) $tags->get_attribute( 'id' ) ) ] = (string) $tags->get_attribute( 'src' );
		}

		return $sources;
	}

	/**
	 * Drops the three styles, so each test registers them anew.
	 */
	private function forget_styles(): void {
		foreach ( array_keys( self::FILES ) as $handle ) {
			wp_dequeue_style( $handle );
			wp_deregister_style( $handle );
		}
	}
}
