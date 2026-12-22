<?php
/**
 * One name per AI tool.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Gives each AI tool one name, whichever entry of the lists matched it: the
 * lists of KnownGenerators and AiMentions write some tools in several ways,
 * and a tool must be counted once (ADR 0017). A name only a filter added is
 * a tool of its own.
 */
final class AiTools {

	/**
	 * The entries that are another way to write a tool, with its name.
	 */
	private const ALIASES = array(
		'DALL·E'    => 'DALL-E',
		'Firefly'   => 'Adobe Firefly',
		'Gemini'    => 'Google Gemini',
		'GPT-4o'    => 'OpenAI',
		'gpt-image' => 'OpenAI',
		'RunwayML'  => 'Runway',
	);

	/**
	 * The tools that are a vendor's name, not a product's: beside a product
	 * in the same software value they say nothing more (ADR 0016).
	 */
	private const VENDORS = array( 'OpenAI' );

	/**
	 * The tools that entries of the lists name, each once.
	 *
	 * @param string[] $entries Entries of the lists, never text of a file.
	 * @return list<string>
	 */
	public static function named( array $entries ): array {
		$names = array();
		foreach ( array( ...KnownGenerators::DEFAULTS, ...AiMentions::NAMES ) as $name ) {
			$names[ strtolower( $name ) ] = self::ALIASES[ $name ] ?? $name;
		}

		return array_values( array_unique( array_map( static fn( string $entry ): string => $names[ strtolower( $entry ) ] ?? $entry, $entries ) ) );
	}

	/**
	 * Whether an entry of the lists is shown under a vendor's name.
	 *
	 * @param string $entry Entry of the lists.
	 */
	public static function is_vendor( string $entry ): bool {
		return array() !== array_intersect( self::named( array( $entry ) ), self::VENDORS );
	}
}
