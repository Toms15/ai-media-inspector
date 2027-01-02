<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta;

use Imprinta\Admin\AdminPage;
use Imprinta\Admin\AnalysisPanel;
use Imprinta\Admin\HowItWorksPage;
use Imprinta\Admin\MediaFields;
use Imprinta\Admin\MediaGrid;
use Imprinta\Admin\MediaList;
use Imprinta\Admin\ScanPage;
use Imprinta\Admin\SettingsPage;
use Imprinta\Analysis\Analyzer;
use Imprinta\Analysis\UploadHooks;
use Imprinta\Cli\ScanCommand;
use Imprinta\Cli\WpCliOutput;
use Imprinta\Frontend\ContentImageLabel;
use Imprinta\Frontend\FeaturedImageLabel;
use Imprinta\Frontend\ImageBlockLabel;
use Imprinta\Frontend\Label;
use Imprinta\Frontend\LabelWrap;
use Imprinta\Metadata\MarkerWriting;
use Imprinta\Rest\AnalysisController;
use Imprinta\Rest\ScanController;
use Imprinta\Scan\LibraryScanner;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\ManualChoices;
use Imprinta\Storage\SettingsStore;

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
		$settings   = new SettingsStore();
		$panel      = new AnalysisPanel( $repository, $settings );
		$controller = new AnalysisController( $analyzer, $repository, new ManualChoices( $repository ), $panel, new MarkerWriting( $analyzer, $repository, $settings ) );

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
		 * Fires once Imprinta – AI Image Provenance has registered its hooks.
		 */
		do_action( 'imprinta_loaded' );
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

		$add( 'imprinta scan', new ScanCommand( $scanner, $repository, new WpCliOutput() ) );
	}
}
