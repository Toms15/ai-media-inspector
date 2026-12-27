<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Admin\AnalysisPanel;
use Imprinta\Admin\MediaList;
use Imprinta\Admin\ScanPage;
use Imprinta\Analysis\Analyzer;
use Imprinta\Detection\PhpDetector;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\ProvenanceFilter;
use Imprinta\Domain\ScanScope;
use Imprinta\Scan\LibraryScanner;
use Imprinta\Storage\AnalysisCodec;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\ProvenanceQuery;
use Imprinta\Tests\Fixtures\C2paFixtures as C;
use Imprinta\Tests\Fixtures\FixtureFactory as F;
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
		unset( $GLOBALS['pagenow'], $_GET[ MediaList::FILTER ], $_GET[ MediaList::PROVENANCE_FILTER ], $_REQUEST['query'] );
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
		$this->assertStringContainsString( '<label for="imprinta-provenance-filter" class="screen-reader-text">Filter by provenance metadata</label>', $html );
		$this->assertStringContainsString( '<option value="c2pa_online" selected=\'selected\'>C2PA online only</option>', $html );
		$this->assertStringContainsString( '<option value="earlier_rules">To analyse again</option>', $html );
	}

	public function test_the_grid_view_keeps_the_same_images_as_the_list_view(): void {
		$this->library();
		( new AnalysisRepository() )->save_manual_choice( $this->ids['capture'], ManualChoice::Generated, 1 );

		foreach ( array(
			array( 'imprinta_status' => 'generated' ),
			array( 'imprinta_provenance' => 'iptc' ),
			array(
				'imprinta_status'     => 'generated',
				'imprinta_provenance' => 'iptc',
			),
		) as $filters ) {
			$listed = $this->listed( $filters['imprinta_provenance'] ?? '', $filters['imprinta_status'] ?? '' );
			$this->assertNotEmpty( $listed );
			$this->assertLessThan( count( $this->ids ), count( $listed ) );
			$this->assertSame( $listed, $this->in_grid( $filters ) );
		}

		$both = array(
			'imprinta_status'     => 'generated',
			'imprinta_provenance' => 'iptc',
		);
		$this->assertSame(
			$this->ids_of( 'capture' ),
			$this->in_grid(
				$both,
				array(
					'post__in'       => $this->ids_of( 'capture', 'ai', 'plain' ),
					'post_mime_type' => 'image',
					'year'           => (int) get_the_date( 'Y', $this->ids['capture'] ),
					'monthnum'       => (int) get_the_date( 'n', $this->ids['capture'] ),
					's'              => get_the_title( $this->ids['capture'] ),
				)
			),
			"With core's type, date and search: the filters leave out plain, the search leaves out ai."
		);
		$this->assertSame(
			$this->ids_of( 'capture' ),
			$this->in_grid(
				$both,
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- A condition another plugin may add.
					'meta_query' => array(
						array(
							'key'   => AnalysisRepository::MANUAL_CHOICE,
							'value' => 'generated',
						),
					),
				)
			),
			'With a meta query already there.'
		);
	}

	public function test_a_grid_request_ignores_unknown_values_and_one_without_filters_is_unchanged(): void {
		$this->library();

		foreach ( array(
			'no filter, as from the media modal' => array(),
			'unknown'                            => array(
				'imprinta_status'     => 'bogus',
				'imprinta_provenance' => "iptc' OR 1=1 -- ",
			),
			'not strings'                        => array(
				'imprinta_status'     => array( 'generated' ),
				'imprinta_provenance' => array( 'x' => 'iptc' ),
			),
		) as $name => $filters ) {
			$_REQUEST['query'] = wp_slash( $filters );
			$args              = array( 'post_type' => 'attachment' );
			$this->assertSame( $args, apply_filters( 'ajax_query_attachments_args', $args ), $name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
			$this->assertCount( count( $this->ids ), $this->in_grid( $filters ), $name );
		}

		$_REQUEST['query'] = 'generated';
		$this->assertSame( $args, apply_filters( 'ajax_query_attachments_args', $args ), 'Not an array.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Same.
	}

	public function test_only_the_media_library_gets_the_grid_filters_with_the_options_of_the_list_view(): void {
		set_current_screen( 'post' );
		$GLOBALS['pagenow'] = 'post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the editor.
		$this->assertSame( array( 'x' => 1 ), apply_filters( 'media_view_settings', array( 'x' => 1 ) ), 'The media modal of the editor.' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		set_current_screen( 'upload' );
		$GLOBALS['pagenow'] = 'upload.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the Media Library.
		$settings           = apply_filters( 'media_view_settings', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		ob_start();
		do_action( 'restrict_manage_posts', 'attachment', 'bar' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, as the media list fires it.
		$list = (string) ob_get_clean();

		$grid = '';
		foreach ( $settings['imprintaFilters'] as $filter ) {
			$grid .= $filter['label'] . $filter['all'] . implode( '', array_column( $filter['options'], 'label' ) );
		}
		$this->assertStringStartsWith( 'Filter by AI analysisAll AI analysis statuses', $grid );
		$this->assertSame( html_entity_decode( wp_strip_all_tags( $list ), ENT_QUOTES ), $grid );
	}

	public function test_the_page_links_each_count_and_never_calls_the_metadata_a_declaration_of_ai(): void {
		$this->library();
		update_post_meta( $this->ids['plain'], AnalysisCodec::RULES_VERSION, '1.0' );

		$repository = new AnalysisRepository();
		$html       = ( new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ) )->summary();

		$link = '#<a href="[^"]*upload\.php\?mode=list&\#038;post_mime_type=image&\#038;imprinta_provenance=';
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

	public function test_the_csv_report_tells_the_provenance_of_each_image(): void {
		$this->library();
		update_post_meta( $this->ids['plain'], AnalysisCodec::AI_TOOLS, '["DALL-E","Midjourney"]' );
		update_post_meta( $this->ids['capture'], AnalysisCodec::SKIPPED_TEXT, '[{"container":"xmp","field":"Description"}]' );
		update_post_meta( $this->ids['manifest'], AnalysisCodec::C2PA_READABLE, '0' );
		$source  = 'Digital Source Type · XMP · This file';
		$unknown = array( 'Not known', 'Not known', 'Not known', 'Not known', '', '', PhpDetector::RULES_VERSION );

		$rows = $this->report();
		$c2pa = 'Present (provenance information, not a sign of AI by itself)';
		$this->assertSame( array( 'Present', $c2pa, 'Not verified', 'None found', 'Digital Source Type · C2PA manifest · This file', 'High', PhpDetector::RULES_VERSION ), $rows['both'] );
		$this->assertSame( array( 'Present', 'None found', 'No signature', 'Not known', '', '', PhpDetector::RULES_VERSION ), $rows['capture'], 'Present without declaring AI; a skipped text could name a tool.' );
		$this->assertSame( array( 'None found', 'Present, not readable', 'Not verified', 'Not known' ), array_slice( $rows['manifest'], 0, 4 ), 'The manifest could name a tool.' );
		$this->assertSame( array( 'Present', 'None found', 'No signature', 'None found', $source, 'High', PhpDetector::RULES_VERSION ), $rows['ai'] );
		$this->assertSame( array( 'None found', 'Reference to a remote manifest, not retrieved or verified', 'Not verified', 'None found', '', '', PhpDetector::RULES_VERSION ), $rows['online'] );
		$this->assertSame( array( 'None found', 'None found', 'No signature', 'DALL-E, Midjourney', '', '', PhpDetector::RULES_VERSION ), $rows['plain'] );
		$this->assertSame( array_fill( 0, 7, '' ), $rows['never'] );
		$this->assertSame( $unknown, $rows['partial'], 'Not read in full, so nothing is called absent.' );
	}

	public function test_the_csv_report_says_to_analyse_again_only_for_earlier_rules(): void {
		$this->library();
		$generator = $this->upload( 'generator.jpg', F::jpeg( F::jpeg_exif( F::tiff( 'DALL·E 3' ) ) ) );
		foreach ( array( $this->ids['ai'], $this->ids['plain'], $this->ids['capture'], $generator ) as $id ) {
			update_post_meta( $id, AnalysisCodec::RULES_VERSION, '1.0' );
			delete_post_meta( max( 1, $id ), AnalysisCodec::IPTC_PRESENT );
			delete_post_meta( max( 1, $id ), AnalysisCodec::AI_TOOLS );
		}
		delete_post_meta( max( 1, $this->ids['plain'] ), AnalysisCodec::RULES_VERSION );
		update_post_meta( $generator, AnalysisCodec::REWRITTEN, '1' );
		update_post_meta( $this->ids['capture'], AnalysisCodec::REWRITTEN, '1' );

		$rows = $this->report();
		$this->assertSame( array( 'To analyse again', 'None found', 'No signature', 'To analyse again', 'Digital Source Type · XMP · This file', 'High', '1.0' ), $rows['ai'] );
		$this->assertSame( array( 'To analyse again', 'None found', 'No signature', 'To analyse again', '', '', 'Unknown' ), $rows['plain'] );
		$this->assertSame( array( 'None found', 'None found', 'No signature', 'DALL-E', 'Known generator name · EXIF · This file', 'Low', '1.0' ), $rows['generator'], 'A kept result cannot be redone: its Signals tell.' );
		$this->assertSame( array( 'Present', 'None found', 'No signature', 'Not known', '', '', '1.0' ), $rows['capture'], 'Earlier rules did not look for every tool name.' );
	}

	public function test_the_csv_report_never_holds_text_of_the_file(): void {
		$xmp                 = ' xmlns:dcterms="http://purl.org/dc/terms/" dcterms:provenance="https://secret.example/manifest"'
			. ' xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" Iptc4xmpExt:AIPromptInformation="secret prompt" Iptc4xmpExt:AISystemUsed="Midjourney secret system"';
		$this->ids['prompt'] = $this->upload( 'prompt.png', F::png( F::text( 'parameters', "secret cat\nSteps: 20, Seed: 1" ) ) );
		$this->ids['fields'] = $this->upload( 'fields.jpg', F::jpeg( F::jpeg_exif( F::tiff( 'Camera' ) ), F::jpeg_xmp( F::xmp_packet( $xmp, '' ) ) ) );
		$this->ids['tool']   = $this->upload( 'tool.jpg', F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney by secret user' ) ), F::segment( 0xFE, 'secret comment, AI generated' ) ) );

		$csv  = '';
		$rows = $this->report( $csv );
		$this->assertStringNotContainsStringIgnoringCase( 'secret', $csv );
		$this->assertSame( 'Generation parameters · PNG text chunk · This file', $rows['prompt'][4] );
		$this->assertSame( array( 'Midjourney', 'IPTC AI field · XMP · This file' ), array( $rows['fields'][3], $rows['fields'][4] ) );
		$this->assertSame( array( 'Midjourney', 'Known generator name · EXIF · This file' ), array( $rows['tool'][3], $rows['tool'][4] ) );
	}

	public function test_a_skipped_digital_source_type_is_not_known_and_not_neither(): void {
		$damaged = static fn( string $keyword ): string => substr( F::text( $keyword, self::AI ), 0, -4 ) . "\x00\x00\x00\x00"; // A wrong CRC.
		$source  = 'Iptc4xmpExt:DigitalSourceType';
		foreach ( array(
			'skipped' => F::png( $damaged( $source ) ),
			'credit'  => F::png( $damaged( 'photoshop:Credit' ) ),
			'read'    => F::png( $damaged( $source ), F::text( $source, self::CAPTURE ) ),
			'packet'  => F::png( substr( F::itxt( 'XML:com.adobe.xmp', F::xmp( 'trainedAlgorithmicMedia' ), false ), 0, -4 ) . "\x00\x00\x00\x00" ),
			'profile' => F::png( substr( F::raw_profile( 'xmp', F::xmp( 'trainedAlgorithmicMedia' ) ), 0, -4 ) . "\x00\x00\x00\x00" ),
		) as $name => $bytes ) {
			$this->ids[ $name ] = $this->upload( $name . '.png', $bytes );
		}

		$this->assertListed( array( 'credit' ), ProvenanceFilter::Neither );
		$this->assertListed( array( 'read' ), ProvenanceFilter::IptcOnly );
		$this->assertListed( array(), ProvenanceFilter::C2paOnly );
		$this->assertListed( array(), ProvenanceFilter::IptcAndC2pa );

		$rows  = $this->report();
		$panel = new AnalysisPanel( new AnalysisRepository() );
		foreach ( array(
			'skipped' => array( 'Not known', 'Not known' ),
			'credit'  => array( 'None found', 'None found' ),
			'read'    => array( 'Present', 'Present, does not declare AI' ),
			'packet'  => array( 'Not known', 'Not known' ),
			'profile' => array( 'Not known', 'Not known' ),
		) as $name => [ $cell, $row ] ) {
			$this->assertSame( array( $cell, 'None found' ), array_slice( $rows[ $name ], 0, 2 ), $name );
			$this->assertStringContainsString( "<dt>IPTC (Digital Source Type)</dt><dd>{$row}</dd><dt>C2PA</dt><dd>None found</dd>", $panel->summary( $this->ids[ $name ] ), $name );
		}
	}

	/**
	 * The columns the CSV report adds after the first eight, by the name of
	 * the uploaded file.
	 *
	 * @param string $csv Receives the whole report.
	 * @return array<string, list<string>>
	 */
	private function report( string &$csv = '' ): array {
		$repository = new AnalysisRepository();
		$out        = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$this->assertIsResource( $out );
		( new ScanPage( LibraryScanner::create( Analyzer::create(), $repository ), $repository ) )->report( $out );
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the stream above.

		$rows = array();
		foreach ( array_slice( explode( "\r\n", trim( $csv ) ), 1 ) as $line ) {
			$cells = array_map( 'strval', str_getcsv( $line, ',', '"', '' ) );
			$rows[ pathinfo( $cells[1], PATHINFO_FILENAME ) ] = array_slice( $cells, 8 );
		}

		return $rows;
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

	/**
	 * IDs a `query-attachments` request with $filters answers, in ID order.
	 *
	 * @param array<string, mixed> $filters Filters of the request.
	 * @param array<string, mixed> $args    More query arguments.
	 * @return list<int>
	 */
	private function in_grid( array $filters, array $args = array() ): array {
		set_current_screen( 'upload' );
		$GLOBALS['pagenow'] = 'admin-ajax.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the grid's request.
		$_REQUEST['query']  = wp_slash( $filters );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$query = apply_filters(
			'ajax_query_attachments_args', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, as wp_ajax_query_attachments() fires it.
			$args + array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit,private',
				'posts_per_page' => 80,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
		$found = ( new WP_Query() )->query( $query );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		return array_values( array_filter( $found, 'is_int' ) );
	}
}
