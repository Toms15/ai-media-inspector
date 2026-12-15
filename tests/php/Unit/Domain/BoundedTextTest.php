<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\BoundedText;
use PHPUnit\Framework\TestCase;

/**
 * Length cap for untrusted text.
 */
final class BoundedTextTest extends TestCase {

	public function test_short_text_is_unchanged(): void {
		$this->assertSame( 'Adobe Firefly', BoundedText::cut( 'Adobe Firefly', 64 ) );
	}

	public function test_cuts_at_a_character_boundary(): void {
		$this->assertSame( 'aé', BoundedText::cut( 'aéé', 4 ) );
	}

	public function test_invalid_utf8_from_the_file_is_replaced(): void {
		$cut = BoundedText::cut( "ok\xC3\x28\xFFend", 64 );

		$this->assertMatchesRegularExpression( '//u', $cut );
		$this->assertStringStartsWith( 'ok', $cut );
		$this->assertStringEndsWith( 'end', $cut );
	}
}
