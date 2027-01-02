<?php
/**
 * Plugin Name: Imprinta e2e: added fields
 * Description: Adds a reason to the "AI analysis" section. Only for media-analysis.spec.js, which turns it on and off.
 * Version: 1.0.0
 *
 * @package Imprinta
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

add_action(
	'imprinta_analysis_section',
	static function ( int $id ): void {
		printf(
			'<label for="e2e-reason-%1$d">Reason</label> <input type="text" id="e2e-reason-%1$d" data-imprinta-context="e2e_reason"> <p>Last reason: %2$s</p>',
			(int) $id,
			esc_html( (string) get_post_meta( $id, '_imprinta_e2e_reason', true ) )
		);
	}
);

add_filter(
	'imprinta_allow_manual_choice',
	static function ( $allowed, int $id, string $choice, array $earlier, int $user_id, array $context ) {
		return 'not_ai' === $choice && '' === ( $context['e2e_reason'] ?? '' ) ? new WP_Error( 'e2e_reason_missing', 'Say why this image is not AI.' ) : $allowed;
	},
	10,
	6
);

add_action(
	'imprinta_manual_choice_saved',
	static function ( int $id, string $choice, array $earlier, int $user_id, DateTimeImmutable $made_at, array $context ): void {
		update_post_meta( $id, '_imprinta_e2e_reason', sanitize_text_field( (string) ( $context['e2e_reason'] ?? '' ) ) );
	},
	10,
	6
);
