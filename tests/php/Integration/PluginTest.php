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

	public function test_the_italian_translation_ships_with_the_plugin(): void {
		$locale = static fn(): string => 'it_IT';
		add_filter( 'locale', $locale );
		unload_textdomain( 'ai-media-inspector' );

		$generated = __( 'Generated with AI', 'ai-media-inspector' );
		$no_marker = __( 'No marker found', 'ai-media-inspector' );

		remove_filter( 'locale', $locale );
		unload_textdomain( 'ai-media-inspector' );

		$this->assertSame( 'Generata con IA', $generated );
		$this->assertSame( 'Nessun marcatore trovato', $no_marker );
	}
}
