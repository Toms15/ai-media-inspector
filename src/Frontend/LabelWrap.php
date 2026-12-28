<?php
/**
 * Puts the Label over an image.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Frontend;

use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * The wrapper that holds an image and its Label, and the `aria-describedby`
 * that ties the two for screen readers (#43). Shared by every place where the
 * plugin adds the Label by itself (ADR 0020), so it looks and reads the same.
 */
final class LabelWrap {

	/**
	 * Class of the wrapper around the image and its Label.
	 */
	public const WRAPPER = 'imprinta-label-wrap';

	/**
	 * Alignment classes WordPress puts on an image. The wrapper takes them
	 * over: it now stands where the image stood in the text.
	 */
	private const ALIGNMENTS = array( 'alignleft', 'alignright', 'aligncenter', 'alignnone' );

	/**
	 * Builds the wrapper.
	 *
	 * @param Label $label The Label.
	 */
	public function __construct( private readonly Label $label ) {}

	/**
	 * Whether WordPress is printing a page of the site. `template_redirect`
	 * never fires in the admin, REST, WP-Cron or WP-CLI, so neither the
	 * editor nor an email sent from there counts; feeds do fire it.
	 */
	public static function on_page(): bool {
		return did_action( 'template_redirect' ) > 0 && ! is_feed();
	}

	/**
	 * A `<figure>` with the Label over its image; null when the image gets
	 * none or the markup has no such part.
	 *
	 * @param string $content       The figure's HTML.
	 * @param int    $attachment_id Attachment ID.
	 */
	public function figure( string $content, int $attachment_id ): ?string {
		$parts = $this->parts( $content, $attachment_id );

		return null === $parts ? null : self::insert( $parts[0], $parts[1] );
	}

	/**
	 * An image, alone or inside its link or `<picture>`, wrapped with its
	 * Label; null when the image gets none. The wrapper is a `<span>`, since
	 * the image may sit in a paragraph, where a `<div>` would end it.
	 *
	 * @param string $image         The image's HTML.
	 * @param int    $attachment_id Attachment ID.
	 */
	public function inline( string $image, int $attachment_id ): ?string {
		$parts = $this->parts( $image, $attachment_id );
		if ( null === $parts ) {
			return null;
		}

		$classes = self::WRAPPER;
		$html    = new WP_HTML_Tag_Processor( $parts[0] );
		if ( $html->next_tag( 'IMG' ) ) {
			foreach ( self::ALIGNMENTS as $alignment ) {
				if ( $html->has_class( $alignment ) ) {
					$html->remove_class( $alignment );
					$classes .= ' ' . $alignment;
				}
			}

			if ( self::WRAPPER !== $classes ) {
				self::normalise_class( $html );
			}
		}

		return '<span class="' . esc_attr( $classes ) . '">' . $html->get_updated_html() . $parts[1] . '</span>';
	}

	/**
	 * Rewrites the current tag's `class` with single spaces between the names
	 * and none around them, or drops it when no name is left:
	 * `remove_class()` leaves a leading space on WordPress 6.6.
	 *
	 * @param WP_HTML_Tag_Processor $html At the tag.
	 */
	private static function normalise_class( WP_HTML_Tag_Processor $html ): void {
		$current = $html->get_attribute( 'class' );
		$class   = is_string( $current ) ? trim( (string) preg_replace( '/[ \t\f\r\n]+/', ' ', $current ), ' ' ) : '';
		if ( '' === $class ) {
			$html->remove_attribute( 'class' );
		} else {
			$html->set_attribute( 'class', $class );
		}
	}

	/**
	 * The image's HTML, tied to its Label, and the Label's HTML; null when
	 * the image gets no Label.
	 *
	 * @param string $content       HTML with the image.
	 * @param int    $attachment_id Attachment ID.
	 * @return array{string, string}|null
	 */
	private function parts( string $content, int $attachment_id ): ?array {
		// Unique per render: the same attachment can appear more than once on a page.
		$element_id = wp_unique_id( 'imprinta-label-' );
		$label      = $this->label->html( $attachment_id, $element_id );
		if ( '' === $label ) {
			return null;
		}

		$described = self::has_id( $label, $element_id ) ? self::describe( $content, $element_id ) : null;

		return array( $described ?? $content, $label );
	}

	/**
	 * $content with $element_id added to the `aria-describedby` of the first
	 * image, or of the link around it, after any ids already there; null when
	 * there is no image.
	 *
	 * @param string $content    HTML with the image.
	 * @param string $element_id The Label element's id.
	 */
	private static function describe( string $content, string $element_id ): ?string {
		$html    = new WP_HTML_Tag_Processor( $content );
		$in_link = false;
		while ( $html->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			if ( 'A' === $html->get_tag() ) {
				$in_link = ! $html->is_tag_closer() && $html->set_bookmark( 'imprinta-link' );
				continue;
			}

			if ( 'IMG' !== $html->get_tag() ) {
				continue;
			}

			// A link that holds the image gets the description; the image does not, so it is not read twice.
			if ( $in_link && ! $html->seek( 'imprinta-link' ) ) {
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
	 * Whether an element in $label carries $element_id. An `imprinta_label_html`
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
