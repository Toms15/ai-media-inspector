<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Admin\SettingsPage;
use Imprinta\Domain\Analysis;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\IptcOrigin;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\Status;
use Imprinta\Domain\WriteMode;
use Imprinta\Domain\WriteRecord;
use Imprinta\Frontend\ImageBlockLabel;
use Imprinta\Frontend\Label;
use Imprinta\Frontend\LabelWrap;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\SettingsStore;
use DateTimeImmutable;
use WP_Block;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The PHP API, the Label on core Image blocks and the per-site settings.
 */
final class FrontendLabelTest extends WP_UnitTestCase {

	private const LABEL = '<span class="imprinta-label imprinta-label--generated imprinta-label--dark imprinta-label--medium">Generated with AI</span>';

	/**
	 * The Label an Image block adds: page text with an id that describes the image.
	 */
	private const BLOCK_LABEL = '<span id="(imprinta-label-\d+)" class="imprinta-label imprinta-label--generated imprinta-label--dark imprinta-label--medium">Generated with AI</span>';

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

		$this->assertSame( 'generated', imprinta_get_status( $generated ) );
		$this->assertSame( 'Generated with AI', imprinta_get_label( $generated ) );
		$this->assertSame( self::LABEL, imprinta_render_label( $generated ) );

		$this->assertSame( 'edited', imprinta_get_status( $edited ), 'The Manual choice wins.' );
		$this->assertSame( '<span class="imprinta-label imprinta-label--edited imprinta-label--dark imprinta-label--medium">Edited with AI</span>', imprinta_render_label( $edited ) );

		$none = array(
			'review'      => $review,
			'provisional' => $provisional,
			'not_ai'      => $not_ai,
			'not_scanned' => $document,
		);
		foreach ( $none as $status => $id ) {
			$this->assertSame( $status, imprinta_get_status( $id ) );
			$this->assertNull( imprinta_get_label( $id ), $status );
			$this->assertSame( '', imprinta_render_label( $id ), $status );
		}
		$this->assertSame( 'not_scanned', imprinta_get_status( PHP_INT_MAX ) );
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

		$this->assertSame( 'Made by AI & co', imprinta_get_label( $generated ) );
		$this->assertSame( '<span class="imprinta-label imprinta-label--generated imprinta-label--dark imprinta-label--medium">Made by AI &amp; co</span>', imprinta_render_label( $generated ) );
		$this->assertSame( 'Retouched by AI', imprinta_get_label( $edited ) );

