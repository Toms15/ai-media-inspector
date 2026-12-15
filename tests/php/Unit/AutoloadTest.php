<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit;

use AiMediaInspector\Plugin;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the unit suite non-empty; delete it when phase 1 (#4) adds real unit tests.
 * Composer's autoloader loads the class here; src/autoload.php is exercised by
 * the wp-env site (smoke test) and Plugin Check, which run without vendor/.
 */
final class AutoloadTest extends TestCase {

	public function test_plugin_class_is_autoloaded_from_src(): void {
		$this->assertTrue( class_exists( Plugin::class ) );
	}
}
