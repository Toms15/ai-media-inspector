<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\KnownGenerators;
use PHPUnit\Framework\TestCase;

/**
 * The filterable list of known generator names.
 */
final class KnownGeneratorsTest extends TestCase {

	/**
	 * Each case: field value, whether the built-in list matches it.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function fields(): array {
		return array(
			'exact name'           => array( 'Midjourney', true ),
			'name with a version'  => array( 'Midjourney v6.1', true ),
			'other case'           => array( 'adobe firefly 3', true ),
			'inside a longer word' => array( 'Imagenomic Portraiture', false ),
			'editor'               => array( 'Adobe Photoshop 26.0', false ),
			'invalid utf-8'        => array( "Stable Diffusion \xC3", true ),
			'empty'                => array( '', false ),
			'FLUX'                 => array( 'FLUX.1 [dev]', true ),
			'FLUX inside a word'   => array( 'Fluxus Editor 2', false ),
			'Runway'               => array( 'runway gen-4', true ),
			'RunwayML'             => array( 'RunwayML Gen-3', true ),
			'Kling'                => array( 'Kling AI 2.1', true ),
			'Gemini'               => array( 'Gemini 2.5 Flash Image', true ),
			'Firefly alone'        => array( 'Firefly Image 4', true ),
			'Recraft'              => array( 'Recraft V3', true ),
			'Seedream'             => array( 'SEEDREAM 4.0', true ),
			'Grok'                 => array( 'Grok Imagine', true ),
			'SD.Next'              => array( 'SD.Next', true ),
			'SD.Next, other text'  => array( 'SD Next 2', false ),
			'OpenAI inside a word' => array( 'OpenAImage Editor', false ),
		);
	}

	/**
	 * Whole-word, case-insensitive match.
	 *
	 * @dataProvider fields
	 *
	 * @param string $field    Field value.
	 * @param bool   $expected Whether it matches.
	 */
	public function test_matches_whole_names_ignoring_case( string $field, bool $expected ): void {
		$this->assertSame( $expected, ( new KnownGenerators( KnownGenerators::DEFAULTS ) )->matches( $field ) );
	}

	public function test_finds_every_name_as_the_list_writes_it(): void {
		$generators = new KnownGenerators( array( ...KnownGenerators::DEFAULTS, 'My Model', 'My Model Pro' ) );

		$this->assertSame( array( 'ChatGPT', 'DALL·E' ), $generators->find( 'chatgpt dall·e, ChatGPT' ) );
		$this->assertSame( array( 'My Model Pro' ), $generators->find( 'my model pro 2' ), 'The longer name wins.' );
		$this->assertSame( array(), $generators->find( 'Adobe Photoshop 26.0, GIMP 2.10' ) );
	}

	public function test_a_filtered_list_replaces_the_built_in_one_and_drops_junk(): void {
		$generators = KnownGenerators::from_filter_result( array( 'My Model (beta)', '', 42, null, array( 'x' ) ) );

		$this->assertTrue( $generators->matches( 'Rendered by my model (beta) 2' ) );
		$this->assertFalse( $generators->matches( 'Midjourney' ) );
	}

	public function test_an_empty_filtered_list_matches_nothing(): void {
		$this->assertFalse( KnownGenerators::from_filter_result( array() )->matches( 'Midjourney' ) );
	}

	public function test_a_filter_that_returns_no_array_keeps_the_built_in_list(): void {
		$this->assertTrue( KnownGenerators::from_filter_result( 'Midjourney' )->matches( 'Midjourney' ) );
	}
}
