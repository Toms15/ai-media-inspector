<?php
/**
 * Stores the images that crashed a one-off run.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * The image a one-off run (`wp aimi scan --ids`) is analysing and those that
 * crashed the runs before it, in one site option that is not autoloaded. Such
 * a run has no stored job to keep them in, and leaves the page's job alone
 * (ADR 0006). Read and written only under the scan lock.
 */
final class OneOffRunStore {

	public const OPTION = 'aimi_scan_one_off';

	/**
	 * The images that crashed the runs since the last one that ended. The
	 * one still in progress is among them: its run died.
	 *
	 * @return list<int>
	 */
	public function crashed(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$value = get_option( self::OPTION );
		if ( ! is_array( $value ) ) {
			return array();
		}

		$ids = is_array( $value['crashed'] ?? null ) ? $value['crashed'] : array();

		$ids[] = $value['in_progress'] ?? 0;

		return array_values( array_unique( array_filter( $ids, static fn( mixed $id ): bool => is_int( $id ) && $id > 0 ) ) );
	}

	/**
	 * Stores the image in progress and those that crashed earlier runs.
	 *
	 * @param int   $in_progress Attachment about to be analysed, or 0 for none.
	 * @param int[] $crashed     Attachments that crashed earlier runs.
	 *
	 * @phpstan-param list<int> $crashed
	 */
	public function save( int $in_progress, array $crashed ): void {
		update_option(
			self::OPTION,
			array(
				'in_progress' => $in_progress,
				'crashed'     => $crashed,
			),
			false
		);
	}

	/**
	 * Forgets them: a run ended.
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}
}
