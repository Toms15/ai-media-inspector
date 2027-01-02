<?php
/**
 * Uploads generated images as attachments in integration tests.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use ArrayObject;
use Imprinta\Tests\Fixtures\FixtureFactory as F;

/**
 * Uploads tiny generated images as attachments, and removes their files
 * afterwards. For tests that extend WP_UnitTestCase.
 */
trait UploadsImages {

	/**
	 * A JPEG whose APP1 segment claims more bytes than the file has.
	 */
	protected const CORRUPT = "\xFF\xD8\xFF\xE1\xFF\xFFExif\0\0";

	/**
	 * Files written into the uploads directory by a test.
	 *
	 * @var list<string>
	 */
	private array $written = array();

	/**
	 * Deletes the files the test uploaded and the fixtures it generated.
	 */
	private function remove_uploads(): void {
		foreach ( $this->written as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test cleanup.
			}
		}
		$this->written = array();
		F::remove_files();
	}

	/**
	 * Records every `imprinta_analysis_saved` from now on: the attachment, the
	 * new and the earlier data, and what the function returned at that moment.
	 *
	 * @return ArrayObject<int, array{int, array<string, mixed>, array<string, mixed>|null, array<string, mixed>|null}>
	 */
	private function record_saves(): ArrayObject {
		/**
		 * What was recorded.
		 *
		 * @var ArrayObject<int, array{int, array<string, mixed>, array<string, mixed>|null, array<string, mixed>|null}> $saves
		 */
		$saves = new ArrayObject();
		add_action(
			'imprinta_analysis_saved',
			/**
			 * Records one call.
			 *
			 * @param int                       $id       Attachment ID.
			 * @param array<string, mixed>      $analysis New data.
			 * @param array<string, mixed>|null $earlier  Earlier data.
			 */
			static function ( int $id, array $analysis, ?array $earlier ) use ( $saves ): void {
				$saves->append( array( $id, $analysis, $earlier, imprinta_get_analysis( $id ) ) );
			},
			10,
			3
		);

		return $saves;
	}

	/**
	 * A tiny JPEG, with an XMP Digital Source Type when $dst_code is given.
	 *
	 * @param string|null $dst_code Digital Source Type code.
	 */
	private static function jpeg( ?string $dst_code = null ): string {
		$frame = F::segment( 0xC0, "\x08" . pack( 'nn', 1, 1 ) . "\x01\x01\x11\x00" );

		return null === $dst_code ? F::jpeg( $frame ) : F::jpeg( F::jpeg_xmp( F::xmp( $dst_code ) ), $frame );
	}

	/**
	 * Uploads a file as an image attachment; the upload analyses it.
	 *
	 * @param string      $name  File name.
	 * @param string|null $bytes Content; a plain JPEG when null.
	 */
	private function upload( string $name, ?string $bytes = null ): int {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$source = F::file( $bytes ?? self::jpeg() );
		$named  = dirname( $source ) . '/' . $name;
		rename( $source, $named ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Test fixture.
		$id = self::factory()->attachment->create_upload_object( $named );
		$this->assertIsInt( $id );
		if ( is_file( $named ) ) {
			unlink( $named ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
		}
		$this->written[] = (string) get_attached_file( $id );

		return $id;
	}
}
