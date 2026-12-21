<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\MediaList;
use AiMediaInspector\Admin\ScanPage;
use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\ProvenanceFilter;
use AiMediaInspector\Domain\ScanScope;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\ProvenanceQuery;
use AiMediaInspector\Tests\Fixtures\C2paFixtures as C;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use WP_Query;
use WP_UnitTestCase;

/**
 * Images counted and filtered by Provenance combination (#54, ADR 0017).
 */
final class ProvenanceTest extends WP_UnitTestCase {

	use UploadsImages;

	private const CAPTURE = 'http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture';
	private const AI      = 'http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia';

	/**
	 * Uploaded images by name.
	 *
	 * @var array<string, int>
	 */
	private array $ids = array();

	public function tear_down(): void {
		$this->remove_uploads();
		unset( $GLOBALS['pagenow'], $_GET[ MediaList::FILTER ], $_GET[ MediaList::PROVENANCE_FILTER ] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_each_image_is_in_one_combination_and_online_only_is_a_subset(): void {
		$this->library();

		$this->assertListed( array( 'both', 'both_online' ), ProvenanceFilter::IptcAndC2pa );
		$this->assertListed( array( 'capture', 'ai' ), ProvenanceFilter::IptcOnly, 'Any Digital Source Type in XMP counts, digitalCapture included.' );
		$this->assertListed( array( 'manifest', 'online' ), ProvenanceFilter::C2paOnly, 'A Digital Source Type only inside a manifest is C2PA, not IPTC.' );
		$this->assertListed( array( 'plain' ), ProvenanceFilter::Neither, 'Never an image not analysed, damaged, partly read, not supported or read only in a processed version.' );
		$this->assertListed( array( 'both_online', 'online' ), ProvenanceFilter::C2paOnline );
		$this->assertListed( array(), ProvenanceFilter::EarlierRules );
	}

	public function test_earlier_rules_analyses_are_to_analyse_again_and_in_no_combination(): void {
		$this->library();
		update_post_meta( $this->ids['plain'], AnalysisCodec::RULES_VERSION, '1.0' );
		update_post_meta( $this->ids['capture'], AnalysisCodec::RULES_VERSION, '1.0' );
		delete_post_meta( max( 1, $this->ids['online'] ), AnalysisCodec::RULES_VERSION );
		update_post_meta( $this->ids['manifest'], AnalysisCodec::RULES_VERSION, PhpDetector::RULES_VERSION . '0' );
		delete_post_meta( max( 1, $this->ids['manifest'] ), AnalysisCodec::IPTC_PRESENT );

		// Rewritten files keep a result that cannot be redone (ADR 0011), here as 1.0 stored it: without the presence.
		foreach ( array( 'ai', 'both' ) as $name ) {
			update_post_meta( $this->ids[ $name ], AnalysisCodec::RULES_VERSION, '1.0' );
			update_post_meta( $this->ids[ $name ], AnalysisCodec::REWRITTEN, '1' );
			delete_post_meta( max( 1, $this->ids[ $name ] ), AnalysisCodec::IPTC_PRESENT );
		}

		$this->assertListed( array( 'plain', 'capture', 'online' ), ProvenanceFilter::EarlierRules );
		$this->assertListed( array(), ProvenanceFilter::Neither );
		$this->assertListed( array( 'ai' ), ProvenanceFilter::IptcOnly );
		$this->assertListed( array( 'both', 'both_online' ), ProvenanceFilter::IptcAndC2pa );
		$this->assertListed( array( 'manifest' ), ProvenanceFilter::C2paOnly, 'Newer rules are not earlier ones.' );
		$this->assertListed( array( 'both_online' ), ProvenanceFilter::C2paOnline );
		$this->assertSame(
			LibraryScanner::create( Analyzer::create(), new AnalysisRepository() )->count( ScanScope::EarlierRules ),
			( new ProvenanceQuery( new AnalysisRepository() ) )->counts()['earlier_rules'],
			'The same images as the scan scope.'
		);
	}

	public function test_the_list_view_combines_the_provenance_and_status_filters(): void {
		$this->library();
		( new AnalysisRepository() )->save_manual_choice( $this->ids['capture'], ManualChoice::Generated, 1 );
		( new AnalysisRepository() )->save_manual_choice( $this->ids['plain'], ManualChoice::Generated, 1 );

		$this->assertSame( $this->ids_of( 'capture', 'ai' ), $this->listed( 'iptc', 'generated' ) );
		$this->assertSame( array(), $this->listed( 'iptc', 'no_marker' ) );
		$this->assertCount( count( $this->ids ), $this->listed( 'bogus' ), 'An unknown entry is ignored.' );

		$this->listed( 'c2pa_online' );
		$other = ( new WP_Query() )->query(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'nopaging'    => true, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging.nopaging_nopaging -- A few test images.
			)
		);
		$this->assertCount( count( $this->ids ), $other, 'Only the main query is filtered.' );

		ob_start();
		do_action( 'restrict_manage_posts', 'attachment', 'bar' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, as the media list fires it.
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<label for="aimi-provenance-filter" class="screen-reader-text">Filter by provenance metadata</label>', $html );
		$this->assertStringContainsString( '<option value="c2pa_online" selected=\'selected\'>C2PA online only</option>', $html );
		$this->assertStringContainsString( '<option value="earlier_rules">To analyse again</option>', $html );
	}

	public function test_the_page_links_each_count_and_never_calls_the_metadata_a_declaration_of_ai(): void {
		$this->library();
		update_post_meta( $this->ids['plain'], AnalysisCodec::RULES_VERSION, '1.0' );

		$repository = new AnalysisRepository();
		$html       = ( new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ) )->summary();

		$link = '#<a href="[^"]*upload\.php\?mode=list&\#038;post_mime_type=image&\#038;aimi_provenance=';
		foreach ( array(
			'iptc_c2pa">IPTC and C2PA</a></th><td>2</td>',
			'iptc">IPTC only</a></th><td>2</td>',
			'c2pa">C2PA only</a></th><td>2</td>',
			'neither">Neither IPTC nor C2PA</a></th><td>0</td>',
			'earlier_rules">To analyse again</a></th><td>1</td>',
			'c2pa_online">C2PA online only</a>: 2\. ',
		) as $row ) {
			$this->assertMatchesRegularExpression( $link . $row . '#', $html );
		}
		$this->assertStringContainsString( 'It says the metadata is there, not that it declares AI', $html );
		$this->assertStringContainsString( 'the counts show what was found before the change.', $html );
		$this->assertStringContainsString( '“Neither” does not mean an image is not AI.', $html );
	}

	/**
	 * Uploads one image per case.
	 */
	private function library(): void {
		// The EXIF comes first: core's exif_read_data() warns about any other APP1.
		$frame  = F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" );
		$online = ' xmlns:dcterms="http://purl.org/dc/terms/" dcterms:provenance="https://cai-manifests.adobe.com/manifests/1"';
		$source = static fn( string $code ): string => ' xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" Iptc4xmpExt:DigitalSourceType="' . $code . '"';
		$xmp    = static fn( string $attributes ): string => F::jpeg_exif( F::tiff( 'Camera' ) ) . F::jpeg_xmp( F::xmp_packet( $attributes, '' ) );
		$c2pa   = C::jpeg_segments( C::store_with( self::AI ) );

		foreach ( array(
			'both'        => F::jpeg( $xmp( $source( self::CAPTURE ) ), ...array( ...$c2pa, $frame ) ),
			'both_online' => F::jpeg( $xmp( $source( self::CAPTURE ) . $online ), $frame ),
			'capture'     => F::jpeg( $xmp( $source( self::CAPTURE ) ), $frame ),
			'ai'          => F::jpeg( $xmp( $source( self::AI ) ), $frame ),
			'manifest'    => F::jpeg( ...array( ...$c2pa, $frame ) ),
			'online'      => F::jpeg( $xmp( $online ), $frame ),
			'plain'       => null,
			'damaged'     => self::CORRUPT,
			'never'       => null,
			'unsupported' => null,
			'provisional' => null,
			'partial'     => null,
		) as $name => $bytes ) {
			$this->ids[ $name ] = $this->upload( $name . '.jpg', $bytes );
		}

		foreach ( AnalysisCodec::KEYS as $key ) {
			delete_post_meta( max( 1, $this->ids['never'] ), $key );
		}
		update_post_meta( $this->ids['unsupported'], AnalysisCodec::STATUS, 'unsupported' );
		( new AnalysisRepository() )->mark_processed_only( $this->ids['provisional'] );
		update_post_meta( $this->ids['partial'], AnalysisCodec::STATUS, 'review' );
		update_post_meta( $this->ids['partial'], AnalysisCodec::ERROR, 'Partial read: metadata over the limit.' );
	}

	/**
	 * Asserts that the list view shows exactly $names for $filter, and that
	 * the count agrees.
	 *
	 * @param string[]         $names   Names in library().
	 * @param ProvenanceFilter $filter  Filter.
	 * @param string           $message Assertion message.
	 */
	private function assertListed( array $names, ProvenanceFilter $filter, string $message = '' ): void {
		$this->assertSame( $this->ids_of( ...$names ), $this->listed( $filter->value ), $filter->value . '. ' . $message );
		$this->assertSame( count( $names ), ( new ProvenanceQuery( new AnalysisRepository() ) )->counts()[ $filter->value ], $filter->value );
	}

	/**
	 * IDs of the named images, ascending.
	 *
	 * @param string ...$names Names in library().
	 * @return list<int>
	 */
	private function ids_of( string ...$names ): array {
		$ids = array_map( fn( string $name ): int => $this->ids[ $name ], array_values( $names ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * What the Media Library list shows with the given filters, by ID.
	 *
	 * @param string $provenance Provenance filter.
	 * @param string $status     Status filter.
	 * @return list<int>
	 */
	private function listed( string $provenance, string $status = '' ): array {
		set_current_screen( 'upload' );
		$GLOBALS['pagenow']                   = 'upload.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the Media Library list.
		$_GET[ MediaList::PROVENANCE_FILTER ] = $provenance;
		$_GET[ MediaList::FILTER ]            = $status;
		$query                                = new WP_Query();
		$GLOBALS['wp_the_query']              = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Makes it the main query.

		$found = $query->query(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit,private',
				'nopaging'    => true, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging.nopaging_nopaging -- A few test images.
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'fields'      => 'ids',
			)
		);

		return array_values( array_map( 'intval', $found ) );
	}
}
