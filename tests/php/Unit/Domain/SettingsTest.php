<?php

declare(strict_types=1);

namespace Imprinta\Tests\Unit\Domain;

use Imprinta\Domain\LabelSize;
use Imprinta\Domain\LabelStyle;
use Imprinta\Domain\Settings;
use PHPUnit\Framework\TestCase;

/**
 * The per-site settings: defaults, the submitted form and the Label texts.
 */
final class SettingsTest extends TestCase {

	public function test_defaults_keep_the_label_and_the_data_deletion_off(): void {
		$expected = array(
			'auto_label'          => false,
			'generated_text'      => '',
			'edited_text'         => '',
			'minimal_css'         => true,
			'delete_data'         => false,
			'write_in_place'      => false,
			'auto_label_featured' => false,
			'label_style'         => 'dark',
			'label_size'          => 'medium',
		);

		$this->assertSame( $expected, ( new Settings() )->to_option() );
		$this->assertSame( $expected, Settings::from_option( false )->to_option(), 'No option stored yet.' );
		$this->assertSame( $expected, Settings::from_option( array( 'auto_label' => 'yes' ) )->to_option(), 'A malformed flag is off.' );
		$this->assertSame(
			$expected,
			Settings::from_option(
				array(
					'label_style' => 'neon',
					'label_size'  => 3,
				)
			)->to_option(),
			'An unknown style or size takes its default.'
		);
	}

	public function test_an_unchecked_box_is_off_in_the_form_but_a_missing_stored_flag_keeps_its_default(): void {
		$this->assertFalse( Settings::from_form( array() )->minimal_css );
		$this->assertTrue( Settings::from_option( array() )->minimal_css );

		$form = Settings::from_form(
			array(
				'auto_label'          => '1',
				'minimal_css'         => '1',
				'delete_data'         => '1',
				'write_in_place'      => '1',
				'auto_label_featured' => '1',
				'label_style'         => 'light',
				'label_size'          => 'small',
			)
		);
		$this->assertTrue( $form->auto_label && $form->minimal_css && $form->delete_data && $form->write_in_place && $form->auto_label_featured );
		$this->assertSame( array( LabelStyle::Light, LabelSize::Small ), array( $form->label_style, $form->label_size ) );
		$this->assertEquals( $form, Settings::from_option( $form->to_option() ), 'What is stored reads back the same.' );
	}

	public function test_label_texts_are_plain_single_line_text_within_their_budget(): void {
		$settings = Settings::from_form(
			array(
				'generated_text' => "  <b>Made</b>\n with\tAI <script>x</script> ",
				'edited_text'    => str_repeat( 'é', 150 ),
			)
		);

		$this->assertSame( 'Made with AI x', $settings->generated_text );
		$this->assertSame( str_repeat( 'é', 100 ), $settings->edited_text, 'Cut at a character boundary.' );
		$this->assertSame( '', Settings::from_form( array( 'edited_text' => array( 'x' ) ) )->edited_text );
	}
}
