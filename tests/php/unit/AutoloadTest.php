<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit;

use AiMediaInspector\Plugin;
use PHPUnit\Framework\TestCase;

/**
 * Placeholder for the unit suite until phase 1 adds the domain model.
 */
final class AutoloadTest extends TestCase {

	public function test_plugin_class_is_autoloaded_from_src(): void {
		$this->assertTrue( class_exists( Plugin::class ) );
	}
}
