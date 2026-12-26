<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\ErrorText;
use AiMediaInspector\Admin\HowItWorksPage;
use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Analysis\DetectorFactory;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisRepository;
use WP_UnitTestCase;

/**
 * The plugin loads inside WordPress and registers its hooks.
 */
final class PluginTest extends WP_UnitTestCase {

	public function test_plugin_has_loaded(): void {
		$this->assertSame( 1, did_action( 'aimi_loaded' ) );
	}

	public function test_a_language_pack_translates_the_plugin(): void {
		[ $generated, $no_marker ] = $this->in_italian(
			static fn(): array => array( __( 'Generated with AI', 'ai-media-inspector' ), __( 'No marker found', 'ai-media-inspector' ) )
		);

		$this->assertSame( 'Generata con IA', $generated );
		$this->assertSame( 'Nessun marcatore trovato', $no_marker );
	}

	/**
	 * Standard names, and values that are the same in Italian. Anything else
	 * that reads the same in both languages is a text left untranslated.
	 */
	private const SAME_IN_ITALIAN = array( 'AVIF', 'C2PA: no', 'DALL-E', 'Digital Source Type', 'HEIC/HEIF', 'IPTC: no', 'JPEG', 'PNG', 'Report', 'WebP' );

	public function test_the_scan_and_how_it_works_tabs_have_no_text_left_in_english(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$repository = new AnalysisRepository();
		$scan       = new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository );
		$render     = static function () use ( $scan ): array {
			ob_start();
			$scan->render();
			( new HowItWorksPage() )->render();
			preg_match_all( '/>([^<]*\p{L}[^<]*)</u', (string) ob_get_clean(), $texts );

			return array_unique( array_map( 'trim', $texts[1] ) );
		};

		$english = $render();
		$italian = $this->in_italian( $render );

		$this->assertGreaterThan( 100, count( $english ) );
		$this->assertSame( array(), array_values( array_diff( array_intersect( $english, $italian ), self::SAME_IN_ITALIAN ) ) );
	}

	public function test_every_error_of_the_corpus_is_shown_in_italian(): void {
		$errors = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/corpus/*/*.json' ) as $path ) {
			$case = wp_json_file_decode( (string) $path, array( 'associative' => true ) );
			if ( null !== $case['error'] ) {
				$errors[] = DetectorFactory::php_detector()->detect( dirname( (string) $path ) . '/' . $case['file'] )->error;
			}
		}
		$errors = array_unique( array_filter( $errors ) );
		$this->assertNotEmpty( $errors );

		$shown = $this->in_italian( static fn(): array => array_map( array( ErrorText::class, 'of' ), $errors ) );

		foreach ( $errors as $key => $error ) {
			$this->assertStringNotContainsString( str_replace( PhpDetector::PARTIAL_READ, '', $error ), $shown[ $key ] );
			$this->assertStringNotContainsString( PhpDetector::PARTIAL_READ, $shown[ $key ] );
		}
	}

	/**
	 * What $callback returns with the site in Italian and the repository's
	 * translation installed as a language pack, which WordPress loads by itself.
	 *
	 * @param callable $callback Callback returning texts.
	 * @return array<string>
	 */
	private function in_italian( callable $callback ): array {
		$packs  = WP_LANG_DIR . '/plugins/';
		$pack   = $packs . 'ai-media-inspector-it_IT.mo';
		$locale = static fn(): string => 'it_IT';
		$this->assertFileDoesNotExist( $pack );
		wp_mkdir_p( $packs );
		$this->assertTrue( copy( dirname( __DIR__, 3 ) . '/languages/ai-media-inspector-it_IT.mo', $pack ) );
		wp_cache_delete( md5( $packs ), 'translation_files' );
		add_filter( 'locale', $locale );
		unload_textdomain( 'ai-media-inspector', true );

		try {
			return $callback();
		} finally {
			remove_filter( 'locale', $locale );
			unload_textdomain( 'ai-media-inspector', true );
			wp_delete_file( $pack );
			wp_cache_delete( md5( $packs ), 'translation_files' );
		}
	}
}
