<?php
/**
 * The plugin's per-site settings.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What a site's administrator chose: whether images in content and featured
 * images get the Label (ADR 0020), the Label texts, its style and size, whether
 * the minimal stylesheet loads, whether Marker writing writes into the image's
 * own files (ADR 0018), and whether the plugin's data is deleted on uninstall.
 * Stored per site, also on a network (decision 6 in #1). An empty text means
 * "the translated default".
 */
final class Settings {

	/**
	 * Longest Label text kept, in bytes.
	 */
	public const MAX_TEXT_BYTES = 200;

	/**
	 * Builds the settings.
	 *
	 * @param bool       $auto_label          Add the Label to images in content: core Image blocks and classic-editor images.
	 * @param string     $generated_text      Label text for `generated`; '' for the default.
	 * @param string     $edited_text         Label text for `edited`; '' for the default.
	 * @param bool       $minimal_css         Load the minimal Label stylesheet.
	 * @param bool       $delete_data         Delete the plugin's data on uninstall.
	 * @param bool       $write_in_place      Marker writing writes into the image's own files instead of a Marked copy.
	 * @param bool       $auto_label_featured Add the Label to featured images.
	 * @param LabelStyle $label_style         Colours of the Label in the minimal stylesheet.
	 * @param LabelSize  $label_size          Text size of the Label in the minimal stylesheet.
	 */
	public function __construct(
		public readonly bool $auto_label = false,
		string $generated_text = '',
		string $edited_text = '',
		public readonly bool $minimal_css = true,
		public readonly bool $delete_data = false,
		public readonly bool $write_in_place = false,
		public readonly bool $auto_label_featured = false,
		public readonly LabelStyle $label_style = LabelStyle::Dark,
		public readonly LabelSize $label_size = LabelSize::Medium,
	) {
		$this->generated_text = self::text( $generated_text );
		$this->edited_text    = self::text( $edited_text );
	}

	/**
	 * Label text for `generated`; '' for the default.
	 *
	 * @var string
	 */
	public readonly string $generated_text;

	/**
	 * Label text for `edited`; '' for the default.
	 *
	 * @var string
	 */
	public readonly string $edited_text;

	/**
	 * The settings as stored: a missing or malformed value takes its default.
	 *
	 * @param mixed $stored The stored option.
	 */
	public static function from_option( mixed $stored ): self {
		$stored   = is_array( $stored ) ? $stored : array();
		$defaults = new self();

		return new self(
			self::flag( $stored['auto_label'] ?? $defaults->auto_label ),
			is_string( $stored['generated_text'] ?? null ) ? $stored['generated_text'] : '',
			is_string( $stored['edited_text'] ?? null ) ? $stored['edited_text'] : '',
			self::flag( $stored['minimal_css'] ?? $defaults->minimal_css ),
			self::flag( $stored['delete_data'] ?? $defaults->delete_data ),
			self::flag( $stored['write_in_place'] ?? $defaults->write_in_place ),
			self::flag( $stored['auto_label_featured'] ?? $defaults->auto_label_featured ),
			LabelStyle::from_value( $stored['label_style'] ?? null ),
			LabelSize::from_value( $stored['label_size'] ?? null ),
		);
	}

	/**
	 * The settings as the form sent them: an unchecked box is not sent, so a
	 * missing flag is off.
	 *
	 * @param mixed $input The submitted values.
	 */
	public static function from_form( mixed $input ): self {
		$input = is_array( $input ) ? $input : array();

		return new self(
			self::flag( $input['auto_label'] ?? false ),
			is_string( $input['generated_text'] ?? null ) ? $input['generated_text'] : '',
			is_string( $input['edited_text'] ?? null ) ? $input['edited_text'] : '',
			self::flag( $input['minimal_css'] ?? false ),
			self::flag( $input['delete_data'] ?? false ),
			self::flag( $input['write_in_place'] ?? false ),
			self::flag( $input['auto_label_featured'] ?? false ),
			LabelStyle::from_value( $input['label_style'] ?? null ),
			LabelSize::from_value( $input['label_size'] ?? null ),
		);
	}

	/**
	 * The settings as they are stored.
	 *
	 * @return array{auto_label: bool, generated_text: string, edited_text: string, minimal_css: bool, delete_data: bool, write_in_place: bool, auto_label_featured: bool, label_style: string, label_size: string}
	 */
	public function to_option(): array {
		return array(
			'auto_label'          => $this->auto_label,
			'generated_text'      => $this->generated_text,
			'edited_text'         => $this->edited_text,
			'minimal_css'         => $this->minimal_css,
			'delete_data'         => $this->delete_data,
			'write_in_place'      => $this->write_in_place,
			'auto_label_featured' => $this->auto_label_featured,
			'label_style'         => $this->label_style->value,
			'label_size'          => $this->label_size->value,
		);
	}

	/**
	 * A checkbox or stored flag as a boolean: only true, 1 and '1' are on.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function flag( mixed $value ): bool {
		return true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * A Label text as plain, single-line text within its byte budget.
	 *
	 * @param string $text Raw text.
	 */
	private static function text( string $text ): string {
		$text = strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- src/Domain never calls WordPress; the text is escaped on output anyway.
		$text = trim( (string) preg_replace( '/\s+/u', ' ', BoundedText::cut( $text, self::MAX_TEXT_BYTES * 2 ) ) );

		return trim( BoundedText::cut( $text, self::MAX_TEXT_BYTES ) );
	}
}
