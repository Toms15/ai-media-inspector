<?php
/**
 * Writes the shared fixture corpus (tests/corpus) from CorpusCases: one image
 * per case and the JSON of the Detection result it must give. Run it after
 * changing a case, then commit the files; the tests never run it.
 *
 * Usage: composer corpus
 *
 * @package Imprinta
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line build script outside WordPress.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, faked as in the unit suite.

use Imprinta\Tests\Fixtures\CorpusCases;

require dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/imprinta-corpus/' );
}

$imprinta_root    = dirname( __DIR__ ) . '/tests/corpus';
$imprinta_written = array();

foreach ( CorpusCases::all() as $imprinta_path => [ $imprinta_description, $imprinta_bytes, $imprinta_expected ] ) {
	$imprinta_image = $imprinta_root . '/' . $imprinta_path;
	$imprinta_json  = preg_replace( '/\.[a-z]+$/', '.json', $imprinta_image );
	if ( ! is_dir( dirname( $imprinta_image ) ) ) {
		mkdir( dirname( $imprinta_image ), 0755, true );
	}

	$imprinta_case = array_merge(
		array(
			'file'        => basename( $imprinta_path ),
			'description' => $imprinta_description,
		),
		$imprinta_expected
	);

	file_put_contents( $imprinta_image, $imprinta_bytes );
	file_put_contents( $imprinta_json, json_encode( $imprinta_case, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
	$imprinta_written[ $imprinta_image ] = true;
	$imprinta_written[ $imprinta_json ]  = true;
}

// Drop the files of cases that no longer exist; top-level files (README, RULES_VERSION, LICENSE) stay.
$imprinta_files = glob( $imprinta_root . '/*/*' );
foreach ( false === $imprinta_files ? array() : $imprinta_files as $imprinta_file ) {
	if ( ! isset( $imprinta_written[ $imprinta_file ] ) ) {
		unlink( $imprinta_file );
	}
}

fwrite( STDOUT, sprintf( "Wrote %d cases to tests/corpus.\n", count( $imprinta_written ) / 2 ) );
