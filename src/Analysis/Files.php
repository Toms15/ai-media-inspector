<?php
/**
 * What a local file looks like.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Storage\AnalysisCodec;

defined( 'ABSPATH' ) || exit;

/**
 * Takes the fingerprint of local files, never of remote ones.
 */
final class Files {

	/**
	 * Size, mtime and (with $hash) content hash of a local file, or null when
	 * the path is a stream wrapper (remote storage) or not a readable file.
	 *
	 * @param string $path Absolute path.
	 * @param bool   $hash Whether to hash the content; the quick check does not.
	 */
	public static function fingerprint( string $path, bool $hash = true ): ?FileFingerprint {
		if ( wp_is_stream( $path ) ) {
			return null;
		}

		clearstatcache( true, $path );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$size  = filesize( $path );
		$mtime = filemtime( $path );
		$sum   = $hash ? hash_file( AnalysisCodec::HASH_ALGORITHM, $path ) : str_repeat( '0', 64 );
		if ( false === $size || false === $mtime || false === $sum ) {
			return null;
		}

		return new FileFingerprint( $size, $mtime, $sum );
	}
}
