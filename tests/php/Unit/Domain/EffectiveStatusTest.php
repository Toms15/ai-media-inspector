<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\Status;
use PHPUnit\Framework\TestCase;

/**
 * Effective status: the Manual choice unless `auto`, else the Detected status.
 */
final class EffectiveStatusTest extends TestCase {

	/**
	 * Every Detected status.
	 *
	 * @return array<string, array{Status}>
	 */
	public static function detected(): array {
		$cases = array();
		foreach ( Status::cases() as $status ) {
			$cases[ $status->value ] = array( $status );
		}

		return $cases;
	}

	/**
	 * `auto` defers to the Detected status, whatever it is.
	 *
	 * @dataProvider detected
	 *
	 * @param Status $status Detected status.
	 */
	public function test_auto_defers_to_the_detected_status( Status $status ): void {
		$this->assertSame( $status->value, EffectiveStatus::of( ManualChoice::Auto, $status )->value );
	}

	/**
	 * A manual choice wins over any Detected status.
	 *
	 * @dataProvider detected
	 *
	 * @param Status $status Detected status.
	 */
	public function test_a_manual_choice_always_wins( Status $status ): void {
		$this->assertSame( EffectiveStatus::Generated, EffectiveStatus::of( ManualChoice::Generated, $status ) );
		$this->assertSame( EffectiveStatus::Edited, EffectiveStatus::of( ManualChoice::Edited, $status ) );
		$this->assertSame( EffectiveStatus::NotAi, EffectiveStatus::of( ManualChoice::NotAi, $status ) );
	}

	public function test_a_provisional_no_marker_is_never_a_final_no_marker(): void {
		$this->assertSame( EffectiveStatus::Provisional, EffectiveStatus::of( ManualChoice::Auto, Status::NoMarker, true ) );
		$this->assertSame( EffectiveStatus::Generated, EffectiveStatus::of( ManualChoice::Auto, Status::Generated, true ), 'A marker found in a processed copy stands.' );
		$this->assertSame( EffectiveStatus::NotAi, EffectiveStatus::of( ManualChoice::NotAi, Status::NoMarker, true ), 'A manual choice still wins.' );
	}

	public function test_only_a_manual_choice_can_say_not_ai(): void {
		$this->assertNull( Status::tryFrom( 'not_ai' ) );
		$this->assertSame( 'not_ai', ManualChoice::NotAi->value );
		$this->assertSame( array( 'auto', 'generated', 'edited', 'not_ai' ), array_column( ManualChoice::cases(), 'value' ) );
	}

	public function test_only_generated_and_edited_get_a_label(): void {
		$labelled = array_values( array_filter( EffectiveStatus::cases(), array( EffectiveStatus::class, 'is_labelled' ) ) );

		$this->assertSame( array( EffectiveStatus::Generated, EffectiveStatus::Edited ), $labelled, 'Never review, provisional, no_marker or not_ai.' );
	}
}
