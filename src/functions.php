<?php
/**
 * Public PHP API for themes.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

use AiMediaInspector\Frontend\Label;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'aimi_get_status' ) ) {
	/**
	 * The Effective status code of an image: `generated`, `edited`, `review`,
	 * `no_marker`, `provisional`, `unsupported`, `error`, `not_scanned` or
	 * `not_ai` (only ever declared by a person). `not_scanned` for anything
	 * that is not an image attachment. `no_marker` never means "not AI".
	 *
	 * @param int $id Attachment ID.
	 */
	function aimi_get_status( int $id ): string {
		return ( new Label( new AnalysisRepository(), new SettingsStore() ) )->status( $id )->value;
	}
}

if ( ! function_exists( 'aimi_get_label' ) ) {
	/**
	 * The Label text of an image, plain and unescaped; null unless its
	 * Effective status is `generated` or `edited`. Escape it on output.
	 *
	 * @param int $id Attachment ID.
	 */
	function aimi_get_label( int $id ): ?string {
		return ( new Label( new AnalysisRepository(), new SettingsStore() ) )->text( $id );
	}
}

if ( ! function_exists( 'aimi_render_label' ) ) {
	/**
	 * The Label's HTML (filtered by `aimi_label_html`), '' when the image
	 * gets none.
	 *
	 * @param int $id Attachment ID.
	 */
	function aimi_render_label( int $id ): string {
		return ( new Label( new AnalysisRepository(), new SettingsStore() ) )->html( $id );
	}
}
