<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use DateTimeImmutable;
use Imprinta\Analysis\Analyzer;
use Imprinta\Detection\PhpDetector;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Tests\Fixtures\FixtureFactory as F;
use WP_UnitTestCase;

use const Imprinta\VERSION;

/**
 * The public function and action about an image's stored analysis. The changes
 * without a new read are tested where their flows are: SignaturePassTest,
 * UploadAnalysisTest, RewrittenUploadTest and MarkerWritingTest.
 */
final class AnalysisDataTest extends WP_UnitTestCase {

	use RecordsSaves;
	use UploadsImages;

	public function tear_down(): void {
		$this->remove_uploads();
		parent::tear_down();
	}

	public function test_the_function_returns_every_documented_value(): void {
		$user = self::factory()->user->create();
		$id   = $this->upload( 'ai.jpg', self::generated() );

		$data = imprinta_get_analysis( $id );

		$this->assertIsArray( $data );
		$this->assertInstanceOf( DateTimeImmutable::class, $data['analysed_at'] );
		unset( $data['analysed_at'] );
		$this->assertSame(
			array(
				'detected_status'    => 'generated',
				'effective_status'   => 'generated',
				'provisional'        => false,
				'error'              => null,
				'signature_state'    => 'unsigned',
				'ingredient_failure' => false,
				'signals'            => array(
					array(
						'kind'       => 'digital_source_type',
						'value'      => F::DST_URI . 'trainedAlgorithmicMedia',
						'container'  => 'xmp',
						'confidence' => 'high',
						'scope'      => 'active',
						'field'      => null,
					),
				),
				'manual_choice'      => array(
					'choice'  => 'auto',
					'user_id' => null,
					'made_at' => null,
				),
				'write_record'       => null,
				'versions'           => array(
					'detector' => VERSION,
					'rules'    => PhpDetector::RULES_VERSION,
					'verifier' => null,
				),
			),
			$data
		);

		imprinta_set_manual_choice( $id, 'not_ai', $user );
		$data = imprinta_get_analysis( $id );
		$this->assertSame( array( 'generated', 'not_ai' ), array( $data['detected_status'] ?? null, $data['effective_status'] ?? null ) );
		$made = ( new AnalysisRepository() )->manual_choice( $id )->made_at;
		$this->assertNotNull( $made );
		$this->assertEquals(
			array(
				'choice'  => 'not_ai',
				'user_id' => $user,
				'made_at' => $made,
			),
			$data['manual_choice'] ?? null
		);
	}

	public function test_the_function_returns_null_without_an_analysis_or_an_image(): void {
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'never.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		foreach ( AnalysisRepository::META_KEYS as $key ) {
			delete_post_meta( $image, $key );
		}

		foreach ( array( $image, self::factory()->post->create(), 0, -1, 999999 ) as $id ) {
			$this->assertNull( imprinta_get_analysis( $id ) );
		}
	}

	public function test_the_action_fires_once_per_analysis_with_the_new_and_the_earlier_data(): void {
		$saves = $this->record_saves();
		$id    = $this->upload( 'ai.jpg', self::generated() );

		$this->assertCount( 1, $saves, 'One upload, one Analysis.' );
		[ $saved, $first, $earlier, $stored ] = $saves->getArrayCopy()[0];
		$this->assertSame( $id, $saved );
		$this->assertSame( 'generated', $first['detected_status'] );
		$this->assertNull( $earlier, 'There was no analysis before.' );
		$this->assertEquals( $first, $stored, 'Already stored when the action fires.' );

		Analyzer::create()->analyse( $id, verify: true );

		$this->assertCount( 2, $saves, 'Also when the result is the same.' );
		[ , $again, $earlier ] = $saves->getArrayCopy()[1];
		$this->assertEquals( $first, $earlier );
		$this->assertEquals( imprinta_get_analysis( $id ), $again );
	}

	public function test_a_callback_that_throws_stops_neither_the_upload_nor_the_analysis(): void {
		add_filter( 'wp_trigger_error_trigger_error', '__return_false' );
		add_action(
			'imprinta_analysis_saved',
			static function (): void {
				throw new \RuntimeException( 'Broken plugin' );
			}
		);

		$id = $this->upload( 'ai.jpg', self::generated() );

		$this->assertSame( 'generated', Analyzer::create()->analyse( $id )->result->status->value );
		$this->assertSame( 'generated', imprinta_get_status( $id ) );
	}

	/**
	 * A tiny JPEG whose XMP says it was generated, with the Exif core expects.
	 */
	private static function generated(): string {
		return F::jpeg( F::jpeg_exif( F::tiff( 'Camera' ) ), F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ), F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" ) );
	}
}
