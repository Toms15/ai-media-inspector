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
 * fields. A match gives a Signal for `review`, never `generated`. The IPTC
 * AI System Used field is matched too, only to name the AI tool. Software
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
		'GPT-4o',
		'gpt-image',
		'Grok',
		'Ideogram',
		'Imagen',
		'InvokeAI',
		'Kling',
		'Leonardo.Ai',
		'Midjourney',
		'NovelAI',
		'OpenAI',
		'Recraft',
		'Runway',
		'RunwayML',
		'SD.Next',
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
	public const MAX_FIELD_LENGTH = 1024;

	/**
	 * The names, longer ones first.
	 *
	 * @var list<string>
	 */
	private readonly array $names;

	/**
	 * One case-insensitive pattern matching any name as a whole word, each
	 * marked with its index, or null when the list is empty.
	 *
	 * @var string|null
	 */
	private readonly ?string $pattern;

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
		$names = self::clean( $names );
		usort( $names, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );

		$branches = array();
		foreach ( $names as $i => $name ) {
			$branches[] = preg_quote( $name, '/' ) . '(*MARK:' . $i . ')';
		}

		$this->names   = $names;
		$this->pattern = $branches ? '/(?<![\p{L}\p{N}])(?:' . implode( '|', $branches ) . ')(?![\p{L}\p{N}])/iu' : null;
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
	 * Whether $field names a known generator (see find()).
	 *
	 * @param string $field Software or creator-tool value (untrusted).
	 */
	public function matches( string $field ): bool {
		return array() !== $this->find( $field );
	}

	/**
	 * The known generators $field names as whole words, ignoring case, each
	 * once and as the list writes it, never the field's own text: "Midjourney
	 * v6" gives "Midjourney", "Imagenomic" does not give "Imagen".
	 *
	 * @param string $field Software, creator-tool or AI system value (untrusted).
	 * @return list<string>
	 */
	public function find( string $field ): array {
		if ( null === $this->pattern ) {
			return array();
		}

		preg_match_all( $this->pattern, BoundedText::cut( $field, self::MAX_FIELD_LENGTH ), $matches, PREG_SET_ORDER );

		$found = array();
		foreach ( $matches as $match ) {
			$found[ (int) ( $match['MARK'] ?? 0 ) ] = true;
		}

		return array_map( fn( int $i ): string => $this->names[ $i ], array_keys( $found ) );
	}

	/**
	 * The one entry that says which AI tool a software field's value names, or
	 * null: the first that names a product, else the first that names only a
	 * vendor (ADR 0016). "Azure OpenAI DALL-E" gives "DALL-E", not "OpenAI".
	 *
	 * @param string $field Software or creator-tool value (untrusted).
	 */
	public function most_specific( string $field ): ?string {
		$found = $this->find( $field );
		foreach ( $found as $entry ) {
			if ( ! AiTools::is_vendor( $entry ) ) {
				return $entry;
			}
		}

		return $found[0] ?? null;
	}
}
