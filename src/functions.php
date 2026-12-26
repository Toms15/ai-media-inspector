<?php
/**
 * Public PHP API for themes.
 *
 * @package Imprinta
 */

declare(strict_types=1);

use Imprinta\Frontend\Label;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\SettingsStore;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'imprinta_get_status' ) ) {
	/**
	 * The Effective status code of an image: `generated`, `edited`, `review`,
	 * `no_marker`, `provisional`, `unsupported`, `error`, `not_scanned` or
	 * `not_ai` (only ever declared by a person). `not_scanned` for anything
	 * that is not an image attachment. `no_marker` never means "not AI".
	 *
	 * @param int $id Attachment ID.
	 */
	function imprinta_get_status( int $id ): string {
		return ( new Label( new AnalysisRepository(), new SettingsStore() ) )->status( $id )->value;
	}
}

if ( ! function_exists( 'imprinta_get_label' ) ) {
	/**
	 * The Label text of an image, plain and unescaped; null unless its
	 * Effective status is `generated` or `edited`. Escape it on output.
	 *
	 * @param int $id Attachment ID.
	 */
	function imprinta_get_label( int $id ): ?string {
		return ( new Label( new AnalysisRepository(), new SettingsStore() ) )->text( $id );
	}
}

if ( ! function_exists( 'imprinta_render_label' ) ) {
	/**
	 * The Label's HTML (filtered by `imprinta_label_html`), '' when the image
	 * gets none.
	 *
	 * @param int $id Attachment ID.
	 */
	function imprinta_render_label( int $id ): string {
		return ( new Label( new AnalysisRepository(), new SettingsStore() ) )->html( $id );
	}
}
