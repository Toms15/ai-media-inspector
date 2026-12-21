<?php
/**
 * Known generator names.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\BoundedText;

defined( 'ABSPATH' ) || exit;

/**
 * Names of AI image generators looked for in software and creator-tool
 * fields. A match gives a Signal for `review`, never `generated`. Software
 * fields give context, so the list may hold names that are ordinary words
 * elsewhere (Firefly, Gemini, Runway; ADR 0016). The list is plain data so
 * the unit suite can drive it; WordPress passes it through the
 * `aimi_known_generators` filter (see DetectorFactory).
 */
final class KnownGenerators {

	/**
	 * The built-in list.
	 */
	public const DEFAULTS = array(
		'Automatic1111',
		'ChatGPT',
		'ComfyUI',
		'DALL-E',
		'DALL·E',
		'Firefly',
		'FLUX',
		'Fooocus',
		'Gemini',
		'Grok',
		'Ideogram',
		'Imagen',
		'InvokeAI',
		'Kling',
		'Leonardo.Ai',
		'Midjourney',
		'NovelAI',
		'Recraft',
		'Runway',
		'RunwayML',
		'Seedream',
		'Stable Diffusion',
	);

	/**
	 * Most names kept from a filtered list.
	 */
	public const MAX_NAMES = 200;

	/**
	 * Longest name kept, in bytes.
	 */
	public const MAX_NAME_LENGTH = 100;

	/**
	 * Longest field value matched, in bytes.
	 */
	private const MAX_FIELD_LENGTH = 1024;

	/**
	 * One case-insensitive pattern matching any name as a whole word, or null
	 * when the list is empty.
	 *
	 * @var string|null
	 */
	private ?string $pattern = null;

	/**
	 * A list as it may come from a filter, made safe: anything that is not a
	 * non-empty string is dropped, entries are trimmed and cut to
	 * MAX_NAME_LENGTH, and the list to MAX_NAMES. AiMentions uses it too.
	 *
	 * @param array<mixed> $names Entries.
	 * @return list<string>
	 */
	public static function clean( array $names ): array {
		$clean = array();
		foreach ( $names as $name ) {
			if ( count( $clean ) >= self::MAX_NAMES ) {
				break;
			}

			if ( is_string( $name ) && '' !== trim( $name ) ) {
				$clean[] = BoundedText::cut( trim( $name ), self::MAX_NAME_LENGTH );
			}
		}

		return $clean;
	}

	/**
	 * Builds the list; junk entries are dropped (clean()).
	 *
	 * @param array<mixed> $names Generator names, possibly from a filter.
	 */
	public function __construct( array $names ) {
		$quoted = array_map( static fn( string $name ): string => preg_quote( $name, '/' ), self::clean( $names ) );

		if ( $quoted ) {
			$this->pattern = '/(?<![\p{L}\p{N}])(?:' . implode( '|', $quoted ) . ')(?![\p{L}\p{N}])/iu';
		}
	}

	/**
	 * The list from the value a filter returned; anything but an array falls
	 * back to the built-in list.
	 *
	 * @param mixed $filtered Filter result.
	 */
	public static function from_filter_result( mixed $filtered ): self {
		return new self( is_array( $filtered ) ? $filtered : self::DEFAULTS );
	}

	/**
	 * Whether $field names a known generator as a whole word, ignoring case:
	 * "Midjourney v6" matches "Midjourney", "Imagenomic" does not match "Imagen".
	 *
	 * @param string $field Software or creator-tool value (untrusted).
	 */
	public function matches( string $field ): bool {
		if ( null === $this->pattern ) {
			return false;
		}

		return 1 === preg_match( $this->pattern, BoundedText::cut( $field, self::MAX_FIELD_LENGTH ) );
	}
}
