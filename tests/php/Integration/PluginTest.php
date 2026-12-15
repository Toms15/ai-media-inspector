<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use WP_UnitTestCase;

/**
 * The plugin loads inside WordPress and registers its hooks.
 */
final class PluginTest extends WP_UnitTestCase {

	public function test_plugin_has_loaded(): void {
		$this->assertSame( 1, did_action( 'aimi_loaded' ) );
	}
}
