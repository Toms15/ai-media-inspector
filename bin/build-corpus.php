<?php
/**
 * Writes the shared fixture corpus (tests/corpus) from CorpusCases: one image
 * per case and the JSON of the Detection result it must give. Run it after
 * changing a case, then commit the files; the tests never run it.
 *
 * Usage: composer corpus
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- A command-line build script outside WordPress.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, faked as in the unit suite.

use AiMediaInspector\Tests\Fixtures\CorpusCases;

require dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/aimi-corpus/' );
}

$aimi_root    = dirname( __DIR__ ) . '/tests/corpus';
$aimi_written = array();

foreach ( CorpusCases::all() as $aimi_path => [ $aimi_description, $aimi_bytes, $aimi_expected ] ) {
	$aimi_image = $aimi_root . '/' . $aimi_path;
	$aimi_json  = preg_replace( '/\.[a-z]+$/', '.json', $aimi_image );
	if ( ! is_dir( dirname( $aimi_image ) ) ) {
		mkdir( dirname( $aimi_image ), 0755, true );
	}

	$aimi_case = array_merge(
		array(
			'file'        => basename( $aimi_path ),
			'description' => $aimi_description,
		),
		$aimi_expected
	);

	file_put_contents( $aimi_image, $aimi_bytes );
	file_put_contents( $aimi_json, json_encode( $aimi_case, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
	$aimi_written[ $aimi_image ] = true;
	$aimi_written[ $aimi_json ]  = true;
}

// Drop the files of cases that no longer exist; top-level files (README, RULES_VERSION, LICENSE) stay.
$aimi_files = glob( $aimi_root . '/*/*' );
foreach ( false === $aimi_files ? array() : $aimi_files as $aimi_file ) {
	if ( ! isset( $aimi_written[ $aimi_file ] ) ) {
		unlink( $aimi_file );
	}
}

fwrite( STDOUT, sprintf( "Wrote %d cases to tests/corpus.\n", count( $aimi_written ) / 2 ) );
