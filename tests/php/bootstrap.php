<?php
/**
 * PHPUnit bootstrap. Boots one of the two suites:
 * - unit (default): Composer's autoloader only. The code under test must not
 *   call WordPress, which is how the unit suite keeps it WordPress-free.
 * - integration (IMPRINTA_TESTSUITE=integration): the WordPress test suite inside wp-env's cli container (tests/php/wp-tests-config.php),
 *   with the plugin loaded as a must-use plugin. WP_MULTISITE=1 runs it on a network.
 *
 * @package Imprinta
 */

declare(strict_types=1);

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( 'integration' !== getenv( 'IMPRINTA_TESTSUITE' ) ) {
	// Plugin files guard against direct access with ABSPATH.
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', sys_get_temp_dir() . '/imprinta-unit/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, faked for the unit suite.
	}
	return;
}

$imprinta_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $imprinta_tests_dir || ! file_exists( $imprinta_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "The WordPress test suite was not found. Run the integration suite with `npm run test:integration`.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.

require_once $imprinta_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require_once dirname( __DIR__, 2 ) . '/imprinta-ai-image-provenance.php';
	}
);

// Locally the uploads directory is wp-env's own media library: the tests write to a directory of their own, removed at the end.
$imprinta_uploads = sys_get_temp_dir() . '/imprinta-uploads-' . getmypid();
tests_add_filter(
	'upload_dir',
	static function ( array $uploads ) use ( $imprinta_uploads ): array {
		$uploads['path']    = str_replace( $uploads['basedir'], $imprinta_uploads, $uploads['path'] );
		$uploads['basedir'] = $imprinta_uploads;
		return $uploads;
	}
);
register_shutdown_function(
	static function () use ( $imprinta_uploads ): void {
		if ( ! is_dir( $imprinta_uploads ) ) {
			return;
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $imprinta_uploads, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
		}
		rmdir( $imprinta_uploads ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Same.
	}
);

require $imprinta_tests_dir . '/includes/bootstrap.php';
