<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\IptcOrigin;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\WriteMode;
use AiMediaInspector\Domain\WriteRecord;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The origins Marker writing offers and the Write record (ADR 0018).
 */
final class WriteRecordTest extends TestCase {

	public function test_only_generated_and_edited_are_written_and_only_when_the_file_says_neither(): void {
		$this->assertSame( array( 'generated', 'edited' ), array_column( IptcOrigin::cases(), 'value' ) );
		$this->assertSame( 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia', IptcOrigin::Generated->uri() );
		$this->assertSame( 'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia', IptcOrigin::Edited->uri() );

		$offered = array_filter( Status::cases(), array( IptcOrigin::class, 'offered_for' ) );
		$this->assertNotContains( Status::Generated, $offered );
		$this->assertNotContains( Status::Edited, $offered );
		$this->assertContains( Status::Review, $offered );
		$this->assertContains( Status::NoMarker, $offered );

		$this->assertSame( IptcOrigin::Edited, IptcOrigin::preselected( ManualChoice::Edited ) );
		$this->assertNull( IptcOrigin::preselected( ManualChoice::NotAi ) );
		$this->assertNull( IptcOrigin::preselected( ManualChoice::Auto ) );
	}

	public function test_a_record_reads_back_the_same_and_a_damaged_one_is_none(): void {
		$record = new WriteRecord( IptcOrigin::Edited, WriteMode::Copy, 7, new DateTimeImmutable( '2026-12-21T10:00:00+00:00' ), '  Firefly  ', true );
		$this->assertSame( 'Firefly', $record->ai_system );
		$stored = (string) json_encode( $record->to_array() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- No WordPress in the unit suite.
		$this->assertEquals( $record, WriteRecord::from_array( json_decode( $stored, true ) ) );

		$this->assertNull( WriteRecord::from_array( 'x' ) );
		$this->assertNull( WriteRecord::from_array( array( 'origin' => 'not_ai' ) + $record->to_array() ) );
		$this->assertNull( WriteRecord::from_array( array( 'by' => '7' ) + $record->to_array() ) );
	}

	public function test_the_label_names_the_system_only_with_a_name_within_the_label_budget(): void {
		$now = new DateTimeImmutable();
		$this->assertFalse( ( new WriteRecord( IptcOrigin::Generated, WriteMode::Original, 1, $now, ' ', true ) )->names_system );
		$long = new WriteRecord( IptcOrigin::Generated, WriteMode::Original, 1, $now, str_repeat( 'é', 150 ), true );
		$this->assertSame( WriteRecord::MAX_AI_SYSTEM_BYTES, strlen( (string) $long->ai_system ) );
	}
}
