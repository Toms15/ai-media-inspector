<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\FileFingerprint;
use AiMediaInspector\Domain\StaleAnalysis;
use PHPUnit\Framework\TestCase;

/**
 * Decisions 2 and 3 in #1: an Analysis is stale only when its file changed,
 * judged on size and mtime. It takes no detector version, by design.
 */
final class StaleAnalysisTest extends TestCase {

	/**
	 * Each case: current size, current mtime, expected staleness.
	 *
	 * @return array<string, array{int, int, bool}>
	 */
	public static function stats(): array {
		return array(
			'unchanged'     => array( 2048, 1765800000, false ),
			'size changed'  => array( 4096, 1765800000, true ),
			'mtime changed' => array( 2048, 1765800001, true ),
			'both changed'  => array( 10, 1, true ),
		);
	}

	/**
	 * Size and mtime decide; the stored hash is not needed for the check.
	 *
	 * @dataProvider stats
	 *
	 * @param int  $size  Current size.
	 * @param int  $mtime Current mtime.
	 * @param bool $stale Expected result.
	 */
	public function test_stale_only_when_size_or_mtime_changed( int $size, int $mtime, bool $stale ): void {
		$stored = new FileFingerprint( 2048, 1765800000, str_repeat( 'a', 64 ) );

		$this->assertSame( $stale, StaleAnalysis::is_stale( $stored, $size, $mtime ) );
	}
}
