<?php
/**
 * Capped zlib decompression.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Inflates zlib data (PNG `zTXt`, compressed `iTXt`) without ever holding
 * more than a cap of output: the input is fed in small pieces, so one piece
 * can expand by at most about a thousand times its size before the cap is
 * checked again.
 */
final class Inflater {

	/**
	 * Input fed per step, in bytes.
	 */
	private const STEP = 256;

	/**
	 * At most $max bytes of the inflated data, and whether there was more.
	 *
	 * @param string $data zlib stream (untrusted).
	 * @param int    $max  Output cap in bytes.
	 * @return array{string, bool, bool} The output; true when it was cut at the cap; true when the stream ended.
	 *
	 * @throws UnreadableFile When the stream is corrupt or zlib is missing.
	 */
	public static function inflate( string $data, int $max ): array {
		if ( ! function_exists( 'inflate_init' ) ) {
			throw new UnreadableFile( 'Compressed metadata cannot be read: the zlib extension is missing.' );
		}

		$output = '';
		set_error_handler( static fn(): bool => throw new UnreadableFile( 'Compressed metadata is corrupt.' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Turns zlib warnings on hostile input into an Error status.

		try {
			$context = inflate_init( ZLIB_ENCODING_DEFLATE );
			if ( false === $context ) {
				throw new UnreadableFile( 'Compressed metadata cannot be read.' );
			}

			for ( $offset = 0, $length = strlen( $data ); $offset < $length; $offset += self::STEP ) {
				$output .= (string) inflate_add( $context, substr( $data, $offset, self::STEP ), ZLIB_SYNC_FLUSH );
				if ( strlen( $output ) > $max ) {
					return array( substr( $output, 0, $max ), true, false );
				}
				if ( ZLIB_STREAM_END === inflate_get_status( $context ) ) {
					return array( $output, false, true );
				}
			}
		} catch ( UnreadableFile $e ) {
			throw $e;
		} catch ( Throwable ) {
			throw new UnreadableFile( 'Compressed metadata is corrupt.' );
		} finally {
			restore_error_handler();
		}

		return array( $output, false, false );
	}
}
