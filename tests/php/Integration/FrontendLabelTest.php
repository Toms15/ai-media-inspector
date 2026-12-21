<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Admin\SettingsPage;
use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\IptcOrigin;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\WriteMode;
use AiMediaInspector\Domain\WriteRecord;
use AiMediaInspector\Frontend\ImageBlockLabel;
use AiMediaInspector\Frontend\Label;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;
use DateTimeImmutable;
use WP_UnitTestCase;

/**
 * The PHP API, the Label on core Image blocks and the per-site settings.
 */
final class FrontendLabelTest extends WP_UnitTestCase {

	private const LABEL = '<span class="aimi-label aimi-label--generated">Generated with AI</span>';

	/**
	 * The Label an Image block adds: page text with an id that describes the image.
	 */
	private const BLOCK_LABEL = '<span id="(aimi-label-\d+)" class="aimi-label aimi-label--generated">Generated with AI</span>';

	/**
	 * Captures the Label's id ahead of the image, so the image's
	 * aria-describedby can be matched against it as \1.
	 */
	private const LABEL_ID_AHEAD = '(?=.*' . self::BLOCK_LABEL . ')';

	/**
	 * Stored Analyses.
	 *
	 * @var AnalysisRepository
	 */
	private AnalysisRepository $repository;

	public function set_up(): void {
		parent::set_up();
		$this->repository = new AnalysisRepository();
		SettingsStore::register();
	}

	public function tear_down(): void {
		unregister_setting( SettingsStore::GROUP, SettingsStore::OPTION );
		wp_dequeue_style( Label::STYLE );
		wp_deregister_style( Label::STYLE );
		parent::tear_down();
	}

