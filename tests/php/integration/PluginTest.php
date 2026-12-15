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

	public function test_runs_on_a_network_when_requested(): void {
		$this->assertSame( (bool) getenv( 'WP_MULTISITE' ), is_multisite() );
	}
}
