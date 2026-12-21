<?php
/**
 * Adds the Label to core Image blocks.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Frontend;

use AiMediaInspector\Storage\SettingsStore;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * When the site turns it on (off by default), puts the Label over the image
 * of a core Image block, at the bottom right. The image and its link go into
 * a wrapper that also holds the Label; the `figcaption` stays outside it, so
 * the caption and the link are kept as they are (decision 7 in #1). Images
 * in a Gallery are core Image blocks too and get the Label the same way; the
 * stylesheet keeps the tile layout and moves the Label to the top right when
 * the Gallery lays a caption over the image. A block whose HTML already holds
 * the wrapper is left alone, so the Label is never added twice. The Label
 * stays page text and also describes the image: its id goes into the
 * `aria-describedby` of the image, or of the link around it, which is the
 * element that takes focus (#43). The `alt` is the author's and stays as it
 * is, so the text is never in it. CSS
 * backgrounds and images outside the core Image block are for the theme,
 * through `aimi_render_label()`.
 */
final class ImageBlockLabel {

	/**
	 * Class of the wrapper around the image and its Label.
	 */
	public const WRAPPER = 'aimi-label-wrap';

	/**
	 * Builds the filter.
	 *
	 * @param Label         $label    The Label.
	 * @param SettingsStore $settings The site's settings.
	 */
	public function __construct(
		private readonly Label $label,
		private readonly SettingsStore $settings,
	) {}

	/**
	 * Runs after core's lightbox (priority 15), so the lightbox markup is
	 * already there and its button can stay outside the wrapper.
	 */
	public const PRIORITY = 20;

	/**
	 * Adds the hook. The setting is read on each render.
	 */
	public function register(): void {
		add_filter( 'render_block_core/image', array( $this, 'render' ), self::PRIORITY, 2 );
	}

	/**
	 * The block's HTML, with the Label when the setting is on and the image
	 * gets one.
	 *
	 * @param string|mixed $content The block's HTML.
	 * @param array|mixed  $block   The parsed block.
	 * @return string|mixed
	 *
	 * @phpstan-param array<string, mixed>|mixed $block
	 */
	public function render( $content, $block ) {
		if ( ! is_string( $content ) || ! is_array( $block ) || str_contains( $content, 'class="' . self::WRAPPER . '"' ) ) {
			return $content;
		}

		$id = is_array( $block['attrs'] ?? null ) ? ( $block['attrs']['id'] ?? 0 ) : 0;
		if ( ! is_int( $id ) || $id < 1 || ! $this->settings->get()->auto_label ) {
			return $content;
		}

		// Unique per render: the same attachment can appear more than once on a page.
		$element_id = wp_unique_id( 'aimi-label-' );
		$label      = $this->label->html( $id, $element_id );
		if ( '' === $label ) {
			return $content;
		}

		$described = self::has_id( $label, $element_id ) ? self::describe( $content, $element_id ) : null;

		return self::insert( $described ?? $content, $label ) ?? $content;
	}

	/**
	 * $content with $element_id added to the `aria-describedby` of the first
	 * image, or of the link around it, after any ids already there; null when
	 * there is no image.
	 *
	 * @param string $content    The block's HTML.
	 * @param string $element_id The Label element's id.
	 */
	private static function describe( string $content, string $element_id ): ?string {
		$html    = new WP_HTML_Tag_Processor( $content );
		$in_link = false;
		while ( $html->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'A' === $html->get_tag() ) {
				$in_link = ! $html->is_tag_closer() && $html->set_bookmark( 'aimi-link' );
				continue;
			}

			if ( 'IMG' !== $html->get_tag() ) {
				continue;
			}

			// A link that holds the image gets the description; the image does not, so it is not read twice.
			if ( $in_link && ! $html->seek( 'aimi-link' ) ) {
				return null;
			}

			$current = $html->get_attribute( 'aria-describedby' );
			$ids     = is_string( $current ) ? preg_split( '/\s+/', trim( $current ), -1, PREG_SPLIT_NO_EMPTY ) : array();
			$ids     = is_array( $ids ) ? $ids : array();
			if ( ! in_array( $element_id, $ids, true ) ) {
				$ids[] = $element_id;
			}

			$html->set_attribute( 'aria-describedby', implode( ' ', $ids ) );

			return $html->get_updated_html();
		}

		return null;
	}

	/**
	 * Whether an element in $label carries $element_id. An `aimi_label_html`
	 * callback may drop it; then nothing refers to it, so no reference points
	 * nowhere.
	 *
	 * @param string $label      The Label's HTML.
	 * @param string $element_id The Label element's id.
	 */
	private static function has_id( string $label, string $element_id ): bool {
		$html = new WP_HTML_Tag_Processor( $label );
		while ( $html->next_tag() ) {
			if ( $element_id === $html->get_attribute( 'id' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * $content with what sits between the opening `<figure>` and the
	 * `<figcaption>` (or `</figure>` without a caption), up to the lightbox
	 * button when there is one, wrapped together with the Label; null when the
	 * markup has no such part.
	 *
	 * @param string $content The block's HTML.
	 * @param string $label   The Label's HTML.
	 */
	private static function insert( string $content, string $label ): ?string {
		$figure = stripos( $content, '<figure' );
		$start  = false === $figure ? false : strpos( $content, '>', $figure );
		if ( false === $start ) {
			return null;
		}

		++$start;
		$end = stripos( $content, '<figcaption', $start );
		if ( false === $end ) {
			$end = strripos( $content, '</figure>' );
		}

		if ( false === $end || $end <= $start ) {
			return null;
		}

		// The lightbox button stays a child of the figure: core places it from the figure's box.
		$button = stripos( $content, '<button', $start );
		$tag    = false === $button || $button >= $end ? '' : substr( $content, $button, (int) strpos( $content . '>', '>', $button ) - $button );
		if ( false !== $button && str_contains( $tag, 'lightbox-trigger' ) ) {
			$end = $button;
		}

		if ( '' === trim( substr( $content, $start, $end - $start ) ) ) {
			return null;
		}

		return substr( $content, 0, $start )
			. '<div class="' . self::WRAPPER . '">' . substr( $content, $start, $end - $start ) . $label . '</div>'
			. substr( $content, $end );
	}
}
