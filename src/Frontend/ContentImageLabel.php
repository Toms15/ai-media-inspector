<?php
/**
 * Adds the Label to classic-editor images in post content.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Frontend;

use AiMediaInspector\Storage\SettingsStore;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * When the site labels images in content, puts the Label over the images the
 * classic editor inserted (`<img class="wp-image-123">`), Classic blocks
 * included (ADR 0020). Core's `wp_content_img_tag` names the attachment but
 * hands over the `<img>` tag alone, and replaces every identical tag with one
 * result: it shows neither the link nor the wrapper around the image, and a
 * unique id is not possible there. So that filter only notes the attachment
 * on the tag, and a later pass over the whole content adds the Label and
 * removes the notes. Images of other blocks are left alone: the core Image
 * block has its own path, and a Label could break the layout of the rest.
 */
final class ContentImageLabel {

	/**
	 * Attribute that carries the note from one filter to the next: CLASSIC,
	 * BLOCK, or the attachment ID. It never reaches the page.
	 */
	private const NOTE = 'data-aimi-image';

	private const CLASSIC = 'classic';

	private const BLOCK = 'block';

	/**
	 * An image noted with its attachment ID, with the `<picture>` another
	 * plugin may have put around it and with a link that holds nothing else.
	 */
	private const IMAGE = '#(?<link><a\s[^<>]*>\s*)?(?<image>(?<picture><picture\b[^<>]*>\s*(?:<source\b[^<>]*>\s*)*)?<img\s[^>]*\bdata-aimi-image="(?<id>\d+)"[^>]*>(?(picture)\s*</picture>))(?(link)(?<end>\s*</a>)?)#i';

	/**
	 * Builds the filters.
	 *
	 * @param LabelWrap     $wrap     Puts the Label over an image.
	 * @param SettingsStore $settings The site's settings.
	 */
	public function __construct(
		private readonly LabelWrap $wrap,
		private readonly SettingsStore $settings,
	) {}

	/**
	 * Adds the hooks. Core runs `wp_content_img_tag` on `the_content` at
	 * priority 12; the Label follows at 13. The pass runs again last, because
	 * a later callback may render blocks of its own, such as related posts,
	 * and their notes must not reach the page either.
	 */
	public function register(): void {
		add_filter( 'render_block', array( $this, 'note_origin' ), 10, 2 );
		add_filter( 'wp_content_img_tag', array( $this, 'note_attachment' ), 20, 3 );
		add_filter( 'the_content', array( $this, 'add_labels' ), 13 );
		add_filter( 'the_content', array( $this, 'add_labels' ), PHP_INT_MAX );
	}

	/**
	 * Notes on each image of a block in the content whether classic content
	 * or another block holds it. The innermost block comes first and wins.
	 *
	 * @param string|mixed $content The block's HTML.
	 * @param array|mixed  $block   The parsed block.
	 * @return string|mixed
	 *
	 * @phpstan-param array<string, mixed>|mixed $block
	 */
	public function note_origin( $content, $block ) {
		if ( ! is_string( $content ) || ! is_array( $block ) || ! str_contains( $content, 'wp-image-' ) || ! doing_filter( 'the_content' ) || ! $this->is_on() ) {
			return $content;
		}

		$origin = in_array( $block['blockName'] ?? null, array( null, 'core/freeform' ), true ) ? self::CLASSIC : self::BLOCK;
		$html   = new WP_HTML_Tag_Processor( $content );
		while ( $html->next_tag( 'IMG' ) ) {
			if ( null === $html->get_attribute( self::NOTE ) ) {
				$html->set_attribute( self::NOTE, $origin );
			}
		}

		return $html->get_updated_html();
	}

	/**
	 * Notes the attachment on an image that no other block holds.
	 *
	 * @param string|mixed $image         The `<img>` tag.
	 * @param string|mixed $context       Where core found it.
	 * @param int|mixed    $attachment_id Attachment ID, 0 when unknown.
	 * @return string|mixed
	 */
	public function note_attachment( $image, $context, $attachment_id ) {
		if ( ! is_string( $image ) || 'the_content' !== $context || ! is_int( $attachment_id ) || $attachment_id < 1 || ! $this->is_on() ) {
			return $image;
		}

		$html = new WP_HTML_Tag_Processor( $image );
		if ( ! $html->next_tag( 'IMG' ) || self::BLOCK === $html->get_attribute( self::NOTE ) ) {
			return $image;
		}

		$html->set_attribute( self::NOTE, (string) $attachment_id );

		return $html->get_updated_html();
	}

	/**
	 * The content with a Label on each noted image, and without the notes.
	 *
	 * @param string|mixed $content The post content.
	 * @return string|mixed
	 */
	public function add_labels( $content ) {
		if ( ! is_string( $content ) || ! str_contains( $content, self::NOTE ) ) {
			return $content;
		}

		if ( $this->is_on() ) {
			$labelled = preg_replace_callback( self::IMAGE, array( $this, 'label' ), self::drop_notes( $content, true ) );
			$content  = $labelled ?? $content;
		}

		return self::drop_notes( $content, false );
	}

	/**
	 * One noted image with its Label. A link that holds only the image goes
	 * into the wrapper with it; one that holds more stays outside.
	 *
	 * @param array<int|string, string> $found What IMAGE matched.
	 */
	private function label( array $found ): string {
		$linked = '' !== ( $found['end'] ?? '' );
		$inner  = $linked ? $found[0] : $found['image'];
		$html   = $this->wrap->inline( $inner, (int) $found['id'] );
		if ( null === $html ) {
			return $found[0];
		}

		return $linked ? $html : $found['link'] . $html;
	}

	/**
	 * $content without the notes: all of them, or only those of images that
	 * are already in a wrapper, the plugin's or one a theme printed.
	 *
	 * @param string $content      The post content.
	 * @param bool   $only_wrapped Whether to keep the notes outside a wrapper.
	 */
	private static function drop_notes( string $content, bool $only_wrapped ): string {
		$html  = new WP_HTML_Tag_Processor( $content );
		$tag   = '';
		$depth = 0;
		while ( $html->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'IMG' === $html->get_tag() && ( $depth > 0 || ! $only_wrapped ) ) {
				$html->remove_attribute( self::NOTE );
			} elseif ( $depth > 0 && $tag === $html->get_tag() ) {
				$depth += $html->is_tag_closer() ? -1 : 1;
			} elseif ( 0 === $depth && ! $html->is_tag_closer() && $html->has_class( LabelWrap::WRAPPER ) ) {
				$tag   = $html->get_tag();
				$depth = 1;
			}
		}

		return $html->get_updated_html();
	}

	/**
	 * Whether the site labels images in content and a page is being printed.
	 */
	private function is_on(): bool {
		return LabelWrap::on_page() && $this->settings->get()->auto_label;
	}
}
