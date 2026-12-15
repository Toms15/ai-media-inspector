<?php
/**
 * PNG generation parameters recognition.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Tells generation parameters in a PNG text chunk from the chunk's keyword
 * and the first bytes of its text, so the prompt is never read in full:
 * Stable Diffusion web UIs write `parameters`; ComfyUI writes its graph as a
 * JSON object under `prompt` and `workflow`. A `prompt` that is not a JSON
 * object is an ordinary caption, not generation parameters.
 */
final class GenerationParameters {

	private const KEYWORDS = array( 'parameters', 'prompt', 'workflow' );

	/**
	 * Whether chunks under $keyword may hold generation parameters.
	 *
	 * @param string $keyword PNG text keyword.
	 */
	public static function is_keyword( string $keyword ): bool {
		return in_array( $keyword, self::KEYWORDS, true );
	}

	/**
	 * Whether the chunk holds generation parameters.
	 *
	 * @param string $keyword PNG text keyword.
	 * @param string $head    First bytes of the text.
	 */
	public static function recognise( string $keyword, string $head ): bool {
		$head = ltrim( $head );

		return 'parameters' === $keyword ? '' !== $head : str_starts_with( $head, '{' );
	}
}
