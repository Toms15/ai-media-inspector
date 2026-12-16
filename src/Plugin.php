<?php
/**
 * Wires the plugin into WordPress.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector;

use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Analysis\UploadHooks;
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
		( new UploadHooks( Analyzer::create(), $repository ) )->register();

		/**
		 * Fires once AI Media Inspector has registered its hooks.
		 */
		do_action( 'aimi_loaded' );
	}
}
