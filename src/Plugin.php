<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector;

use AiMediaInspector\Admin\AnalysisPanel;
use AiMediaInspector\Admin\MediaFields;
use AiMediaInspector\Admin\MediaList;
use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Analysis\UploadHooks;
use AiMediaInspector\Cli\ScanCommand;
use AiMediaInspector\Cli\WpCliOutput;
use AiMediaInspector\Rest\AnalysisController;
use AiMediaInspector\Rest\ScanController;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisRepository;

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
		add_action( 'init', array( AnalysisRepository::class, 'register_meta' ) );

		$repository = new AnalysisRepository();
		$analyzer   = Analyzer::create();
		$panel      = new AnalysisPanel( $repository );
		$controller = new AnalysisController( $analyzer, $repository, $panel );

		( new UploadHooks( $analyzer, $repository ) )->register();
		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );

		( new MediaFields( $panel ) )->register();
		( new MediaList( $repository ) )->register();

		// No activation hook: a Library scan starts only when someone starts it.
		$scanner   = LibraryScanner::create( $analyzer, $repository );
		$scan_page = new ScanPage( $scanner, $repository );
		$scan_page->register();
		add_action( 'rest_api_init', array( new ScanController( $scanner, $scan_page ), 'register_routes' ) );

		// WP-CLI code loads only under WP-CLI.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'aimi scan', new ScanCommand( $scanner, $repository, new WpCliOutput() ) );
		}

		/**
		 * Fires once AI Media Inspector has registered its hooks.
		 */
		do_action( 'aimi_loaded' );
	}
}
