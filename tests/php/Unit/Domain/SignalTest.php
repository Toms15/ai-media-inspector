<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use PHPUnit\Framework\TestCase;

/**
 * Signal value object.
 */
final class SignalTest extends TestCase {

	public function test_keeps_what_it_was_given(): void {
		$signal = new Signal( SignalKind::KnownGenerator, 'Midjourney', Container::Exif, Confidence::Low, Scope::ComponentOf );

		$this->assertSame( SignalKind::KnownGenerator, $signal->kind );
		$this->assertSame( 'Midjourney', $signal->value );
		$this->assertSame( Container::Exif, $signal->container );
		$this->assertSame( Confidence::Low, $signal->confidence );
		$this->assertSame( Scope::ComponentOf, $signal->scope );
	}

	public function test_scope_defaults_to_the_active_asset(): void {
		$signal = new Signal( SignalKind::DigitalSourceType, 'x', Container::Xmp, Confidence::High );

		$this->assertSame( Scope::Active, $signal->scope );
	}

	public function test_value_is_truncated_to_its_maximum(): void {
		$signal = new Signal( SignalKind::DigitalSourceType, str_repeat( 'a', Signal::MAX_VALUE_LENGTH + 50 ), Container::Xmp, Confidence::High );

		$this->assertSame( Signal::MAX_VALUE_LENGTH, strlen( $signal->value ) );
	}

	public function test_truncation_never_splits_a_multibyte_character(): void {
		$signal = new Signal( SignalKind::KnownGenerator, str_repeat( 'é', Signal::MAX_VALUE_LENGTH ), Container::Exif, Confidence::Low );

		$this->assertLessThanOrEqual( Signal::MAX_VALUE_LENGTH, strlen( $signal->value ) );
		$this->assertMatchesRegularExpression( '//u', $signal->value );
	}

	public function test_is_immutable(): void {
		$signal = new Signal( SignalKind::KnownGenerator, 'x', Container::Exif, Confidence::Low );

		$this->expectException( \Error::class );
		$signal->value = 'y'; // @phpstan-ignore property.readOnlyAssignOutOfClass (asserting the runtime guard)
	}
}
