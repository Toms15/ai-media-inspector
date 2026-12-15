<?php
/**
 * PSR-4 autoloader for the AiMediaInspector namespace, used when Composer's
 * autoloader is not loaded (standard WordPress installs).
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';

		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
