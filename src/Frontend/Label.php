<?php
/**
 * The frontend Label of an image.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Frontend;

use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\LabelSize;
use Imprinta\Domain\LabelStyle;
use Imprinta\Domain\Settings;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\SettingsStore;
use WP_HTML_Tag_Processor;

use const Imprinta\PLUGIN_FILE;
use const Imprinta\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The notice shown for an image whose Effective status is `generated` or
 * `edited` (GLOSSARY.md). Never for `review`, never for `provisional`, never
 * for an automatic status that found nothing: only a person can say an image
 * is not AI. Behind `imprinta_get_label()` and `imprinta_render_label()`.
 */
final class Label {

	/**
	 * Style handle of the minimal stylesheet.
	 */
	public const STYLE = 'imprinta-label';

	/**
	 * Builds the Label.
	 *
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 * @param SettingsStore      $settings   The site's settings.
	 */
	public function __construct(
		private readonly AnalysisRepository $repository,
		private readonly SettingsStore $settings,
	) {}

	/**
	 * The Effective status of an attachment: `not_scanned` for anything that
	 * is not an image attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function status( int $attachment_id ): EffectiveStatus {
		if ( $attachment_id < 1 || ! wp_attachment_is_image( $attachment_id ) ) {
			return EffectiveStatus::NotScanned;
		}

		return $this->repository->effective_status( $attachment_id );
	}

	/**
	 * The Label text, plain and unescaped, or null when the image gets none.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function text( int $attachment_id ): ?string {
		return $this->text_for( $this->status( $attachment_id ), $attachment_id );
	}

	/**
	 * The Label's HTML, '' when the image gets none. Loads the minimal
	 * stylesheet when the site keeps it on.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $element_id    HTML id for the Label element, or '' for none.
	 */
	public function html( int $attachment_id, string $element_id = '' ): string {
		$status = $this->status( $attachment_id );
		$text   = $this->text_for( $status, $attachment_id );
		if ( null === $text ) {
			return '';
		}

		$settings = $this->settings->get();
		$html     = sprintf(
			'<span%1$s class="imprinta-label imprinta-label--%2$s imprinta-label--%3$s imprinta-label--%4$s">%5$s</span>',
			'' === $element_id ? '' : ' id="' . esc_attr( $element_id ) . '"',
			esc_attr( $status->value ),
			esc_attr( $settings->label_style->value ),
			esc_attr( $settings->label_size->value ),
			esc_html( $text )
		);

		/**
		 * Filters the Label's HTML. Return '' to show no Label. The result is
		 * printed as is: a callback must return escaped HTML, for example
		 * with `esc_html( $text )`, never `$text` raw. Where the plugin adds
		 * the Label by itself, the HTML carries an `id` that ties the Label
		 * to its image for screen readers: keep it, for example by changing
		 * $html with `WP_HTML_Tag_Processor`; a Label rebuilt without it is
		 * shown but not tied. The first element with the class
		 * `imprinta-label` gets the status, style or size class when it has
		 * none of that kind: one the callback picked on purpose is kept.
		 * HTML without `imprinta-label` stays as returned.
		 *
		 * @param string $html          The Label's HTML, escaped, with an `id` where the plugin adds it by itself.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $status        Effective status: `generated` or `edited`.
		 * @param string $text          The Label text, unescaped.
		 */
		$html = apply_filters( 'imprinta_label_html', $html, $attachment_id, $status->value, $text );
		$html = is_string( $html ) ? $html : '';

		if ( '' !== $html ) {
			$html = self::with_classes( $html, $status, $settings );
		}

		if ( '' !== $html && $settings->minimal_css ) {
			wp_enqueue_style( self::STYLE, plugins_url( 'assets/css/label.css', PLUGIN_FILE ), array(), VERSION );
		}

		return $html;
	}

	/**
	 * The filtered HTML, with the status, style and size classes its first
	 * `imprinta-label` element has none of. A class of the same kind that the
	 * filter picked is kept.
	 *
	 * @param string          $html     The filtered HTML.
	 * @param EffectiveStatus $status   Effective status.
	 * @param Settings        $settings The site's settings.
	 */
	private static function with_classes( string $html, EffectiveStatus $status, Settings $settings ): string {
		$tags = new WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag( array( 'class_name' => 'imprinta-label' ) ) ) {
			return $html;
		}

		$kinds = array(
			array( $status, array( EffectiveStatus::Generated, EffectiveStatus::Edited ) ),
			array( $settings->label_style, LabelStyle::cases() ),
			array( $settings->label_size, LabelSize::cases() ),
		);
		foreach ( $kinds as list( $wanted, $kind ) ) {
			foreach ( $kind as $case ) {
				if ( $tags->has_class( 'imprinta-label--' . $case->value ) ) {
					continue 2;
				}
			}
			$tags->add_class( 'imprinta-label--' . $wanted->value );
		}

		return $tags->get_updated_html();
	}

	/**
	 * The Label text for an Effective status, or null when it gets none. An
	 * image marked with "name the AI system" checked gets "Generated with
	 * {name}" or "Edited with {name}" instead of the site's text (ADR 0018):
	 * this changes the text, never whether there is a Label.
	 *
	 * @param EffectiveStatus $status        Effective status.
	 * @param int             $attachment_id Attachment ID.
	 */
	private function text_for( EffectiveStatus $status, int $attachment_id ): ?string {
		if ( ! EffectiveStatus::is_labelled( $status ) ) {
			return null;
		}

		$record = $this->repository->write_record( $attachment_id );
		if ( null !== $record && $record->names_system && null !== $record->ai_system ) {
			return EffectiveStatus::Generated === $status
				/* translators: %s: name of the AI system, such as an image generator. */
				? sprintf( __( 'Generated with %s', 'imprinta-ai-image-provenance' ), $record->ai_system )
				/* translators: %s: name of the AI system, such as an image editor. */
				: sprintf( __( 'Edited with %s', 'imprinta-ai-image-provenance' ), $record->ai_system );
		}

		$settings = $this->settings->get();
		$custom   = EffectiveStatus::Generated === $status ? $settings->generated_text : $settings->edited_text;
		if ( '' !== $custom ) {
			return $custom;
		}

		return EffectiveStatus::Generated === $status
			? __( 'Generated with AI', 'imprinta-ai-image-provenance' )
			: __( 'Edited with AI', 'imprinta-ai-image-provenance' );
	}
}