		$filter = static fn( string $html, int $id, string $status, string $text ): string => "<em data-id=\"$id\" data-status=\"$status\">" . esc_html( $text ) . '</em>';
		add_filter( 'imprinta_label_html', $filter, 10, 4 );
		$this->assertSame( "<em data-id=\"$edited\" data-status=\"edited\">Retouched by AI</em>", imprinta_render_label( $edited ) );
		remove_filter( 'imprinta_label_html', $filter, 10 );
	}

	public function test_a_label_rebuilt_by_a_filter_gets_the_settings_classes_back(): void {
		update_option(
			SettingsStore::OPTION,
			array(
				'label_style' => 'light',
				'label_size'  => 'large',
			)
		);
		$filter = static fn(): string => '<p class="mine"><b data-x=1 class="imprinta-label">AI</b></p>';
		add_filter( 'imprinta_label_html', $filter );
		$html   = imprinta_render_label( $this->image( Status::Generated ) );
		remove_filter( 'imprinta_label_html', $filter );

		$this->assertSame( '<p class="mine"><b data-x=1 class="imprinta-label imprinta-label--generated imprinta-label--light imprinta-label--large">AI</b></p>', $html );

		update_option( SettingsStore::OPTION, array( 'label_size' => 'large' ) );
		$filter = static fn(): string => '<b class="imprinta-label imprinta-label--light imprinta-label--small">AI</b>';
		add_filter( 'imprinta_label_html', $filter );
		$html   = imprinta_render_label( $this->image( Status::Generated ) );
		remove_filter( 'imprinta_label_html', $filter );

		$this->assertSame( '<b class="imprinta-label imprinta-label--light imprinta-label--small imprinta-label--generated">AI</b>', $html, 'The style and size the filter picked win over the settings.' );
	}

	public function test_the_minimal_stylesheet_loads_with_a_label_unless_turned_off(): void {
		$generated = $this->image( Status::Generated );
		imprinta_render_label( $this->image( Status::Review ) );
		$this->assertFalse( wp_style_is( Label::STYLE ), 'No label, no stylesheet.' );

		imprinta_render_label( $generated );
		$this->assertTrue( wp_style_is( Label::STYLE ) );

		wp_dequeue_style( Label::STYLE );
		update_option(
			SettingsStore::OPTION,
			array(
				'auto_label'  => true,
				'minimal_css' => false,
				'label_style' => 'light',
				'label_size'  => 'large',
			)
		);
		$classes = 'class="imprinta-label imprinta-label--generated imprinta-label--light imprinta-label--large"';
		$this->assertStringContainsString( $classes, imprinta_render_label( $generated ), 'The classes stay for the theme.' );
		$this->assertStringContainsString( $classes, do_blocks( $this->block( $generated, false, false ) ), 'The automatic Label follows the same settings.' );
		$this->assertFalse( wp_style_is( Label::STYLE ) );
	}

	public function test_the_image_block_label_is_off_by_default(): void {
		$id = $this->image( Status::Generated );

		$this->assertStringNotContainsString( 'imprinta-label', do_blocks( $this->block( $id, true, true ) ) );
	}

	public function test_the_image_block_label_keeps_captions_and_links_is_added_once_and_describes_the_image(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$id     = $this->image( Status::Generated );
		$filter = new ImageBlockLabel( new LabelWrap( new Label( $this->repository, new SettingsStore() ) ), new SettingsStore() );

		foreach ( array( array( false, false, '' ), array( true, false, 'A dog' ), array( false, true, '' ), array( true, true, 'A dog' ) ) as [ $caption, $link, $alt ] ) {
			$case = ( $caption ? 'caption' : 'no caption' ) . ', ' . ( $link ? 'link' : 'no link' ) . ", alt '$alt'";
			$html = do_blocks( $this->block( $id, $caption, $link, $alt ) );

			$this->assertSame( 1, substr_count( $html, 'imprinta-label-wrap' ), $case );
			$this->assertSame( 1, substr_count( $html, 'Generated with AI' ), "$case: the text is in the page once, never in the alt." );
			$this->assertSame( 1, substr_count( $html, 'aria-describedby' ), "$case: only one element is described." );

			// The image, or the link around it, names the Label; the alt stays the author's. Both share the wrapper; the caption follows it.
			$image = '<img [^>]*alt="' . $alt . '"[^>]*>';
			$image = $link ? '<a [^>]*aria-describedby="\1"[^>]*>' . $image . '</a>' : str_replace( '<img ', '<img [^>]*aria-describedby="\1"', $image );
			$after = $caption ? '<figcaption class="wp-element-caption">A <strong>caption</strong></figcaption></figure>' : '</figure>';
			$this->assertMatchesRegularExpression( '#<figure class="wp-block-image size-full"><div class="imprinta-label-wrap">' . self::LABEL_ID_AHEAD . $image . self::BLOCK_LABEL . '</div>' . preg_quote( $after, '#' ) . '#', $html, $case );

			$parsed = parse_blocks( $this->block( $id, $caption, $link, $alt ) )[0];
			$this->assertSame( $html, $filter->render( $html, $parsed ), "$case: filtering the output again adds nothing." );
		}

		// The same attachment twice on a page: one id each. An author's aria-describedby is kept, on the image and on a link.
		$plain  = str_replace( 'alt=""', 'alt="" aria-describedby="credit"', $this->block( $id, false, false ) );
		$linked = str_replace( '<a href', '<a aria-describedby="credit" href', $this->block( $id, false, true ) );
		preg_match_all( '#aria-describedby="credit (imprinta-label-\d+)".*?' . self::BLOCK_LABEL . '#', do_blocks( $plain . $linked ), $ids );
		$this->assertCount( 2, $ids[1] );
		$this->assertSame( $ids[1], $ids[2], 'Each image names its own Label.' );
		$this->assertNotSame( $ids[1][0], $ids[1][1] );

		// The text that names the AI system (ADR 0018) is tied the same way.
		$this->repository->save_write_record( $id, new WriteRecord( IptcOrigin::Generated, WriteMode::Original, 1, new DateTimeImmutable(), 'Imagen <3', true ) );
		$this->assertMatchesRegularExpression( '#aria-describedby="(imprinta-label-\d+)"[^>]*>' . str_replace( 'Generated with AI', 'Generated with Imagen &lt;3', self::BLOCK_LABEL ) . '#', do_blocks( $this->block( $id, false, false ) ) );

		// A filtered Label without the id, or no Label: nothing points to it.
		foreach ( array( '<b>AI</b>', '' ) as $replacement ) {
			$replace = static fn(): string => $replacement;
			add_filter( 'imprinta_label_html', $replace );
			$html    = do_blocks( $this->block( $id, false, true ) . $this->block( $id, false, false ) );
			remove_filter( 'imprinta_label_html', $replace );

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
		$this->assertMatchesRegularExpression( '#<figure class="wp-block-image size-full"><div class="imprinta-label-wrap">' . self::LABEL_ID_AHEAD . '<img [^>]*aria-describedby="\1"[^>]*>' . self::BLOCK_LABEL . '</div><figcaption class="wp-element-caption">A <strong>caption</strong></figcaption></figure>#', $html );
	}

	public function test_the_lightbox_button_stays_outside_the_wrapper(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$id    = $this->image( Status::Generated );
		$block = str_replace( '"sizeSlug":"full"', '"sizeSlug":"full","lightbox":{"enabled":true}', $this->block( $id, true, false ) );

		$html = do_blocks( $block );

		$this->assertStringContainsString( 'wp-lightbox-container', $html );
		$this->assertMatchesRegularExpression( '#<div class="imprinta-label-wrap">' . self::LABEL_ID_AHEAD . '<img [^>]*aria-describedby="\1"[^>]*>' . self::BLOCK_LABEL . '</div><button\s[^>]*class="lightbox-trigger"#', $html, 'Core places the button from the figure box.' );
	}

	public function test_only_the_wrapper_class_counts_as_already_labelled(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$block = str_replace( 'A <strong>caption</strong>', 'About imprinta-label-wrap', $this->block( $this->image( Status::Generated ), true, false ) );

		$this->assertSame( 1, substr_count( do_blocks( $block ), 'Generated with AI' ), 'A caption that names the class is not a label.' );
	}

	public function test_the_image_block_gets_no_label_for_review_or_without_an_attachment(): void {
		update_option( SettingsStore::OPTION, array( 'auto_label' => true ) );
		$review = $this->block( $this->image( Status::Review ), true, true );

		$this->assertStringNotContainsString( 'imprinta-label', do_blocks( $review ) );
		$this->assertStringNotContainsString( 'imprinta-label', do_blocks( '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/x.jpg" alt=""/></figure><!-- /wp:image -->' ) );
	}

	public function test_classic_images_in_content_get_the_label_with_and_without_a_link(): void {
		$this->print_page( array( 'auto_label' => true ) );
		$id    = $this->image( Status::Generated );
		$image = $this->classic( $id, 'alignright size-medium' );
		$tied  = '<img [^>]*aria-describedby="\1"[^>]*>';

		// The alignment moves to the wrapper, which now stands in the text; the wrapper is a span, valid in a paragraph.
		$html = $this->content( "Before $image after" );
		$this->assertMatchesRegularExpression( '#<p>Before <span class="imprinta-label-wrap alignright">' . self::LABEL_ID_AHEAD . $tied . self::BLOCK_LABEL . '</span> after</p>#', $html );
		$this->assertStringContainsString( 'alt="A dog"', $html );
		$this->assertStringContainsString( 'class="size-medium wp-image-' . $id . '"', $html );

		// A link that holds only the image goes into the wrapper and gets the description; the caption stays outside.
		$html = $this->content( '[caption id="attachment_1" width="300"]<a href="https://example.com/">' . $image . '</a> A caption[/caption]' );
		$this->assertMatchesRegularExpression( '#<span class="imprinta-label-wrap alignright">' . self::LABEL_ID_AHEAD . '<a [^>]*aria-describedby="\1"[^>]*><img [^>]*></a>' . self::BLOCK_LABEL . '</span><(p|figcaption) [^>]*>A caption#', $html );
		$this->assertSame( 1, substr_count( $html, 'aria-describedby="imprinta-label-' ) );

		// A link that holds more stays as it is.
		$html = $this->content( '<a href="https://example.com/">' . $image . ' More</a>' );
		$this->assertMatchesRegularExpression( '#<a href="https://example.com/"><span class="imprinta-label-wrap alignright">' . self::LABEL_ID_AHEAD . $tied . self::BLOCK_LABEL . '</span> More</a>#', $html );

		// The same tag twice: core filters it once, each still gets its own id.
		preg_match_all( '#aria-describedby="(imprinta-label-\d+)"[^>]*>' . self::BLOCK_LABEL . '#', $this->content( $image . $image ), $ids );
		$this->assertCount( 2, $ids[1] );
		$this->assertSame( $ids[1], $ids[2] );
		$this->assertNotSame( $ids[1][0], $ids[1][1] );

		// Another plugin's <picture> goes into the wrapper whole.
		$picture = static fn( string $tag ): string => '<picture><source srcset="x.webp">' . $tag . '</picture>';
		add_filter( 'wp_content_img_tag', $picture );
		$html    = $this->content( $image );
		remove_filter( 'wp_content_img_tag', $picture );
		$this->assertMatchesRegularExpression( '#<span class="imprinta-label-wrap alignright"><picture><source srcset="x.webp"><img [^>]*></picture><span id=#', $html );
	}

	public function test_the_image_class_is_normalised_after_the_alignment_moves(): void {
		$wrap = new LabelWrap( new Label( $this->repository, new SettingsStore() ) );
		$id   = $this->image( Status::Generated );
		$html = (string) $wrap->inline( '<img class=" alignleft " src="https://example.com/x.jpg" alt=""/>', $id );

		$this->assertStringStartsWith( '<span class="imprinta-label-wrap alignleft"><img ', $html );
		$this->assertDoesNotMatchRegularExpression( '#<img [^>]*class#', $html );

		$html = (string) $wrap->inline( '<img class="alignleft  a   b" src="https://example.com/x.jpg" alt=""/>', $id );
		$this->assertMatchesRegularExpression( '#<img [^>]*class="a b"#', $html );
	}

	public function test_content_images_never_get_two_labels_and_other_blocks_none(): void {
		$this->print_page( array( 'auto_label' => true ) );
		$id    = $this->image( Status::Generated );
		$image = $this->classic( $id );
		$cover = '<!-- wp:cover {"id":' . $id . '} --><div class="wp-block-cover"><img class="wp-block-cover__image-background wp-image-' . $id . '" alt="" src="https://example.com/x.jpg"/></div><!-- /wp:cover -->';

		$cases = array(
			'an Image block'                  => array( 1, $this->block( $id, true, true ) ),
			'an Image block beside a classic' => array( 2, $this->block( $id, false, false ) . "\n\n<p>$image</p>\n\n" ),
			'a Classic block'                 => array( 1, "<!-- wp:freeform --><p>$image</p><!-- /wp:freeform -->" ),
			'a Cover block'                   => array( 0, $cover ),
			'a wrapper the theme printed'     => array( 0, '<div class="imprinta-label-wrap"><a href="#">' . $image . '</a></div>' ),
			'an image that needs review'      => array( 0, $this->classic( $this->image( Status::Review ) ) ),
			'an image from a bare URL'        => array( 0, '<img src="https://example.com/x.jpg" alt=""/>' ),
		);
		foreach ( $cases as $case => [ $labels, $content ] ) {
			$html = $this->content( $content );
			$this->assertSame( $labels, substr_count( $html, 'Generated with AI' ), $case );
			$this->assertStringNotContainsString( 'data-imprinta-image', $html, "$case: no note is left." );
		}

		// Another plugin renders blocks after the Labels were added, such as related posts.
		$related = static fn( string $html ): string => $html . do_blocks( $cover );
		add_filter( 'the_content', $related, 20 );
		$html    = $this->content( $image );
		remove_filter( 'the_content', $related, 20 );
		$this->assertSame( 1, substr_count( $html, 'Generated with AI' ) );
		$this->assertStringContainsString( 'wp-block-cover', $html );
		$this->assertStringNotContainsString( 'data-imprinta-image', $html );

		// Filtered away: the image stays as it was.
		add_filter( 'imprinta_label_html', '__return_empty_string' );
		$this->assertStringNotContainsString( 'imprinta-', $this->content( $image ) );
	}

	public function test_featured_images_have_their_own_setting(): void {
		$id   = $this->image( Status::Generated );
		$post = self::factory()->post->create( array( 'post_content' => $this->classic( $id ) ) );
		set_post_thumbnail( $post, $id );

		$this->print_page( array( 'auto_label' => true ) );
		$this->assertStringNotContainsString( 'imprinta-', get_the_post_thumbnail( $post ), 'Off by default, also with images in content on.' );

		$this->print_page( array( 'auto_label_featured' => true ) );
		$this->assertStringNotContainsString( 'imprinta-', $this->content( $this->classic( $id ) ) );

		// A classic theme prints the_post_thumbnail().
		$wrapped = '<span class="imprinta-label-wrap">' . self::LABEL_ID_AHEAD . '<img [^>]*aria-describedby="\1"[^>]*>' . self::BLOCK_LABEL . '</span>';
		$this->assertMatchesRegularExpression( "#^$wrapped$#", get_the_post_thumbnail( $post ) );

		// A block theme prints the Post Featured Image block: its link is described, as on the Image block.
		$figure = '#^<figure [^>]*><div class="imprinta-label-wrap">' . self::LABEL_ID_AHEAD;
		$this->assertMatchesRegularExpression( $figure . '<img [^>]*aria-describedby="\1"[^>]*>' . self::BLOCK_LABEL . '</div></figure>$#', $this->featured_block( $post, array() ) );
		$linked = $this->featured_block( $post, array( 'isLink' => true ) );
		$this->assertMatchesRegularExpression( $figure . '<a [^>]*aria-describedby="\1"[^>]*><img [^>]*></a>' . self::BLOCK_LABEL . '</div></figure>$#', $linked );
		$this->assertSame( 1, substr_count( $linked, 'aria-describedby' ) );

		// A Cover block prints it as a background.
		$this->assertStringNotContainsString( 'imprinta-', get_the_post_thumbnail( $post, 'full', array( 'class' => 'wp-block-cover__image-background' ) ) );
	}

	public function test_content_and_featured_labels_stay_out_of_rest_feeds_and_excerpts(): void {
		$id   = $this->image( Status::Generated );
		$post = self::factory()->post->create(
			array(
				'post_content' => 'Text ' . $this->classic( $id ),
				'post_excerpt' => '',
			)
		);
		set_post_thumbnail( $post, $id );
		$settings = array(
			'auto_label'          => true,
			'auto_label_featured' => true,
		);

		// No page is being printed: REST, WP-Cron (emails) and the admin never reach template_redirect.
		update_option( SettingsStore::OPTION, $settings );
		unset( $GLOBALS['wp_actions']['template_redirect'] );
		$response = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/posts/$post" ) );
		$this->assertStringContainsString( 'wp-image-' . $id, $response->get_data()['content']['rendered'] );
		$this->assertStringNotContainsString( 'imprinta-', $response->get_data()['content']['rendered'] );
		$this->assertStringNotContainsString( 'imprinta-', get_the_post_thumbnail( $post ) );

		$this->print_page( $settings );
		$this->assertStringContainsString( 'imprinta-', $this->content( $this->classic( $id ) ), 'The same settings label a page.' );
		$this->assertStringNotContainsString( 'Generated', get_the_excerpt( $post ) );

		$this->go_to( '/?feed=rss2' );
		$this->assertTrue( is_feed() );
		$this->assertStringNotContainsString( 'imprinta-', $this->content( $this->classic( $id ) ) . get_the_post_thumbnail( $post ) );
	}

	public function test_settings_are_sanitized_and_the_page_needs_manage_options(): void {
		update_option(
			SettingsStore::OPTION,
			array(
				'auto_label'     => '1',
				'generated_text' => '<script>x</script>AI',
				'label_style'    => 'light',
				'label_size'     => 'huge',
				'unexpected'     => 'kept out',
			)
		);
		$this->assertSame(
			array(
				'auto_label'          => true,
				'generated_text'      => 'xAI',
				'edited_text'         => '',
				'minimal_css'         => false,
				'delete_data'         => false,
				'write_in_place'      => false,
				'auto_label_featured' => false,
				'label_style'         => 'light',
				'label_size'          => 'medium',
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
		$this->assertStringContainsString( 'name="imprinta_settings[auto_label]" value="1" aria-describedby="imprinta-auto-label-description" checked', $html );
		$this->assertStringContainsString( 'name="imprinta_settings[auto_label_featured]" value="1" aria-describedby="imprinta-auto-label-featured-description">', $html, 'Featured images have their own box, unchecked.' );
		$this->assertStringContainsString( 'name="imprinta_settings[delete_data]" value="1" aria-describedby="imprinta-delete-data-description">', $html, 'Unchecked.' );
		$this->assertStringContainsString( 'name="imprinta_settings[write_in_place]" value="1" aria-describedby="imprinta-write-in-place-description">', $html, 'Writing into the image’s own files is off by default.' );
		$this->assertMatchesRegularExpression( '#<select id="imprinta-label-style" name="imprinta_settings\[label_style\]" aria-describedby="imprinta-label-style-description"><option value="dark">Dark</option><option value="light" selected=.selected.>Light</option></select><p [^>]*>No effect when the minimal label style is off#', $html );
		$this->assertMatchesRegularExpression( '#<select id="imprinta-label-size" name="imprinta_settings\[label_size\]" [^>]*><option value="small">Small</option><option value="medium" selected=.selected.>Medium</option><option value="large">Large</option></select><p [^>]*>Small is not recommended on large images.*No effect when#', $html );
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

	/**
	 * Saves the settings and lets the code run as on a page of the site,
	 * without the redirects `template_redirect` itself would make. The test
	 * case restores `$wp_actions`.
	 *
	 * @param array<string, bool> $settings Settings to turn on.
	 */
	private function print_page( array $settings ): void {
		update_option( SettingsStore::OPTION, $settings );
		$GLOBALS['wp_actions']['template_redirect'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for the action.
	}

	/**
	 * Post content as a theme prints it.
	 *
	 * @param string $content Raw content.
	 */
	private function content( string $content ): string {
		return (string) apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
	}

	/**
	 * An image as the classic editor inserts it.
	 *
	 * @param int    $id      Attachment ID.
	 * @param string $classes Classes before `wp-image-N`.
	 */
	private function classic( int $id, string $classes = 'size-full' ): string {
		return '<img class="' . $classes . ' wp-image-' . $id . '" src="https://example.com/x.jpg" alt="A dog" width="300" height="200" />';
	}

	/**
	 * The Post Featured Image block of a post.
	 *
	 * @param int                  $post       Post ID.
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	private function featured_block( int $post, array $attributes ): string {
		$block = array(
			'blockName'    => 'core/post-featured-image',
			'attrs'        => $attributes,
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		return ( new WP_Block( $block, array( 'postId' => $post ) ) )->render();
	}
}
