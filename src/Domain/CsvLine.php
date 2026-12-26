<?php
/**
 * One line of a CSV export, safe from formula injection.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Builds RFC 4180 lines whose text cells a spreadsheet never runs as a
 * formula. File names and errors in the export come from the library and the
 * file, which are untrusted: a text cell that starts with `=`, `+`, `-`, `@`,
 * one of their full-width forms (a formula in some locales, such as Japanese),
 * a tab, a carriage return or a line feed, also after leading whitespace,
 * Unicode spaces, a BOM or NUL (spreadsheets may trim them on import), gets a
 * leading apostrophe, so the spreadsheet shows it as text. Integers are
 * written as they are.
 */
final class CsvLine {

	/**
	 * Characters that make a spreadsheet read a cell as a formula. The last
	 * four are the full-width `=`, `+`, `-` and `@`.
	 */
	private const FORMULA_START = array( '=', '+', '-', '@', "\t", "\r", "\n", "\u{FF1D}", "\u{FF0B}", "\u{FF0D}", "\u{FF20}" );

	/**
	 * The CSV line of $cells, ending with CRLF.
	 *
	 * @param list<string|int|null> $cells Cells in column order.
	 */
	public static function of( array $cells ): string {
		return implode( ',', array_map( array( self::class, 'cell' ), $cells ) ) . "\r\n";
	}

	/**
	 * One cell, neutralised and quoted.
	 *
	 * @param string|int|null $value Cell value.
	 */
	public static function cell( string|int|null $value ): string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}

		$text    = (string) $value;
		$trimmed = preg_replace( '/^[\s\x{00A0}\x{2000}-\x{200B}\x{3000}\x{FEFF}\x00]+/u', '', $text ) ?? ltrim( $text, " \t\r\n\0\x0B" );
		if ( self::starts_formula( $text ) || self::starts_formula( $trimmed ) ) {
			$text = "'" . $text;
		}

		return '"' . str_replace( '"', '""', $text ) . '"';
	}

	/**
	 * Whether $text starts with one of the FORMULA_START characters, which may
	 * be longer than one byte.
	 *
	 * @param string $text Text to check.
	 */
	private static function starts_formula( string $text ): bool {
		foreach ( self::FORMULA_START as $start ) {
			if ( str_starts_with( $text, $start ) ) {
				return true;
			}
		}

		return false;
	}
}
