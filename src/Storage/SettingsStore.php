<?php
/**
 * Stores the plugin's settings in a per-site option.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Storage;

use Imprinta\Domain\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The `imprinta_settings` option. A site option on a network would be shared by
 * every site; this one is per site, uninstall choice included (decision 6
 * in #1).
 */
final class SettingsStore {

	public const OPTION = 'imprinta_settings';

	/**
	 * Settings API group, used by the settings form.
	 */
	public const GROUP = 'imprinta_settings';

	/**
	 * Registers the option with the Settings API, so `options.php` saves it
	 * through the sanitizer and only for `manage_options`.
	 */
	public static function register(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'default'           => ( new Settings() )->to_option(),
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * The submitted form as the option to store. `options.php` has already
	 * unslashed it.
	 *
	 * @param mixed $input Submitted values.
	 * @return array{auto_label: bool, generated_text: string, edited_text: string, minimal_css: bool, delete_data: bool, write_in_place: bool, auto_label_featured: bool, label_style: string, label_size: string}
	 */
	public static function sanitize( mixed $input ): array {
		return Settings::from_form( $input )->to_option();
	}

	/**
	 * The current site's settings.
	 */
	public function get(): Settings {
		return Settings::from_option( get_option( self::OPTION, array() ) );
	}
}
