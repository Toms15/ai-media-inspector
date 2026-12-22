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
 * A text cut at the cap cannot parse as JSON, so its tokens are walked to find
 * `Label` at its own place, never a look-alike inside another value.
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
		$found  = is_array( $object ) ? array_key_exists( self::WRAPPER, $object ) : self::scan( $text, array( self::WRAPPER ) )[0];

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

		if ( $cut ) {
			$value = self::scan( $text, $path )[1];
		} else {
			$value = self::decode( $text );
			foreach ( $path as $key ) {
				$value = is_array( $value ) ? $value[ $key ] ?? null : null;
			}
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
	 * Walks the tokens of a cut or damaged JSON object: whether the key at
	 * $path is there, and its value when it is a string or number read whole.
	 * As in a full parse, the last of several wins.
	 *
	 * @param string   $text Text (untrusted).
	 * @param string[] $path Keys leading to the value.
	 * @return array{bool, mixed}
	 */
	private static function scan( string $text, array $path ): array {
		$length = strlen( $text );
		$offset = 0;
		$depth  = 0;
		$keys   = array(); // The last key read at each depth, down to that of $path.
		$last   = null; // The last string, a key if a colon follows it.
		$found  = false;
		$value  = null;

		while ( $offset < $length && 1 === preg_match( self::TOKEN, $text, $match, 0, $offset ) ) {
			$offset += strlen( $match[0] );
			$token   = $match[1];
			$at_path = count( $path ) === $depth && $path === $keys;

			if ( '{' === $token || '[' === $token ) {
				if ( $at_path ) {
					$value = null; // An object or array, not a string or number.
				}
				++$depth;
			} elseif ( '}' === $token || ']' === $token ) {
				unset( $keys[ $depth - 1 ] );
				--$depth;
			} elseif ( ':' === $token ) {
				if ( $depth > 0 && $depth <= count( $path ) ) {
					$keys[ $depth - 1 ] = $last;
					$found              = $found || $path === $keys;
				}
			} elseif ( ',' === $token ) {
				unset( $keys[ $depth - 1 ] );
			} elseif ( '"' === $token[0] ) {
				$last = self::decode( $token );
				if ( $at_path ) {
					$value = $last;
				}
			} elseif ( $at_path ) {
				// A number touching the cut may go on: 1 could be 10.
				$value = $offset < $length ? self::decode( $token ) : null;
			}
		}

		return array( $found, $value );
	}
}
