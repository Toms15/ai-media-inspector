<?php
/**
 * Builds minimal image files in code, so no binary fixture is committed.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Tests\Fixtures;

/**
 * Byte-level builders for JPEG, PNG, WebP and ISOBMFF files and the metadata
 * they carry. The images hold no pixels worth decoding: the detector reads
 * only the metadata containers.
 */
final class FixtureFactory {

	public const DST_URI = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

	/**
	 * Temporary files written by file(), removed by remove_files().
	 *
	 * @var list<string>
	 */
	private static array $files = array();

	/**
	 * Writes $bytes to a temporary file and returns its path.
	 *
	 * @param string $bytes File content.
	 */
	public static function file( string $bytes ): string {
		$path = (string) tempnam( sys_get_temp_dir(), 'aimi' );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture, no WordPress.

		self::$files[] = $path;

		return $path;
	}

	/**
	 * An ISOBMFF box.
	 *
	 * @param string $type    Four-character type.
	 * @param string $payload Box content.
	 */
	public static function box( string $type, string $payload ): string {
		return pack( 'N', 8 + strlen( $payload ) ) . $type . $payload;
	}

	/**
	 * An ISOBMFF full box (version and flags before the content).
	 *
	 * @param string $type    Four-character type.
	 * @param int    $version Box version.
	 * @param string $payload Box content after version and flags.
	 */
	public static function full_box( string $type, int $version, string $payload ): string {
		return self::box( $type, chr( $version ) . "\x00\x00\x00" . $payload );
	}

	/**
	 * An ISOBMFF `ftyp` box.
	 *
	 * @param string   $major      Major brand.
	 * @param string[] $compatible Compatible brands.
	 */
	public static function ftyp( string $major, array $compatible ): string {
		return self::box( 'ftyp', $major . "\x00\x00\x00\x00" . implode( '', $compatible ) );
	}

	/**
	 * Removes every file written by file().
	 */
	public static function remove_files(): void {
		foreach ( self::$files as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture, no WordPress.
			}
		}

		self::$files = array();
	}
}
