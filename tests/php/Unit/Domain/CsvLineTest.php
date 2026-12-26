<?php

declare(strict_types=1);

namespace Imprinta\Tests\Unit\Domain;

use Imprinta\Domain\CsvLine;
use PHPUnit\Framework\TestCase;

/**
 * The CSV export never hands a spreadsheet a formula (spec #1, "Scansione
 * della libreria"): file names and errors are untrusted text.
 */
final class CsvLineTest extends TestCase {

	/**
	 * Each case: cell value, expected CSV cell.
	 *
	 * @return array<string, array{string|int|null, string}>
	 */
	public static function cells(): array {
		return array(
			'plain text'        => array( '2026/12/photo.jpg', '"2026/12/photo.jpg"' ),
			'equals'            => array( '=HYPERLINK("http://x","y")', '"\'=HYPERLINK(""http://x"",""y"")"' ),
			'plus'              => array( '+1+1', '"\'+1+1"' ),
			'minus'             => array( '-2+3', '"\'-2+3"' ),
			'at'                => array( '@SUM(A1)', '"\'@SUM(A1)"' ),
			'tab'               => array( "\t=1", "\"'\t=1\"" ),
			'carriage return'   => array( "\r=1", "\"'\r=1\"" ),
			'line feed'         => array( "\n=1", "\"'\n=1\"" ),
			'space then equals' => array( ' =1+1', '"\' =1+1"' ),
			'space then at'     => array( ' @SUM(A1)', '"\' @SUM(A1)"' ),
			'newline then plus' => array( "\n\n+1", "\"'\n\n+1\"" ),
			'nbsp then minus'   => array( "\u{00A0}-1", "\"'\u{00A0}-1\"" ),
			'em space then eq'  => array( "\u{2003}=1", "\"'\u{2003}=1\"" ),
			'zero width then +' => array( "\u{200B}+1", "\"'\u{200B}+1\"" ),
			'ideographic space' => array( "\u{3000}@x", "\"'\u{3000}@x\"" ),
			'bom then minus'    => array( "\u{FEFF}-1", "\"'\u{FEFF}-1\"" ),
			'nul then equals'   => array( "\0=1", "\"'\0=1\"" ),
			'full-width equals' => array( "\u{FF1D}1+1.jpg", "\"'\u{FF1D}1+1.jpg\"" ),
			'full-width plus'   => array( "\u{FF0B}1", "\"'\u{FF0B}1\"" ),
			'full-width minus'  => array( "\u{FF0D}1", "\"'\u{FF0D}1\"" ),
			'full-width at'     => array( "\u{FF20}x", "\"'\u{FF20}x\"" ),
			'skipped then full' => array( " \u{200B}\0\u{FF1D}1", "\"' \u{200B}\0\u{FF1D}1\"" ),
			'full-width letter' => array( "\u{FF21}\u{FF1D}1", "\"\u{FF21}\u{FF1D}1\"" ),
			'only spaces'       => array( '   ', '"   "' ),
			'formula later on'  => array( 'a=1', '"a=1"' ),
			'quotes and commas' => array( 'a "b", c', '"a ""b"", c"' ),
			'newline kept'      => array( "a\nb", "\"a\nb\"" ),
			'empty'             => array( '', '""' ),
			'null'              => array( null, '""' ),
			'integer'           => array( 42, '42' ),
			'negative integer'  => array( -1, '-1' ),
		);
	}

	/**
	 * Text that starts like a formula, also after leading whitespace, gets a leading apostrophe; every text
	 * cell is quoted with its quotes doubled; integers stay numbers.
	 *
	 * @dataProvider cells
	 *
	 * @param string|int|null $value    Cell value.
	 * @param string          $expected Expected CSV cell.
	 */
	public function test_cells_are_quoted_and_never_start_a_formula( string|int|null $value, string $expected ): void {
		$this->assertSame( $expected, CsvLine::cell( $value ) );
	}

	public function test_a_line_joins_cells_and_ends_with_crlf(): void {
		$this->assertSame( "7,\"photo.jpg\",\"'=1+1\"\r\n", CsvLine::of( array( 7, 'photo.jpg', '=1+1' ) ) );
	}
}
