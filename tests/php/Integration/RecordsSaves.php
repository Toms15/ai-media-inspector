<?php
/**
 * Records the `imprinta_analysis_saved` action in integration tests.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use ArrayObject;

/**
 * Records what other plugins are told of stored analyses.
 */
trait RecordsSaves {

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
}