	public function test_only_an_effective_generated_or_edited_image_gets_a_label(): void {
		$generated   = $this->image( Status::Generated );
		$edited      = $this->image( Status::NoMarker, ManualChoice::Edited );
		$review      = $this->image( Status::Review );
		$provisional = $this->image( Status::NoMarker, ManualChoice::Auto, true );
		$not_ai      = $this->image( Status::Generated, ManualChoice::NotAi );
		$document    = self::factory()->attachment->create_object(
			array(
				'file'           => 'a.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$this->repository->save_manual_choice( $document, ManualChoice::Generated, 1 );

		$this->assertSame( 'generated', aimi_get_status( $generated ) );
		$this->assertSame( 'Generated with AI', aimi_get_label( $generated ) );
		$this->assertSame( self::LABEL, aimi_render_label( $generated ) );

		$this->assertSame( 'edited', aimi_get_status( $edited ), 'The Manual choice wins.' );
		$this->assertSame( '<span class="aimi-label aimi-label--edited">Edited with AI</span>', aimi_render_label( $edited ) );

		$none = array(
			'review'      => $review,
			'provisional' => $provisional,
			'not_ai'      => $not_ai,
			'not_scanned' => $document,
		);
		foreach ( $none as $status => $id ) {
			$this->assertSame( $status, aimi_get_status( $id ) );
			$this->assertNull( aimi_get_label( $id ), $status );
			$this->assertSame( '', aimi_render_label( $id ), $status );
		}
		$this->assertSame( 'not_scanned', aimi_get_status( PHP_INT_MAX ) );
	}

	public function test_texts_are_configurable_per_status_escaped_and_filterable(): void {
		$generated = $this->image( Status::Generated );
		$edited    = $this->image( Status::Edited );
		update_option(
			SettingsStore::OPTION,
			array(
				'generated_text' => 'Made by AI & co',
				'edited_text'    => 'Retouched by AI',
			)
		);

		$this->assertSame( 'Made by AI & co', aimi_get_label( $generated ) );
		$this->assertSame( '<span class="aimi-label aimi-label--generated">Made by AI &amp; co</span>', aimi_render_label( $generated ) );
		$this->assertSame( 'Retouched by AI', aimi_get_label( $edited ) );

		$filter = static fn( string $html, int $id, string $status, string $text ): string => "<em data-id=\"$id\" data-status=\"$status\">" . esc_html( $text ) . '</em>';
		add_filter( 'aimi_label_html', $filter, 10, 4 );
		$this->assertSame( "<em data-id=\"$edited\" data-status=\"edited\">Retouched by AI</em>", aimi_render_label( $edited ) );
		remove_filter( 'aimi_label_html', $filter, 10 );
	}

	public function test_the_minimal_stylesheet_loads_with_a_label_unless_turned_off(): void {
		$generated = $this->image( Status::Generated );
		aimi_render_label( $this->image( Status::Review ) );
		$this->assertFalse( wp_style_is( Label::STYLE ), 'No label, no stylesheet.' );

		aimi_render_label( $generated );
		$this->assertTrue( wp_style_is( Label::STYLE ) );

		wp_dequeue_style( Label::STYLE );
		update_option( SettingsStore::OPTION, array( 'minimal_css' => false ) );
		aimi_render_label( $generated );
		$this->assertFalse( wp_style_is( Label::STYLE ) );
	}

	public function test_the_image_block_label_is_off_by_default(): void {
		$id = $this->image( Status::Generated );

		$this->assertStringNotContainsString( 'aimi-label', do_blocks( $this->block( $id, true, true ) ) );
	}

	public function test_the_image_block_label_keeps_captions_and_links_is_added_once_and_describes_the_image(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$id     = $this->image( Status::Generated );
		$filter = new ImageBlockLabel( new Label( $this->repository, new SettingsStore() ), new SettingsStore() );

		foreach ( array( array( false, false, '' ), array( true, false, 'A dog' ), array( false, true, '' ), array( true, true, 'A dog' ) ) as [ $caption, $link, $alt ] ) {
			$case = ( $caption ? 'caption' : 'no caption' ) . ', ' . ( $link ? 'link' : 'no link' ) . ", alt '$alt'";
			$html = do_blocks( $this->block( $id, $caption, $link, $alt ) );

			$this->assertSame( 1, substr_count( $html, 'aimi-label-wrap' ), $case );
			$this->assertSame( 1, substr_count( $html, 'Generated with AI' ), "$case: the text is in the page once, never in the alt." );
			$this->assertSame( 1, substr_count( $html, 'aria-describedby' ), "$case: only one element is described." );

			// The image, or the link around it, names the Label; the alt stays the author's. Both share the wrapper; the caption follows it.
			$image = '<img [^>]*alt="' . $alt . '"[^>]*>';
			$image = $link ? '<a [^>]*aria-describedby="\1"[^>]*>' . $image . '</a>' : str_replace( '<img ', '<img [^>]*aria-describedby="\1"', $image );
			$after = $caption ? '<figcaption class="wp-element-caption">A <strong>caption</strong></figcaption></figure>' : '</figure>';
			$this->assertMatchesRegularExpression( '#<figure class="wp-block-image size-full"><div class="aimi-label-wrap">' . self::LABEL_ID_AHEAD . $image . self::BLOCK_LABEL . '</div>' . preg_quote( $after, '#' ) . '#', $html, $case );

			$parsed = parse_blocks( $this->block( $id, $caption, $link, $alt ) )[0];
			$this->assertSame( $html, $filter->render( $html, $parsed ), "$case: filtering the output again adds nothing." );
		}

		// The same attachment twice on a page: one id each. An author's aria-describedby is kept, on the image and on a link.
		$plain  = str_replace( 'alt=""', 'alt="" aria-describedby="credit"', $this->block( $id, false, false ) );
		$linked = str_replace( '<a href', '<a aria-describedby="credit" href', $this->block( $id, false, true ) );
		preg_match_all( '#aria-describedby="credit (aimi-label-\d+)".*?' . self::BLOCK_LABEL . '#', do_blocks( $plain . $linked ), $ids );
		$this->assertCount( 2, $ids[1] );
		$this->assertSame( $ids[1], $ids[2], 'Each image names its own Label.' );
		$this->assertNotSame( $ids[1][0], $ids[1][1] );

		// The text that names the AI system (ADR 0018) is tied the same way.
		$this->repository->save_write_record( $id, new WriteRecord( IptcOrigin::Generated, WriteMode::Original, 1, new DateTimeImmutable(), 'Imagen <3', true ) );
		$this->assertMatchesRegularExpression( '#aria-describedby="(aimi-label-\d+)"[^>]*>' . str_replace( 'Generated with AI', 'Generated with Imagen &lt;3', self::BLOCK_LABEL ) . '#', do_blocks( $this->block( $id, false, false ) ) );

		// A filtered Label without the id, or no Label: nothing points to it.
		foreach ( array( '<b>AI</b>', '' ) as $replacement ) {
			$replace = static fn(): string => $replacement;
			add_filter( 'aimi_label_html', $replace );
			$html    = do_blocks( $this->block( $id, false, true ) . $this->block( $id, false, false ) );
			remove_filter( 'aimi_label_html', $replace );

			$this->assertStringNotContainsString( 'aria-describedby', $html, "Filtered to '$replacement'." );
		}
	}

	public function test_a_gallery_image_gets_the_label_with_its_overlaid_caption_kept_outside(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$id      = $this->image( Status::Generated );
		$gallery = '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped">'
			. $this->block( $id, true, false ) . $this->block( $this->image( Status::Review ), true, false )
			. '</figure><!-- /wp:gallery -->';

		$html = do_blocks( $gallery );

		$this->assertSame( 1, substr_count( $html, 'Generated with AI' ), 'Only the generated image, once.' );
		$this->assertMatchesRegularExpression( '#<figure class="wp-block-image size-full"><div class="aimi-label-wrap">' . self::LABEL_ID_AHEAD . '<img [^>]*aria-describedby="\1"[^>]*>' . self::BLOCK_LABEL . '</div><figcaption class="wp-element-caption">A <strong>caption</strong></figcaption></figure>#', $html );
	}

	public function test_the_lightbox_button_stays_outside_the_wrapper(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$id    = $this->image( Status::Generated );
		$block = str_replace( '"sizeSlug":"full"', '"sizeSlug":"full","lightbox":{"enabled":true}', $this->block( $id, true, false ) );

		$html = do_blocks( $block );

		$this->assertStringContainsString( 'wp-lightbox-container', $html );
		$this->assertMatchesRegularExpression( '#<div class="aimi-label-wrap">' . self::LABEL_ID_AHEAD . '<img [^>]*aria-describedby="\1"[^>]*>' . self::BLOCK_LABEL . '</div><button\s[^>]*class="lightbox-trigger"#', $html, 'Core places the button from the figure box.' );
	}

	public function test_only_the_wrapper_class_counts_as_already_labelled(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$block = str_replace( 'A <strong>caption</strong>', 'About aimi-label-wrap', $this->block( $this->image( Status::Generated ), true, false ) );

		$this->assertSame( 1, substr_count( do_blocks( $block ), 'Generated with AI' ), 'A caption that names the class is not a label.' );
	}

	public function test_the_image_block_gets_no_label_for_review_or_without_an_attachment(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$review = $this->block( $this->image( Status::Review ), true, true );

		$this->assertStringNotContainsString( 'aimi-label', do_blocks( $review ) );
		$this->assertStringNotContainsString( 'aimi-label', do_blocks( '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/x.jpg" alt=""/></figure><!-- /wp:image -->' ) );
	}

	public function test_settings_are_sanitized_and_the_page_needs_manage_options(): void {
		update_option(
			SettingsStore::OPTION,
			array(
				'auto_label'     => '1',
				'generated_text' => '<script>x</script>AI',
				'unexpected'     => 'kept out',
			)
		);
		$this->assertSame(
			array(
				'auto_label'     => true,
				'generated_text' => 'xAI',
				'edited_text'    => '',
				'minimal_css'    => false,
				'delete_data'    => false,
				'write_in_place' => false,
			),
			get_option( SettingsStore::OPTION ),
			'Saved as the form sends it: an unchecked box is off.'
		);

		$page = new SettingsPage( new SettingsStore() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$page->render();
		$this->assertSame( '', ob_get_clean() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="aimi_settings[auto_label]" value="1" aria-describedby="aimi-auto-label-description" checked', $html );
		$this->assertStringContainsString( 'name="aimi_settings[delete_data]" value="1" aria-describedby="aimi-delete-data-description">', $html, 'Unchecked.' );
		$this->assertStringContainsString( 'name="aimi_settings[write_in_place]" value="1" aria-describedby="aimi-write-in-place-description">', $html, 'Writing into the image’s own files is off by default.' );
		$this->assertStringContainsString( '<h2>Marker writing</h2>', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'compliance', $html );
	}

	public function test_settings_are_per_site_on_a_network(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$site = self::factory()->blog->create();
		update_option( SettingsStore::OPTION, array( 'delete_data' => true ) );

		switch_to_blog( $site );
		$other = ( new SettingsStore() )->get();
		restore_current_blog();

		$this->assertTrue( ( new SettingsStore() )->get()->delete_data );
		$this->assertFalse( $other->delete_data, 'Another site keeps its own, default, choice.' );
		$this->assertFalse( get_site_option( SettingsStore::OPTION ), 'Nothing is stored network-wide.' );
	}

	/**
	 * An image attachment with a stored Analysis and, optionally, a Manual choice.
	 *
	 * @param Status       $detected    Detected status.
	 * @param ManualChoice $choice      Manual choice.
	 * @param bool         $provisional Whether the Analysis read only a processed version.
	 */
	private function image( Status $detected, ManualChoice $choice = ManualChoice::Auto, bool $provisional = false ): int {
		$id     = self::factory()->attachment->create_object(
			array(
				'file'           => 'label-' . wp_generate_password( 6, false ) . '.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$result = new DetectionResult( $detected, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0' );
		$this->repository->save( $id, new Analysis( $result, 'x.jpg', null, new DateTimeImmutable(), $provisional ) );
		if ( ManualChoice::Auto !== $choice ) {
			$this->repository->save_manual_choice( $id, $choice, 1 );
		}

		return $id;
	}

	/**
	 * Serialized core Image block markup, as the editor saves it.
	 *
	 * @param int    $id      Attachment ID.
	 * @param bool   $caption With a caption.
	 * @param bool   $link    With a link around the image.
	 * @param string $alt     The image's alt text, plain.
	 */
	private function block( int $id, bool $caption, bool $link, string $alt = '' ): string {
		$image = '<img src="https://example.com/x.jpg" alt="' . esc_attr( $alt ) . '" class="wp-image-' . $id . '"/>';

		return sprintf(
			'<!-- wp:image {"id":%1$d,"sizeSlug":"full"%2$s} --><figure class="wp-block-image size-full">%3$s%4$s</figure><!-- /wp:image -->',
			$id,
			$link ? ',"linkDestination":"custom"' : '',
			$link ? '<a href="https://example.com/page">' . $image . '</a>' : $image,
			$caption ? '<figcaption class="wp-element-caption">A <strong>caption</strong></figcaption>' : ''
		);
	}
}
