<?php
/**
 * Public PHP API for themes and other plugins.
 *
 * @package Imprinta
 */

declare(strict_types=1);

use Imprinta\Frontend\Label;
use Imprinta\Storage\AnalysisData;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\ManualChoices;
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

if ( ! function_exists( 'imprinta_get_analysis' ) ) {
	/**
	 * An image's stored analysis as plain data: statuses, Signals, Manual
	 * choice, Write record and versions. The README documents every key. Null
	 * when there is no analysis or it is not an image attachment. Reads only
	 * what is stored, never the file. Escape every text on output.
	 *
	 * @param int $id Attachment ID.
	 * @return array<string, mixed>|null
	 */
	function imprinta_get_analysis( int $id ): ?array {
		return $id > 0 && wp_attachment_is_image( $id ) ? ( new AnalysisData( new AnalysisRepository() ) )->of( $id ) : null;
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

if ( ! function_exists( 'imprinta_set_manual_choice' ) ) {
	/**
	 * Records a person's Manual choice about an image, as the "AI analysis"
	 * section does. Nothing is stored when an error is returned: invalid
	 * input, or a refusal through `imprinta_allow_manual_choice`. Does not
	 * check capabilities: call it only for a user allowed to edit the image.
	 *
	 * @param int                  $id      Attachment ID of an image.
	 * @param string               $choice  `auto`, `generated`, `edited` or `not_ai`.
	 * @param int                  $user_id Who declares it: an existing user.
	 * @param array<string, mixed> $context Optional values for the filter and the action, never stored:
	 *                                      at most 20 booleans, numbers or texts (8192 bytes each), by lowercase key.
	 * @return true|WP_Error
	 */
	function imprinta_set_manual_choice( int $id, string $choice, int $user_id, array $context = array() ): bool|WP_Error {
		return ( new ManualChoices( new AnalysisRepository() ) )->record( $id, $choice, $user_id, $context );
	}
}
