<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit;

use AiMediaInspector\Domain\IptcOrigin;
use PHPUnit\Framework\TestCase;

/**
 * Digital Source Type mappings for user-declared origins.
 */
final class IptcOriginTest extends TestCase {

	public function test_only_origins_with_an_exact_iptc_digital_source_type_return_a_uri(): void {
		$this->assertSame(
			'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia',
			IptcOrigin::Generated->digital_source_type()
		);
		$this->assertSame(
			'http://cv.iptc.org/newscodes/digitalsourcetype/compositeWithTrainedAlgorithmicMedia',
			IptcOrigin::Edited->digital_source_type()
		);
		$this->assertNull( IptcOrigin::NoAi->digital_source_type() );
		$this->assertNull( IptcOrigin::Unknown->digital_source_type() );
	}
}
