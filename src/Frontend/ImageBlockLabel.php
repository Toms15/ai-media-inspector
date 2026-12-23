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
 * the wrapper is left alone, so the Label is never added twice. The Label
 * stays page text and also describes the image: its id goes into the
 * `aria-describedby` of the image, or of the link around it, which is the
 * element that takes focus (#43). The `alt` is the author's and stays as it
 * is, so the text is never in it. Images from the classic editor are for
 * ContentImageLabel, featured images for FeaturedImageLabel (ADR 0020).
 */
final class ImageBlockLabel {

	/**
	 * Builds the filter.
	 *
	 * @param LabelWrap     $wrap     Puts the Label over an image.
	 * @param SettingsStore $settings The site's settings.
	 */
	public function __construct(
		private readonly LabelWrap $wrap,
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
		if ( ! is_string( $content ) || ! is_array( $block ) || str_contains( $content, 'class="' . LabelWrap::WRAPPER . '"' ) ) {
			return $content;
		}

		$id = is_array( $block['attrs'] ?? null ) ? ( $block['attrs']['id'] ?? 0 ) : 0;
		if ( ! is_int( $id ) || $id < 1 || ! $this->settings->get()->auto_label ) {
			return $content;
		}

		return $this->wrap->figure( $content, $id ) ?? $content;
	}
}
