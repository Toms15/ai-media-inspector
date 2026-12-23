<?php
/**
 * Adds the Label to featured images.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Frontend;

use AiMediaInspector\Storage\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * When the site turns it on (its own setting, off by default), puts the Label
 * over featured images, through `post_thumbnail_html` (ADR 0020). That filter
 * also covers the Post Featured Image block, whose link is added afterwards:
 * once the block is complete, the wrapper moves around the link, and the link
 * gets the description, as on the core Image block. A link a classic theme
 * prints around its featured image is out of reach: there the image itself is
 * described. A Cover block prints a featured image as a background: no Label.
 */
final class FeaturedImageLabel {

	/**
	 * The last featured image that got a Label: its HTML with and without it,
	 * and its attachment ID.
	 *
	 * @var array{string, string, int}|null
	 */
	private ?array $last = null;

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
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'post_thumbnail_html', array( $this, 'thumbnail' ), 20, 3 );
		add_filter( 'render_block_core/post-featured-image', array( $this, 'block' ), 20 );
	}

	/**
	 * The featured image with its Label.
	 *
	 * @param string|mixed $html          The image's HTML.
	 * @param int|mixed    $post_id       The post.
	 * @param int|mixed    $attachment_id The featured image.
	 * @return string|mixed
	 */
	public function thumbnail( $html, $post_id, $attachment_id ) {
		if ( ! is_string( $html ) || ! is_int( $attachment_id ) || ! str_contains( $html, '<img' )
			|| str_contains( $html, LabelWrap::WRAPPER ) || str_contains( $html, 'wp-block-cover__image-background' )
			|| ! LabelWrap::on_page() || ! $this->settings->get()->auto_label_featured ) {
			return $html;
		}

		$labelled = $this->wrap->inline( $html, $attachment_id );
		if ( null === $labelled ) {
			return $html;
		}

		$this->last = array( $labelled, $html, $attachment_id );

		return $labelled;
	}

	/**
	 * The Post Featured Image block with the wrapper around all of its
	 * figure: the image, its overlay and its link.
	 *
	 * @param string|mixed $content The block's HTML.
	 * @return string|mixed
	 */
	public function block( $content ) {
		if ( ! is_string( $content ) || null === $this->last || ! str_contains( $content, $this->last[0] ) ) {
			return $content;
		}

		[ $labelled, $html, $attachment_id ] = $this->last;

		return $this->wrap->figure( str_replace( $labelled, $html, $content ), $attachment_id ) ?? $content;
	}
}
