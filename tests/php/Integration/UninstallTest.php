<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Analysis\SignaturePass;
use Imprinta\Domain\Analysis;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\Status;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\SettingsStore;
use Imprinta\Storage\Uninstaller;
use DateTimeImmutable;
use WP_UnitTestCase;

/**
 * `uninstall.php`: a site's data goes only with its explicit option on, on
 * every site of a network.
 */
final class UninstallTest extends WP_UnitTestCase {

	public function test_data_stays_unless_the_site_asked_for_its_removal(): void {
		$id = $this->site_with_data( false );

		$this->uninstall();

		$this->assertSame( 'generated', get_post_meta( $id, '_imprinta_held', true ) );
		$this->assertSame( 'edited', get_post_meta( $id, '_imprinta_manual_choice', true ) );
		foreach ( Uninstaller::OPTIONS as $option ) {
			$this->assertNotFalse( get_option( $option ), $option );
		}
		$this->assertFalse( wp_next_scheduled( SignaturePass::HOOK, array( $id ) ), 'Pending checks go in any case.' );
	}

	public function test_the_option_removes_every_imprinta_key_and_option(): void {
		$id = $this->site_with_data( true );
		add_post_meta( $id, '_other_plugin', 'kept' );
		$this->assertSame( '["Midjourney"]', get_post_meta( $id, '_imprinta_ai_tools', true ) );

		$this->uninstall();

		$meta = get_post_meta( $id );
		$this->assertIsArray( $meta );
		$this->assertSame( array(), preg_grep( '/^_imprinta_/', array_keys( $meta ) ), 'No key is left behind.' );
		$this->assertSame( 'kept', get_post_meta( $id, '_other_plugin', true ) );
		foreach ( Uninstaller::OPTIONS as $option ) {
			wp_cache_delete( $option, 'options' );
			$this->assertFalse( get_option( $option ), $option );
		}
		$this->assertFalse( wp_next_scheduled( SignaturePass::HOOK, array( $id ) ) );
	}

	public function test_each_site_of_a_network_follows_its_own_option(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$kept = $this->site_with_data( false );

		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$removed = $this->site_with_data( true );
		restore_current_blog();

		$this->uninstall();

		$this->assertSame( 'generated', get_post_meta( $kept, '_imprinta_held', true ), 'The main site kept its data.' );
		$this->assertNotFalse( get_option( SettingsStore::OPTION ) );

		switch_to_blog( $site );
		$this->assertSame( '', get_post_meta( $removed, '_imprinta_status', true ) );
		$this->assertFalse( get_option( SettingsStore::OPTION ) );
		restore_current_blog();
	}

	/**
	 * Gives the current site an analysed image with a Manual choice, every
	 * hidden key, a scan job and lock, a pending signature check and the
	 * uninstall option; returns the image's ID.
	 *
	 * @param bool $delete_data The site's uninstall option.
	 */
	private function site_with_data( bool $delete_data ): int {
		$repository = new AnalysisRepository();
		$id         = self::factory()->attachment->create_object(
			array(
				'file'           => 'uninstall-' . wp_generate_password( 6, false ) . '.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$result     = new DetectionResult( Status::Generated, array(), null, null, C2paPresence::None, SignatureState::Unsigned, '0.1.0', ai_tools: array( 'Midjourney' ) );
		$analysis   = new Analysis( $result, 'x.jpg', null, new DateTimeImmutable(), true, true, Status::Generated );
		$repository->save( $id, $analysis->failed( 'Missing', new DateTimeImmutable() ) );
		$repository->save_manual_choice( $id, ManualChoice::Edited, 1 );
		$repository->set_awaits_source_image( $id, true );
		update_post_meta( $id, AnalysisRepository::SIGNATURE_PASS, SignaturePass::PENDING );

		update_option( SettingsStore::OPTION, array( 'delete_data' => $delete_data ) );
		update_option( 'imprinta_scan_job', array( 'state' => 'paused' ), false );
		update_option( 'imprinta_scan_lock', 'token|0', false );
		update_option( 'imprinta_scan_one_off', array( 'in_progress' => $id ), false );
		wp_schedule_single_event( time(), SignaturePass::HOOK, array( $id ) );

		return $id;
	}

	/**
	 * Runs `uninstall.php` as WordPress does when the plugin is deleted.
	 */
	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'imprinta-ai-image-provenance/imprinta-ai-image-provenance.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, set as uninstall_plugin() does.
		}

		require dirname( __DIR__, 3 ) . '/uninstall.php';
	}
}
