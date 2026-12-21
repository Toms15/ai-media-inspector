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
		'DALL·E'   => 'DALL-E',
		'Firefly'  => 'Adobe Firefly',
		'Gemini'   => 'Google Gemini',
		'RunwayML' => 'Runway',
	);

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
}
