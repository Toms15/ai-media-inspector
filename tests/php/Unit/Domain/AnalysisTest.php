<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Analysis value object.
 */
final class AnalysisTest extends TestCase {

	/**
	 * Each case: status, error, whether only a processed version was read, expected answer.
	 *
	 * @return array<string, array{Status, string|null, bool, bool}>
	 */
	public static function reads(): array {
		return array(
			'clean file'  => array( Status::NoMarker, null, false, true ),
			'unsupported' => array( Status::Unsupported, null, false, false ),
			'error'       => array( Status::Error, 'The file is empty.', false, false ),
			'partial'     => array( Status::Review, 'Partial read: damaged.', false, false ),
			'provisional' => array( Status::NoMarker, null, true, false ),
		);
	}

	/**
	 * What was not found can be called absent only in a file read in full.
	 *
	 * @dataProvider reads
	 *
	 * @param Status      $status         Detected status.
	 * @param string|null $error          Error.
	 * @param bool        $processed_only Whether only a processed version was read.
	 * @param bool        $full           Expected answer.
	 */
	public function test_read_in_full( Status $status, ?string $error, bool $processed_only, bool $full ): void {
		$result = new DetectionResult( $status, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '1.0.0', $error );

		$this->assertSame( $full, ( new Analysis( $result, null, null, new DateTimeImmutable(), $processed_only ) )->read_in_full() );
	}
}
