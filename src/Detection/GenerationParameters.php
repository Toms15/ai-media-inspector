<?php
/**
 * Generation parameters recognition.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Tells generation parameters from ordinary text by their shape, never by
 * keeping the text: each test answers yes or no, and the caller records only
 * the field it read (ADR 0016, research `non-standard-ai-traces.md` §3–5).
 *
 * In PNG, a tool's own keyword is tested on the first bytes of its text:
 * Stable Diffusion web UIs write `parameters`; ComfyUI writes its graph as a
 * JSON object under `prompt` and `workflow`; InvokeAI writes JSON objects
 * under its own keywords, and once wrote a `Dream` string with an `-S` seed
 * switch. A `prompt` that is not a JSON object is an ordinary caption.
 *
 * General fields (EXIF `UserComment`, IFD0 ASCII tags, PNG `Comment`) need a
 * whole structure, read up to MAX_TEXT_LENGTH: the A1111 infotext line with
 * `Steps:` and `Seed:`, ComfyUI's `prompt:`/`workflow:` JSON, or NovelAI's
 * JSON settings. A value cut at the cap cannot parse as JSON, so it passes on
 * the keys found in the bytes read.
 */
final class GenerationParameters {

	/**
	 * Most bytes of a general field read to test its shape.
	 */
	public const MAX_TEXT_LENGTH = 64 * 1024;

	/**
	 * Deepest JSON nesting parsed.
	 */
	private const JSON_DEPTH = 64;

	/**
	 * PNG keywords tested on the head of their text, and how.
	 */
	private const KEYWORDS = array(
		'parameters'        => 'text',
		'prompt'            => 'json',
		'workflow'          => 'json',
		'invokeai_metadata' => 'json',
		'invokeai_workflow' => 'json',
		'invokeai_graph'    => 'json',
		'invokeai'          => 'json',
		'sd-metadata'       => 'json',
		'Dream'             => 'seed',
		'dream'             => 'seed',
	);

	/**
	 * IFD0 prefixes ComfyUI writes before its JSON.
	 */
	private const COMFYUI_PREFIXES = array( 'prompt:', 'workflow:' );

	/**
	 * Whether PNG chunks under $keyword may hold generation parameters,
	 * recognised from their head.
	 *
	 * @param string $keyword PNG text keyword.
	 */
	public static function is_keyword( string $keyword ): bool {
		return isset( self::KEYWORDS[ $keyword ] );
	}

	/**
	 * Whether a PNG chunk under one of the tools' keywords holds generation
	 * parameters, from the first bytes of its text.
	 *
	 * @param string $keyword PNG text keyword.
	 * @param string $head    First bytes of the text.
	 */
	public static function recognise( string $keyword, string $head ): bool {
		$head = ltrim( $head );

		return match ( self::KEYWORDS[ $keyword ] ?? null ) {
			'text'  => '' !== $head,
			'json'  => str_starts_with( $head, '{' ),
			'seed'  => 1 === preg_match( '/(?:^|\s)-S\s*\d/', $head ),
			default => false,
		};
	}

	/**
	 * Whether an EXIF `UserComment` holds generation parameters: the A1111
	 * infotext of the Stable Diffusion web UIs, or NovelAI's JSON settings.
	 *
	 * @param string $text Decoded text, at most MAX_TEXT_LENGTH bytes.
	 * @param bool   $cut  Whether the value was longer and $text is its start.
	 */
	public static function user_comment( string $text, bool $cut ): bool {
		return self::infotext( $text ) || self::novelai( $text, $cut );
	}

	/**
	 * Whether an IFD0 ASCII value is ComfyUI's `prompt:` or `workflow:`
	 * followed by a JSON object; cut at the cap, `prompt:{` with a node's
	 * `"class_type"` key in the bytes read.
	 *
	 * @param string $text Value, at most MAX_TEXT_LENGTH bytes.
	 * @param bool   $cut  Whether the value was longer and $text is its start.
	 */
	public static function comfyui( string $text, bool $cut ): bool {
		foreach ( self::COMFYUI_PREFIXES as $prefix ) {
			if ( ! str_starts_with( $text, $prefix . '{' ) ) {
				continue;
			}

			if ( $cut ) {
				return 'prompt:' === $prefix && str_contains( $text, '"class_type"' );
			}

			return null !== self::json_object( substr( $text, strlen( $prefix ) ) );
		}

		return false;
	}

	/**
	 * Whether a text is NovelAI's settings: a JSON object with `steps` and
	 * `seed`, or `signed_hash`; cut at the cap, those keys in the bytes read.
	 *
	 * @param string $text Text, at most MAX_TEXT_LENGTH bytes.
	 * @param bool   $cut  Whether the value was longer and $text is its start.
	 */
	public static function novelai( string $text, bool $cut ): bool {
		$text = trim( $text );
		if ( ! str_starts_with( $text, '{' ) ) {
			return false;
		}

		if ( $cut ) {
			$has = static fn( string $key ): bool => 1 === preg_match( '/"' . $key . '"\s*:/', $text );

			return ( $has( 'steps' ) && $has( 'seed' ) ) || $has( 'signed_hash' );
		}

		$object = self::json_object( $text );

		return null !== $object && ( ( array_key_exists( 'steps', $object ) && array_key_exists( 'seed', $object ) ) || array_key_exists( 'signed_hash', $object ) );
	}

	/**
	 * Whether a text has the A1111 infotext line: it starts with `Steps:` and
	 * a number and, on the same line, has `Seed:` and a number. The line comes
	 * after the prompt, so a prompt longer than the cap hides it.
	 *
	 * @param string $text Text.
	 */
	private static function infotext( string $text ): bool {
		return 1 === preg_match( '/(?:\A|\n)[ \t]*Steps:[ \t]*\d+,[^\n]*?\bSeed:[ \t]*-?\d/', $text );
	}

	/**
	 * The JSON object a text holds, or null when it is not one.
	 *
	 * @param string $text Text.
	 * @return array<mixed>|null
	 */
	private static function json_object( string $text ): ?array {
		$text = trim( $text );
		if ( ! str_starts_with( $text, '{' ) ) {
			return null;
		}

		$value = json_decode( $text, true, self::JSON_DEPTH );

		return is_array( $value ) ? $value : null;
	}
}
