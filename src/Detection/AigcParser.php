<?php
/**
 * AIGC label parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\AigcLabel;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what an AIGC label says from its JSON text, never keeping the text
 * (ADR 0016, research `non-standard-ai-traces.md` §1). XMP holds the label
 * object itself; EXIF `UserComment` and PNG text wrap it in an object under
 * the key `AIGC`. Only a `Label` of exactly 1, string or number, states
 * generated content with certainty; everything else is uncertain.
 *
 * A text cut at the cap cannot parse as JSON, so it is cut back to its last
 * whole member, closed there and parsed: `Label` counts only in valid JSON, at
 * its own place, under a single wrapper.
 */
final class AigcParser {

	/**
	 * Most bytes of a label read: its reserved fields can hold signatures and
	 * certificates.
	 */
	public const MAX_TEXT_LENGTH = GenerationParameters::MAX_TEXT_LENGTH;

	/**
	 * Most labels read from one XMP packet, and from one file's PNG text.
	 */
	public const MAX_LABELS = 8;

	/**
	 * Deepest JSON nesting parsed.
	 */
	private const JSON_DEPTH = 64;

	/**
	 * The key wrapping the label outside XMP.
	 */
	private const WRAPPER = 'AIGC';

	/**
	 * One JSON token: a whole string, a punctuation mark, or a bare value.
	 */
	private const TOKEN = '/\G\s*+("(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:,]|[^\s"{}\[\]:,]++)/s';

	/**
	 * The label in the XMP property's text; null when it is blank.
	 *
	 * @param string $text Text, whole or cut anywhere past MAX_TEXT_LENGTH.
	 */
	public static function xmp( string $text ): ?AigcLabel {
		$cut = strlen( $text ) > self::MAX_TEXT_LENGTH;

		return self::field( substr( $text, 0, self::MAX_TEXT_LENGTH ), $cut, array( 'Label' ) );
	}

	/**
	 * The label in a PNG text chunk of its own keyword; null when it is blank.
	 *
	 * @param string $text Text, at most MAX_TEXT_LENGTH bytes.
	 * @param bool   $cut  Whether the value was longer and $text is its start.
	 */
	public static function png( string $text, bool $cut ): ?AigcLabel {
		return self::field( $text, $cut, array( self::WRAPPER, 'Label' ) );
	}

	/**
	 * The label in an EXIF `UserComment`, a general field: null unless it is
	 * a JSON object with the key `AIGC`, even a damaged or cut one.
	 *
	 * @param string $text Decoded text, at most MAX_TEXT_LENGTH bytes.
	 * @param bool   $cut  Whether the value was longer and $text is its start.
	 */
	public static function user_comment( string $text, bool $cut ): ?AigcLabel {
		$text = trim( $text );
		if ( ! str_starts_with( $text, '{' ) ) {
			return null;
		}

		$object = $cut ? null : self::decode( $text );
		$found  = is_array( $object ) ? array_key_exists( self::WRAPPER, $object ) : self::members( $text )['wrappers'] > 0;

		return $found ? self::png( $text, $cut ) : null;
	}

	/**
	 * The label in a field that holds nothing else; null when it is blank.
	 *
	 * @param string   $text Text.
	 * @param bool     $cut  Whether it is only the start of the value.
	 * @param string[] $path Keys leading to `Label`.
	 */
	private static function field( string $text, bool $cut, array $path ): ?AigcLabel {
		$text = trim( $text );
		if ( '' === $text && ! $cut ) {
			return null;
		}

		$value = self::decode( $cut ? self::closed( $text, $path ) : $text );
		foreach ( $path as $key ) {
			$value = is_array( $value ) ? $value[ $key ] ?? null : null;
		}

		// Number 1 and 1.0 are the same JSON value; true is not a number.
		$certain = is_string( $value ) ? '1' === trim( $value ) : 1 === $value || 1.0 === $value;

		return $certain ? AigcLabel::Generated : AigcLabel::Uncertain;
	}

	/**
	 * A JSON text's value, or null. Bytes that are not UTF-8 (PNG `tEXt` is
	 * Latin-1) are replaced, so they cannot hide the `Label` beside them.
	 *
	 * @param string $json JSON text (untrusted).
	 */
	private static function decode( string $json ): mixed {
		return json_decode( $json, true, self::JSON_DEPTH, JSON_INVALID_UTF8_SUBSTITUTE );
	}

	/**
	 * A cut object up to the last comma between members at the depth of
	 * `Label` or above, closed there; '' when what is left could mislead: the
	 * wrapper is not there exactly once, or a `Label` begins after that comma.
	 * Only objects are closed, so an array in their place does not parse.
	 *
	 * @param string   $text Start of the JSON text (untrusted).
	 * @param string[] $path Keys leading to `Label`.
	 */
	private static function closed( string $text, array $path ): string {
		$members = self::members( $text, count( $path ) );
		if ( $members['label'] > $members['end'] || ( count( $path ) > 1 && 1 !== $members['wrappers'] ) ) {
			return '';
		}

		return substr( $text, 0, $members['end'] ) . str_repeat( '}', $members['depth'] );
	}

	/**
	 * Walks the tokens of a cut or damaged JSON object, without judging its
	 * syntax: how many times the wrapper is a key of it, where the last comma
	 * at $level or above is and how deep, and where the last `Label` key at
	 * $level is (0 for none).
	 *
	 * @param string $text  Text (untrusted).
	 * @param int    $level Depth of the object holding `Label`.
	 * @return array{wrappers: int, end: int, depth: int, label: int}
	 */
	private static function members( string $text, int $level = 1 ): array {
		$found  = array(
			'wrappers' => 0,
			'end'      => 0,
			'depth'    => 0,
			'label'    => 0,
		);
		$length = strlen( $text );
		$offset = 0;
		$depth  = 0;
		$last   = ''; // The last token, a key if it is a string and a colon follows it.

		while ( $offset < $length && 1 === preg_match( self::TOKEN, $text, $match, 0, $offset ) ) {
			$offset += strlen( $match[0] );
			$token   = $match[1];

			if ( '{' === $token || '[' === $token ) {
				++$depth;
			} elseif ( '}' === $token || ']' === $token ) {
				--$depth;
			} elseif ( ',' === $token && $depth > 0 && $depth <= $level ) {
				$found['end']   = $offset - 1;
				$found['depth'] = $depth;
			} elseif ( ':' === $token && $depth > 0 && $depth <= $level && str_starts_with( $last, '"' ) ) {
				$key = self::decode( $last );
				if ( 1 === $depth && self::WRAPPER === $key ) {
					++$found['wrappers'];
				}
				if ( $level === $depth && 'Label' === $key ) {
					$found['label'] = $offset;
				}
			}
			$last = $token;
		}

		return $found;
	}
}
