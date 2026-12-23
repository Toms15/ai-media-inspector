<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector;

use AiMediaInspector\Admin\AdminPage;
use AiMediaInspector\Admin\AnalysisPanel;
use AiMediaInspector\Admin\HowItWorksPage;
use AiMediaInspector\Admin\MediaFields;
use AiMediaInspector\Admin\MediaGrid;
use AiMediaInspector\Admin\MediaList;
use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Admin\SettingsPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Analysis\UploadHooks;
use AiMediaInspector\Cli\ScanCommand;
use AiMediaInspector\Cli\WpCliOutput;
use AiMediaInspector\Frontend\ContentImageLabel;
use AiMediaInspector\Frontend\FeaturedImageLabel;
use AiMediaInspector\Frontend\ImageBlockLabel;
use AiMediaInspector\Frontend\Label;
use AiMediaInspector\Frontend\LabelWrap;
use AiMediaInspector\Metadata\MarkerWriting;
use AiMediaInspector\Rest\AnalysisController;
use AiMediaInspector\Rest\ScanController;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point: registers the plugin's hooks once all plugins are loaded.
 */
final class Plugin {

	/**
	 * Whether boot() has already run, so a second include never hooks twice.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hooks init() once all plugins are loaded.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;
		add_action( 'plugins_loaded', array( self::class, 'init' ) );
	}

	/**
	 * Registers the plugin's features. Each phase adds its own here.
	 */
	public static function init(): void {
		add_action( 'init', array( self::class, 'load_translations' ) );
		add_action( 'init', array( AnalysisRepository::class, 'register_meta' ) );

		$repository = new AnalysisRepository();
		$analyzer   = Analyzer::create();
		$settings   = new SettingsStore();
		$panel      = new AnalysisPanel( $repository, $settings );
		$controller = new AnalysisController( $analyzer, $repository, $panel, new MarkerWriting( $analyzer, $repository, $settings ) );

		( new UploadHooks( $analyzer, $repository ) )->register();
		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );

		( new MediaFields( $panel ) )->register();
		( new MediaGrid( $repository ) )->register();
		( new MediaList( $repository ) )->register();

		// No activation hook: a Library scan starts only when someone starts it.
		$scanner   = LibraryScanner::create( $analyzer, $repository );
		$scan_page = new ScanPage( $scanner, $repository );
		$scan_page->register();
		add_action( 'rest_api_init', array( new ScanController( $scanner, $scan_page ), 'register_routes' ) );

		$settings_page = new SettingsPage( $settings );
		$settings_page->register();
		( new AdminPage( $scan_page, $settings_page, new HowItWorksPage() ) )->register();

		$wrap = new LabelWrap( new Label( $repository, $settings ) );
		( new ImageBlockLabel( $wrap, $settings ) )->register();
		( new ContentImageLabel( $wrap, $settings ) )->register();
		( new FeaturedImageLabel( $wrap, $settings ) )->register();

		self::register_commands(
			defined( 'WP_CLI' ) && WP_CLI,
			static fn( string $name, object $command ) => \WP_CLI::add_command( $name, $command ),
			$scanner,
			$repository
		);

		/**
		 * Fires once AI Media Inspector has registered its hooks.
		 */
		do_action( 'aimi_loaded' );
	}

	/**
	 * Points the text domain at `languages/`, where installs from the
	 * repository (Bedrock included) carry the Italian translation. The
	 * WordPress.org zip leaves the `.po`/`.mo` out: there a missing file just
	 * loads nothing, and the language packs from translate.wordpress.org,
	 * which always win, provide the translations. The admin scripts take
	 * their strings from PHP.
	 */
	public static function load_translations(): void {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Installs from the repository, such as Bedrock, carry their own translation in languages/; language packs still win.
		load_plugin_textdomain( 'ai-media-inspector', false, dirname( plugin_basename( PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Registers the WP-CLI commands, and builds them, only under WP-CLI: no
	 * WP-CLI code loads otherwise.
	 *
	 * @param bool               $cli        Whether WP-CLI runs WordPress (`WP_CLI`).
	 * @param callable           $add        `WP_CLI::add_command`, or a stand-in in tests.
	 * @param LibraryScanner     $scanner    The Library scan service.
	 * @param AnalysisRepository $repository Stored Analyses.
	 *
	 * @phpstan-param callable(string, object): mixed $add
	 */
	public static function register_commands( bool $cli, callable $add, LibraryScanner $scanner, AnalysisRepository $repository ): void {
		if ( ! $cli ) {
			return;
		}

		$add( 'aimi scan', new ScanCommand( $scanner, $repository, new WpCliOutput() ) );
	}
}
