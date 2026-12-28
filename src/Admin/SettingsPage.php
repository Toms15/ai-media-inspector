<?php
/**
 * The Settings tab of Media > AI analysis.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Admin;

use Imprinta\Domain\LabelSize;
use Imprinta\Domain\LabelStyle;
use Imprinta\Domain\Settings;
use Imprinta\Storage\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * The site's settings (`manage_options`, AdminPage), saved by `options.php`
 * through the Settings API: where the Label is added, its texts, its
 * style and size, the minimal stylesheet and the uninstall choice. Per site, also on a network.
 */
final class SettingsPage {

	/**
	 * Builds the page.
	 *
	 * @param SettingsStore $store The site's settings.
	 */
	public function __construct( private readonly SettingsStore $store ) {}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( SettingsStore::class, 'register' ) );
	}

	/**
	 * Prints the Settings tab. Core prints the Settings API notices only on
	 * pages under Settings, so this tab prints them, "Settings saved" included:
	 * `options.php` returns to the form's referer, this tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = $this->store->get();
		$name     = static fn( string $key ): string => SettingsStore::OPTION . '[' . $key . ']';

		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( SettingsStore::GROUP );

		echo '<h2>' . esc_html__( 'Frontend label', 'imprinta-ai-image-provenance' ) . '</h2>';
		echo '<p>' . esc_html__( 'A label is shown only for images that are generated or edited with AI, according to the analysis or to a person’s choice. Images that need review never get one, and the absence of markers never means an image is not AI.', 'imprinta-ai-image-provenance' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$this->checkbox(
			$name( 'auto_label' ),
			'imprinta-auto-label',
			$settings->auto_label,
			__( 'Add the label to images in content', 'imprinta-ai-image-provenance' ),
			__( 'For Image blocks and for images added with the classic editor. The label sits over the image, at the bottom right; captions and links stay as they are. CSS backgrounds, [gallery] shortcodes, other blocks such as Cover or Media & Text, and images printed by the theme in its own way are up to the theme, with imprinta_render_label().', 'imprinta-ai-image-provenance' )
		);
		$this->checkbox(
			$name( 'auto_label_featured' ),
			'imprinta-auto-label-featured',
			$settings->auto_label_featured,
			__( 'Add the label to featured images', 'imprinta-ai-image-provenance' ),
			__( 'Themes often style featured images in their own way, and the element added around the image can change their layout: check your site after turning it on.', 'imprinta-ai-image-provenance' )
		);
		$this->text( $name( 'generated_text' ), 'imprinta-generated-text', $settings->generated_text, __( 'Text for generated images', 'imprinta-ai-image-provenance' ), __( 'Generated with AI', 'imprinta-ai-image-provenance' ) );
		$this->text( $name( 'edited_text' ), 'imprinta-edited-text', $settings->edited_text, __( 'Text for edited images', 'imprinta-ai-image-provenance' ), __( 'Edited with AI', 'imprinta-ai-image-provenance' ) );
		$this->checkbox(
			$name( 'minimal_css' ),
			'imprinta-minimal-css',
			$settings->minimal_css,
			__( 'Load the minimal label style', 'imprinta-ai-image-provenance' ),
			__( 'Turn it off to style the label in the theme.', 'imprinta-ai-image-provenance' )
		);
		$this->select(
			$name( 'label_style' ),
			'imprinta-label-style',
			$settings->label_style->value,
			__( 'Label style', 'imprinta-ai-image-provenance' ),
			array(
				LabelStyle::Dark->value  => __( 'Dark', 'imprinta-ai-image-provenance' ),
				LabelStyle::Light->value => __( 'Light', 'imprinta-ai-image-provenance' ),
			),
			__( 'No effect when the minimal label style is off.', 'imprinta-ai-image-provenance' )
		);
		$this->select(
			$name( 'label_size' ),
			'imprinta-label-size',
			$settings->label_size->value,
			__( 'Label size', 'imprinta-ai-image-provenance' ),
			array(
				LabelSize::Small->value  => __( 'Small', 'imprinta-ai-image-provenance' ),
				LabelSize::Medium->value => __( 'Medium', 'imprinta-ai-image-provenance' ),
				LabelSize::Large->value  => __( 'Large', 'imprinta-ai-image-provenance' ),
			),
			__( 'Small is not recommended on large images: the label must stay clear and recognisable. No effect when the minimal label style is off.', 'imprinta-ai-image-provenance' )
		);
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Marker writing', 'imprinta-ai-image-provenance' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->checkbox(
			$name( 'write_in_place' ),
			'imprinta-write-in-place',
			$settings->write_in_place,
			__( 'Write the AI marker into the image’s own files', 'imprinta-ai-image-provenance' ),
			__( 'Off: adding an AI marker creates a marked copy in the Media Library and never changes the image. On: it writes into the Original file, the -scaled file and every size. No backup is kept and it cannot be undone. Images with C2PA are never written.', 'imprinta-ai-image-provenance' )
		);
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Uninstall', 'imprinta-ai-image-provenance' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$this->checkbox(
			$name( 'delete_data' ),
			'imprinta-delete-data',
			$settings->delete_data,
			__( 'Delete this site’s data when the plugin is deleted', 'imprinta-ai-image-provenance' ),
			__( 'Analyses, manual choices and settings of this site are removed. Off by default: deleting the plugin otherwise keeps them.', 'imprinta-ai-image-provenance' )
		);

		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Prints a checkbox row.
	 *
	 * @param string $name        Field name.
	 * @param string $id          Field ID.
	 * @param bool   $checked     Whether it is on.
	 * @param string $label       Its label.
	 * @param string $description Help text under it.
	 */
	private function checkbox( string $name, string $id, bool $checked, string $label, string $description ): void {
		printf(
			'<tr><th scope="row">%1$s</th><td><label for="%2$s"><input type="checkbox" id="%2$s" name="%3$s" value="1" aria-describedby="%2$s-description"%4$s> %1$s</label><p class="description" id="%2$s-description">%5$s</p></td></tr>',
			esc_html( $label ),
			esc_attr( $id ),
			esc_attr( $name ),
			checked( $checked, true, false ),
			esc_html( $description )
		);
	}

	/**
	 * Prints a select row.
	 *
	 * @param string                $name        Field name.
	 * @param string                $id          Field ID.
	 * @param string                $value       Stored value.
	 * @param string                $label       Its label.
	 * @param array<string, string> $options     Option labels by value.
	 * @param string                $description Help text under it.
	 */
	private function select( string $name, string $id, string $value, string $label, array $options, string $description ): void {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><select id="%1$s" name="%3$s" aria-describedby="%1$s-description">',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $name )
		);
		foreach ( $options as $option => $text ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $value, $option, false ), esc_html( $text ) );
		}
		printf( '</select><p class="description" id="%1$s-description">%2$s</p></td></tr>', esc_attr( $id ), esc_html( $description ) );
	}

	/**
	 * Prints a text row; empty means the translated default, shown as placeholder.
	 *
	 * @param string $name    Field name.
	 * @param string $id      Field ID.
	 * @param string $value   Stored text.
	 * @param string $label   Its label.
	 * @param string $fallback The translated default.
	 */
	private function text( string $name, string $id, string $value, string $label, string $fallback ): void {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="text" class="regular-text" id="%1$s" name="%3$s" value="%4$s" placeholder="%5$s" maxlength="%6$d" aria-describedby="%1$s-description"><p class="description" id="%1$s-description">%7$s</p></td></tr>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( $fallback ),
			absint( Settings::MAX_TEXT_BYTES ),
			/* translators: %s: the default label text. */
			esc_html( sprintf( __( 'Leave empty to use “%s”, translated into the site’s language.', 'imprinta-ai-image-provenance' ), $fallback ) )
		);
	}
}
