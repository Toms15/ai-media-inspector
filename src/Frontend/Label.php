<?php
/**
 * The frontend Label of an image.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Frontend;

use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The notice shown for an image whose Effective status is `generated` or
 * `edited` (GLOSSARY.md). Never for `review`, never for `provisional`, never
 * for an automatic status that found nothing: only a person can say an image
 * is not AI. Behind `aimi_get_label()` and `aimi_render_label()`.
 */
final class Label {

	/**
	 * Style handle of the minimal stylesheet.
	 */
	public const STYLE = 'aimi-label';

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
		$status = $this->status( $attachment_id );
		if ( ! EffectiveStatus::is_labelled( $status ) ) {
			return null;
		}

		$settings = $this->settings->get();
		$custom   = EffectiveStatus::Generated === $status ? $settings->generated_text : $settings->edited_text;
		if ( '' !== $custom ) {
			return $custom;
		}

		return EffectiveStatus::Generated === $status
			? __( 'Generated with AI', 'ai-media-inspector' )
			: __( 'Edited with AI', 'ai-media-inspector' );
	}

	/**
	 * The Label's HTML, '' when the image gets none. Loads the minimal
	 * stylesheet when the site keeps it on.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function html( int $attachment_id ): string {
		$text = $this->text( $attachment_id );
		if ( null === $text ) {
			return '';
		}

		$status = $this->status( $attachment_id );
		$html   = sprintf(
			'<span class="aimi-label aimi-label--%1$s">%2$s</span>',
			esc_attr( $status->value ),
			esc_html( $text )
		);

		/**
		 * Filters the Label's HTML. Return '' to show no Label.
		 *
		 * @param string $html          The Label's HTML, escaped.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $status        Effective status: `generated` or `edited`.
		 * @param string $text          The Label text, unescaped.
		 */
		$html = apply_filters( 'aimi_label_html', $html, $attachment_id, $status->value, $text );
		$html = is_string( $html ) ? $html : '';

		if ( '' !== $html && $this->settings->get()->minimal_css ) {
			wp_enqueue_style( self::STYLE, plugins_url( 'assets/css/label.css', PLUGIN_FILE ), array(), VERSION );
		}

		return $html;
	}
}
