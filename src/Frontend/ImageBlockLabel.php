<?php
/**
 * Adds the Label to core Image blocks.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Frontend;

use AiMediaInspector\Storage\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * When the site turns it on (off by default), puts the Label over the image
 * of a core Image block, at the bottom right. The image and its link go into
 * a wrapper that also holds the Label; the `figcaption` stays outside it, so
 * the caption and the link are kept as they are (decision 7 in #1). Images
 * in a Gallery are core Image blocks too and get the Label the same way; the
 * stylesheet keeps the tile layout and moves the Label to the top right when
 * the Gallery lays a caption over the image. A block whose HTML already holds
 * the wrapper is left alone, so the Label is never added twice. CSS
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

		$label = $this->label->html( $id );
		if ( '' === $label ) {
			return $content;
		}

		return self::insert( $content, $label ) ?? $content;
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
