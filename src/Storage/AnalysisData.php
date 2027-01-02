<?php
/**
 * An image's stored analysis as plain data, for other plugins.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Storage;

use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\Signal;
use Imprinta\Domain\WriteRecord;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The public shape of what is stored about an image, documented in the
 * README: what `imprinta_get_analysis()` returns and what the
 * `imprinta_analysis_saved` action passes. Only bounded, stored values: no
 * prompt and no raw metadata. Adding a key is safe; renaming or removing one
 * breaks other plugins.
 *
 * @phpstan-type Data array{
 *     detected_status: string,
 *     effective_status: string,
 *     provisional: bool,
 *     error: string|null,
 *     analysed_at: \DateTimeImmutable,
 *     signature_state: string,
 *     ingredient_failure: bool,
 *     signals: list<array{kind: string, value: string, container: string, confidence: string, scope: string, field: string|null}>,
 *     manual_choice: array{choice: string, user_id: int|null, made_at: \DateTimeImmutable|null},
 *     write_record: array{origin: string, mode: string, user_id: int, made_at: \DateTimeImmutable, ai_system: string|null, names_system: bool}|null,
 *     versions: array{detector: string, rules: string|null, verifier: string|null}
 * }
 */
final class AnalysisData {

	/**
	 * Builds the reader.
	 *
	 * @param AnalysisRepository $repository Stored Analyses.
	 */
	public function __construct( private readonly AnalysisRepository $repository ) {}

	/**
	 * What is stored now, or null when there is no Analysis. Does not check
	 * that the attachment is an image: during an upload its file may not be
	 * set yet.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Data|null
	 */
	public function of( int $attachment_id ): ?array {
		$analysis = $this->repository->find( $attachment_id );
		if ( null === $analysis ) {
			return null;
		}

		$result = $analysis->result;
		$choice = $this->repository->manual_choice( $attachment_id );

		return array(
			'detected_status'    => $result->status->value,
			'effective_status'   => EffectiveStatus::of( $choice->choice, $result->status, $analysis->is_provisional() )->value,
			'provisional'        => $analysis->is_provisional(),
			'error'              => $result->error,
			'analysed_at'        => $analysis->analysed_at,
			'signature_state'    => $result->signature_state->value,
			'ingredient_failure' => $result->ingredient_failure,
			'signals'            => array_map( self::signal( ... ), array_values( $result->signals ) ),
			'manual_choice'      => $choice->to_array(),
			'write_record'       => self::written( $this->repository->write_record( $attachment_id ) ),
			'versions'           => array(
				'detector' => $result->detector_version,
				'rules'    => $result->rules_version,
				'verifier' => $result->verifier_version,
			),
		);
	}

	/**
	 * Tells other plugins that what is stored has changed. Call it last, once
	 * everything is stored. A callback that throws never stops an upload or a
	 * scan: it is reported as a warning when WP_DEBUG is on.
	 *
	 * @param int                       $attachment_id Attachment ID.
	 * @param array<string, mixed>|null $earlier       What of() gave before the change.
	 *
	 * @phpstan-param Data|null $earlier
	 */
	public function announce( int $attachment_id, ?array $earlier ): void {
		$data = $this->of( $attachment_id );
		if ( null === $data ) {
			return;
		}

		try {
			/**
			 * Fires after an image's analysis is fully stored: after every
			 * Analysis, also when it repeats the earlier result, and when the
			 * stored result changes without a new read.
			 *
			 * @param int                       $attachment_id Attachment ID.
			 * @param array<string, mixed>      $analysis      What is stored now, as `imprinta_get_analysis()` returns it.
			 * @param array<string, mixed>|null $earlier       What was stored before, in the same shape; null when there was no analysis.
			 */
			do_action( 'imprinta_analysis_saved', $attachment_id, $data, $earlier );
		} catch ( Throwable $error ) {
			wp_trigger_error( 'imprinta_analysis_saved', 'A callback failed: ' . $error->getMessage(), E_USER_WARNING );
		}
	}

	/**
	 * A Signal as plain data.
	 *
	 * @param Signal $signal Signal.
	 * @return array{kind: string, value: string, container: string, confidence: string, scope: string, field: string|null}
	 */
	private static function signal( Signal $signal ): array {
		return array(
			'kind'       => $signal->kind->value,
			'value'      => $signal->value,
			'container'  => $signal->container->value,
			'confidence' => $signal->confidence->value,
			'scope'      => $signal->scope->value,
			'field'      => $signal->field,
		);
	}

	/**
	 * A Write record as plain data, with the keys of the Manual choice record.
	 *
	 * @param WriteRecord|null $record Write record.
	 * @return array{origin: string, mode: string, user_id: int, made_at: \DateTimeImmutable, ai_system: string|null, names_system: bool}|null
	 */
	private static function written( ?WriteRecord $record ): ?array {
		return null === $record ? null : array(
			'origin'       => $record->origin->value,
			'mode'         => $record->mode->value,
			'user_id'      => $record->user_id,
			'made_at'      => $record->at,
			'ai_system'    => $record->ai_system,
			'names_system' => $record->names_system,
		);
	}
}
