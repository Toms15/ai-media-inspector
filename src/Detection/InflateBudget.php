<?php
/**
 * Bounded decompression over one file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * What the compressed texts of one file may inflate to in all, sound or not.
 * A damaged text counts towards no cap of MetadataPayloads and does not stop
 * the walk, so without this a file could have thousands of them inflated.
 */
final class InflateBudget {

	/**
	 * Most compressed texts inflated: a chunk of a few hundred bytes can
	 * inflate to about 260 KB before any cap is checked.
	 */
	private const MAX_STREAMS = 256;

	/**
	 * Most text inflated, in bytes: at least about twice what the sound ones
	 * can take.
	 */
	private const MAX_TEXT = 32 * 1024 * 1024;

	/**
	 * Most bytes one byte of deflate data can inflate to.
	 */
	private const MAX_DEFLATE_RATIO = 1032;

	/**
	 * Compressed texts met so far.
	 *
	 * @var int
	 */
	private int $streams = 0;

	/**
	 * Bytes of text that may still be inflated.
	 *
	 * @var int
	 */
	private int $left = self::MAX_TEXT;

	/**
	 * Counts one more compressed text, before any of it is inflated.
	 *
	 * @throws UnreadableFile When there are too many.
	 */
	public function admit(): void {
		if ( ++$this->streams > self::MAX_STREAMS ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}
	}

	/**
	 * At most $max bytes of a compressed text, and whether there was more. How
	 * far a corrupt stream got is not known, so it counts as the most its
	 * bytes could have inflated to.
	 *
	 * @param string $data zlib stream (untrusted).
	 * @param int    $max  Longest text returned, in bytes.
	 * @return array{string, bool}
	 *
	 * @throws UnreadableFile When the stream is corrupt or truncated, or the text is past what is left.
	 */
	public function inflate( string $data, int $max ): array {
		$left        = $this->left;
		$cap         = min( $max, $left );
		$this->left -= min( $cap, self::MAX_DEFLATE_RATIO * strlen( $data ) );

		[ $text, $cut, $ended ] = Inflater::inflate( $data, $cap );
		$this->left             = $left - strlen( $text );

		if ( $cut && $cap < $max ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}
		if ( ! $cut && ! $ended ) {
			throw new UnreadableFile( 'Compressed metadata is truncated.' );
		}

		return array( $text, $cut );
	}
}
