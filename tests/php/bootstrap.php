<?php
/**
 * PHPUnit bootstrap. Boots one of the two suites:
 * - unit (default): Composer's autoloader only. The code under test must not
 *   call WordPress, which is how the unit suite keeps it WordPress-free.
 * - integration (AIMI_TESTSUITE=integration): the WordPress test suite inside wp-env's cli container (tests/php/wp-tests-config.php),
 *   with the plugin loaded as a must-use plugin. WP_MULTISITE=1 runs it on a network.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( 'integration' !== getenv( 'AIMI_TESTSUITE' ) ) {
	// Plugin files guard against direct access with ABSPATH.
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', sys_get_temp_dir() . '/aimi-unit/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, faked for the unit suite.
	}
	return;
}

$aimi_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $aimi_tests_dir || ! file_exists( $aimi_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "The WordPress test suite was not found. Run the integration suite with `npm run test:integration`.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.

require_once $aimi_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require_once dirname( __DIR__, 2 ) . '/ai-media-inspector.php';
	}
);

// Locally the uploads directory is wp-env's own media library: the tests write to a directory of their own, removed at the end.
$aimi_uploads = sys_get_temp_dir() . '/aimi-uploads-' . getmypid();
tests_add_filter(
	'upload_dir',
	static function ( array $uploads ) use ( $aimi_uploads ): array {
		$uploads['path']    = str_replace( $uploads['basedir'], $aimi_uploads, $uploads['path'] );
		$uploads['basedir'] = $aimi_uploads;
		return $uploads;
	}
);
register_shutdown_function(
	static function () use ( $aimi_uploads ): void {
		if ( ! is_dir( $aimi_uploads ) ) {
			return;
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $aimi_uploads, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
		}
		rmdir( $aimi_uploads ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Same.
	}
);

require $aimi_tests_dir . '/includes/bootstrap.php';
