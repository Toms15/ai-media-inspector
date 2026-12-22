<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\AiMentions;
use AiMediaInspector\Detection\AiTools;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Domain\DetectionResult;
use PHPUnit\Framework\TestCase;

/**
 * One name per AI tool, whatever list or spelling it was matched with.
 */
final class AiToolsTest extends TestCase {

	/**
	 * Each case: entries matched, tools they name.
	 *
	 * @return array<string, array{list<string>, list<string>}>
	 */
	public static function entries(): array {
		return array(
			'spellings of DALL-E'          => array( array( 'DALL·E', 'DALL-E', 'dall-e' ), array( 'DALL-E' ) ),
			'short and full name'          => array( array( 'Firefly', 'Adobe Firefly', 'Google Gemini', 'Gemini' ), array( 'Adobe Firefly', 'Google Gemini' ) ),
			'company and domain name'      => array( array( 'RunwayML', 'Runway' ), array( 'Runway' ) ),
			'a company is not its product' => array( array( 'OpenAI', 'ChatGPT' ), array( 'OpenAI', 'ChatGPT' ) ),
			'OpenAI models'                => array( array( 'gpt-image', 'GPT-4o', 'OpenAI' ), array( 'OpenAI' ) ),
			'a filtered list, other case'  => array( array( 'midjourney' ), array( 'Midjourney' ) ),
			'a name added by a filter'     => array( array( 'My Model', 'Midjourney', 'My Model' ), array( 'My Model', 'Midjourney' ) ),
		);
	}

	/**
	 * Each tool comes once, under one name.
	 *
	 * @dataProvider entries
	 *
	 * @param string[] $entries  Entries of the lists.
	 * @param string[] $expected Tools.
	 */
	public function test_each_tool_comes_once_under_one_name( array $entries, array $expected ): void {
		$this->assertSame( $expected, AiTools::named( $entries ) );
	}

	public function test_every_name_of_the_free_text_list_is_a_tool_of_the_software_list(): void {
		$this->assertLessThanOrEqual( DetectionResult::MAX_AI_TOOLS, count( AiTools::named( KnownGenerators::DEFAULTS ) ), 'The built-in list fits the cap.' );
		$this->assertSame( array(), array_diff( AiTools::named( AiMentions::NAMES ), AiTools::named( KnownGenerators::DEFAULTS ) ) );
	}
}
