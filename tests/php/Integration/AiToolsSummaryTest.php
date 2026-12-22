<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use WP_UnitTestCase;

/**
 * The ten AI tools found most often, on Media > AI analysis (#56, ADR 0017).
 */
final class AiToolsSummaryTest extends WP_UnitTestCase {

	use UploadsImages;

	public function tear_down(): void {
		$this->remove_uploads();
		parent::tear_down();
	}

	public function test_counts_images_once_per_tool_and_only_tools_of_the_lists(): void {
		$system = 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" Iptc4xmpExt:AISystemUsed="DALL·E"';
		$this->image( 'DALL-E 3' );
		$this->image( 'Adobe Photoshop 26.0', F::jpeg_xmp( F::xmp_packet( $system, '' ) ) );
		$this->image( 'Midjourney v6', F::segment( 0xFE, 'Midjourney, then DALL-E and DALL·E' ) );
		$this->image( 'GIMP 2.10', F::segment( 0xFE, 'AI generated' ) );

		$html = $this->tools_html();

		$this->assertSame(
			array(
				'DALL-E'     => '3',
				'Midjourney' => '1',
			),
			self::rows( $html )
		);
		$this->assertStringContainsString( '<h2>AI tools mentioned in the metadata</h2>', $html );
		$this->assertStringContainsString( 'A name does not prove that the tool was used', $html );
		$this->assertStringNotContainsString( '<a ', $html, 'There is no filter by tool, and nothing to analyse again.' );
	}

	public function test_earlier_rules_analyses_are_to_analyse_again_and_kept_results_still_count(): void {
		$this->image( 'Midjourney' );

		// As 1.0 stored them: with the Signals and without the tools. A Rewritten file's result cannot be redone (ADR 0011).
		$earlier   = $this->image( 'Midjourney' );
		$rewritten = $this->image( 'Azure OpenAI DALL·E 3' );
		foreach ( array( $earlier, $rewritten ) as $id ) {
			update_post_meta( $id, AnalysisCodec::RULES_VERSION, '1.0' );
			delete_post_meta( $id, AnalysisCodec::AI_TOOLS );
		}
		update_post_meta( $rewritten, AnalysisCodec::REWRITTEN, '1' );

		// As rules after the first ones with the tools would leave them.
		update_post_meta( $this->image( 'Midjourney' ), AnalysisCodec::RULES_VERSION, '1.0' );

		$html = $this->tools_html();

		$this->assertSame(
			array(
				'DALL-E'     => '1',
				'Midjourney' => '1',
			),
			self::rows( $html )
		);
		$this->assertMatchesRegularExpression( '#<a href="[^"]*aimi_provenance=earlier_rules">To analyse again</a>: 2\. #', $html );
	}

	public function test_lists_the_ten_most_frequent_and_says_so_when_there_are_none(): void {
		$id = $this->image( 'GIMP 2.10' );
		$this->assertStringContainsString( 'No AI tool name was found in the images analysed with the current detection rules.', $this->tools_html() );

		$tools = array_map( static fn( int $i ): string => 'Tool ' . $i, range( 10, 20 ) );
		update_post_meta( $id, AnalysisCodec::AI_TOOLS, wp_slash( (string) wp_json_encode( $tools ) ) );
		update_post_meta( $this->image( null ), AnalysisCodec::AI_TOOLS, '["Tool 20","<b>"]' );

		$html = $this->tools_html();
		$this->assertSame( array( 'Tool 20', '&lt;b&gt;', 'Tool 10', 'Tool 11', 'Tool 12', 'Tool 13', 'Tool 14', 'Tool 15', 'Tool 16', 'Tool 17' ), array_keys( self::rows( $html ) ) );
	}

	/**
	 * Uploads a JPEG with an EXIF Software and other segments.
	 *
	 * @param string|null $software EXIF Software.
	 * @param string      ...$more  Segments after it.
	 * @return positive-int
	 */
	private function image( ?string $software, string ...$more ): int {
		$frame = F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" );

		return max( 1, $this->upload( 'image.jpg', F::jpeg( F::jpeg_exif( F::tiff( $software ) ), ...array( ...array_values( $more ), $frame ) ) ) );
	}

	/**
	 * The page's section on AI tools: the last one of the summary.
	 */
	private function tools_html(): string {
		$repository = new AnalysisRepository();
		$html       = ( new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ) )->summary();

		return (string) strstr( $html, '<h2>AI tools' );
	}

	/**
	 * The rows of the section's table.
	 *
	 * @param string $html Section.
	 * @return array<string, string> Images by tool, in order.
	 */
	private static function rows( string $html ): array {
		preg_match_all( '#<th scope="row">([^<]*)</th><td>([^<]*)</td>#', $html, $rows );

		return array_combine( $rows[1], $rows[2] );
	}
}
