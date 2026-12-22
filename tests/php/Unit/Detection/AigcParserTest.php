<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\AigcParser;
use AiMediaInspector\Domain\AigcLabel;
use PHPUnit\Framework\TestCase;

/**
 * What an AIGC label's JSON says (ADR 0016): the shapes and the cut values
 * the corpus does not repeat for each container.
 */
final class AigcParserTest extends TestCase {

	/**
	 * Each case: JSON of the label object, and whether it is certain.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function labels(): array {
		return array(
			'string'            => array( '{"Label":"1"}', true ),
			'padded string'     => array( "\n{\"Label\": \" 1 \"}", true ),
			'number'            => array( '{"Label":1}', true ),
			'not UTF-8 beside'  => array( "{\"ContentProducer\":\"Caf\xE9\",\"Label\":\"1\"}", true ),
			'true is no number' => array( '{"Label":true}', false ),
			'longer number'     => array( '{"Label":10}', false ),
			'leading zero'      => array( '{"Label":"01"}', false ),
			'empty'             => array( '{"Label":""}', false ),
			'array'             => array( '{"Label":["1"]}', false ),
			'missing'           => array( '{"ProduceID":"1"}', false ),
			'key in lower case' => array( '{"label":"1"}', false ),
			'nested elsewhere'  => array( '{"ReservedCode1":{"Label":"1"}}', false ),
			'not an object'     => array( '1', false ),
			'too deep to parse' => array( '{"Label":"1","x":' . str_repeat( '[', 100 ) . str_repeat( ']', 100 ) . '}', false ),
		);
	}

	/**
	 * The same object as XMP holds it, and wrapped as EXIF and PNG do.
	 *
	 * @dataProvider labels
	 *
	 * @param string $json    Label object.
	 * @param bool   $certain Whether it states generated content.
	 */
	public function test_only_a_label_of_exactly_1_is_certain( string $json, bool $certain ): void {
		$expected = $certain ? AigcLabel::Generated : AigcLabel::Uncertain;

		$this->assertSame( $expected, AigcParser::xmp( $json ) );
		$this->assertSame( $expected, AigcParser::png( '{"AIGC":' . $json . '}', false ) );
		$this->assertSame( $expected, AigcParser::user_comment( '{"AIGC":' . $json . '}', false ) );
	}

	/**
	 * Each case: the bytes read of a longer value, and whether they are certain.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function cut_labels(): array {
		return array(
			'read whole'               => array( '{"AIGC":{"Label":"1","ReservedCode1":"aaa', true ),
			'number read whole'        => array( '{"AIGC": {"Label": 1, "Reserv', true ),
			'after an escaped value'   => array( '{"AIGC":{"ReservedCode1":"{\"Label\":\"2\"}\\\\","x":[{"y":1}],"Label":"1","a', true ),
			'number touching the cut'  => array( '{"AIGC":{"Label":1', false ),
			'string cut'               => array( '{"AIGC":{"Label":"1', false ),
			'other value'              => array( '{"AIGC":{"Label":"2","a', false ),
			'after the cut'            => array( '{"AIGC":{"ReservedCode1":"aaa', false ),
			'only in an escaped value' => array( '{"AIGC":{"ReservedCode1":"{\"Label\":\"1\"}","a', false ),
			'only deeper'              => array( '{"AIGC":{"x":{"Label":"1"},"a', false ),
			'only in an array'         => array( '{"AIGC":[{"Label":"1"},"a', false ),
			'comma not read'           => array( '{"AIGC":{"Label":"1"', false ),
			'wrapper closed'           => array( '{"AIGC":{"Label":"1"},"x":"aaa', true ),
			'arrays with keys'         => array( '["AIGC":["Label":"1","x":"aaa', false ),
			'label in an array'        => array( '{"AIGC":["Label":"1","x":"aaa', false ),
			'malformed before'         => array( '{"AIGC":{"x" "y","Label":"1","a', false ),
			'mismatched brackets'      => array( '{"AIGC":{"x":[1},"Label":"1","a', false ),
			'missing colon'            => array( '{"AIGC"{"Label":"1","a', false ),
			'wrapper repeated'         => array( '{"AIGC":{"Label":"1"},"AIGC":{"x":2},"R":"aaa', false ),
			'wrapper repeated at cut'  => array( '{"AIGC":{"Label":"1"},"AIGC":{"x":"aaa', false ),
			'wrapper repeated, same'   => array( '{"AIGC":{"Label":"1"},"AIGC":{"Label":"1","x":"aaa', false ),
			'wrapper repeated, escape' => array( '{"AIGC":{"Label":"1"},"\u0041IGC":{"x":"aaa', false ),
			'label repeated at cut'    => array( '{"AIGC":{"Label":"1","Label":"2', false ),
			'no wrapper'               => array( '{"Label":"1","x":"aaa', false ),
			'last one wins'            => array( '{"AIGC":{"Label":"1","Label":{"x":"1"},"a', false ),
		);
	}

	/**
	 * Past the cap, `Label` counts at its own place only.
	 *
	 * @dataProvider cut_labels
	 *
	 * @param string $text    Start of the value.
	 * @param bool   $certain Whether it states generated content.
	 */
	public function test_a_cut_label_counts_only_when_read_whole_at_its_place( string $text, bool $certain ): void {
		$expected = $certain ? AigcLabel::Generated : AigcLabel::Uncertain;

		$this->assertSame( $expected, AigcParser::png( $text, true ) );
		if ( $certain ) {
			$this->assertSame( $expected, AigcParser::user_comment( $text, true ) );
		} else {
			$this->assertNotSame( AigcLabel::Generated, AigcParser::user_comment( $text, true ), 'Uncertain, or no label at all.' );
		}
	}

	public function test_a_cut_xmp_label_has_no_wrapper(): void {
		$long = str_repeat( 'a', AigcParser::MAX_TEXT_LENGTH );

		$this->assertSame( AigcLabel::Generated, AigcParser::xmp( '{"Label":"1","ReservedCode1":"' . $long . '"}' ) );
		$this->assertSame( AigcLabel::Uncertain, AigcParser::xmp( '{"AIGC":{"Label":"1","ReservedCode1":"' . $long . '"}}' ) );
		$this->assertSame( AigcLabel::Uncertain, AigcParser::xmp( '["Label":"1","ReservedCode1":"' . $long . '"]' ) );
	}

	public function test_a_user_comment_is_a_label_only_with_the_key_aigc(): void {
		foreach ( array( '', 'AIGC', '"AIGC"', '{"Label":"1"}', '{"x":{"AIGC":{"Label":"1"}}}', '{"x":"AIGC"}', '{"x":"AIGC' ) as $text ) {
			$this->assertNull( AigcParser::user_comment( $text, false ), $text );
			$this->assertNull( AigcParser::user_comment( $text, true ), $text );
		}

		$this->assertSame( AigcLabel::Uncertain, AigcParser::user_comment( '{"AIGC":{"Label":"1"', false ), 'Damaged, not cut.' );
	}

	public function test_hostile_nesting_at_the_cap_ends_quietly(): void {
		$this->assertSame( AigcLabel::Uncertain, AigcParser::png( str_repeat( '{', AigcParser::MAX_TEXT_LENGTH ), true ) );
		$this->assertSame( AigcLabel::Uncertain, AigcParser::png( '{"AIGC":"' . str_repeat( '\\"', 32 * 1024 ), true ) );
	}
}
