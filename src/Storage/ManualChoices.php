<?php
/**
 * Records Manual choices.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Storage;

use DateTimeImmutable;
use DateTimeZone;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\ManualChoiceContext;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The one way a person's Manual choice is saved, from the REST route and from
 * `imprinta_set_manual_choice()`: the repository only stores.
 */
final class ManualChoices {

	/**
	 * Builds the service.
	 *
	 * @param AnalysisRepository $repository Stored Manual choices.
	 */
	public function __construct( private readonly AnalysisRepository $repository ) {}

	/**
	 * Records a Manual choice, unless it is invalid or another plugin refuses
	 * it. Does not check what the user may do: that is the caller's job.
	 *
	 * @param int                     $attachment_id Attachment ID.
	 * @param string                  $choice        `auto`, `generated`, `edited` or `not_ai`.
	 * @param int                     $user_id       Who declares it.
	 * @param array<array-key, mixed> $context       Values for other plugins (see ManualChoiceContext), never stored.
	 * @return true|WP_Error
	 */
	public function record( int $attachment_id, string $choice, int $user_id, array $context = array() ): bool|WP_Error {
		if ( 'attachment' !== get_post_type( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'imprinta_invalid_attachment', __( 'Invalid media item ID.', 'imprinta-ai-image-provenance' ), array( 'status' => 404 ) );
		}

		$declared = ManualChoice::tryFrom( $choice );
		if ( null === $declared ) {
			return new WP_Error( 'imprinta_invalid_choice', __( 'Invalid manual choice.', 'imprinta-ai-image-provenance' ), array( 'status' => 400 ) );
		}

		if ( false === get_userdata( $user_id ) ) {
			return new WP_Error( 'imprinta_invalid_user', __( 'A manual choice needs an existing user.', 'imprinta-ai-image-provenance' ), array( 'status' => 400 ) );
		}

		if ( ! ManualChoiceContext::accepts( $context ) ) {
			return new WP_Error( 'imprinta_invalid_context', __( 'The details sent with the manual choice are not valid.', 'imprinta-ai-image-provenance' ), array( 'status' => 400 ) );
		}

		$record  = $this->repository->manual_choice( $attachment_id );
		$earlier = array(
			'choice'  => $record->choice->value,
			'user_id' => $record->user_id,
			'made_at' => $record->made_at,
		);

		/**
		 * Filters whether a Manual choice may be saved. Runs before every save.
		 *
		 * Return a WP_Error to refuse: nothing is stored and the caller, the
		 * REST route included, receives it. Any other value but true, or an
		 * empty WP_Error, refuses with a generic error. Return `$allowed` to leave the decision, and
		 * an earlier callback's refusal, as it is.
		 *
		 * @param true|WP_Error        $allowed       True, or an earlier callback's refusal.
		 * @param int                  $attachment_id Attachment ID.
		 * @param string               $choice        `auto`, `generated`, `edited` or `not_ai`.
		 * @param array                $earlier       The record it replaces: `choice` (string), `user_id` (int or null) and
		 *                                            `made_at` (DateTimeImmutable or null); `auto` and nulls when none was made.
		 * @param int                  $user_id       Who declares it.
		 * @param array<string, mixed> $context       Values sent by the caller, as sent: sanitize and escape them.
		 */
		$allowed = apply_filters( 'imprinta_allow_manual_choice', true, $attachment_id, $declared->value, $earlier, $user_id, $context );
		if ( is_wp_error( $allowed ) && $allowed->has_errors() ) {
			return $allowed;
		}
		if ( true !== $allowed ) {
			return new WP_Error( 'imprinta_manual_choice_refused', __( 'Another plugin refused this manual choice.', 'imprinta-ai-image-provenance' ), array( 'status' => 422 ) );
		}

		// Whole seconds, as stored: the action and the record say the same time.
		$made_at = new DateTimeImmutable( gmdate( DATE_ATOM ), new DateTimeZone( 'UTC' ) );
		$this->repository->save_manual_choice( $attachment_id, $declared, $user_id, $made_at );

		/**
		 * Fires after a Manual choice is saved, also when it repeats the earlier one.
		 *
		 * @param int                  $attachment_id Attachment ID.
		 * @param string               $choice        `auto`, `generated`, `edited` or `not_ai`.
		 * @param array                $earlier       The record it replaced, as in `imprinta_allow_manual_choice`.
		 * @param int                  $user_id       Who declared it.
		 * @param DateTimeImmutable    $made_at       When, in UTC.
		 * @param array<string, mixed> $context       Values sent by the caller, as sent: sanitize and escape them.
		 */
		do_action( 'imprinta_manual_choice_saved', $attachment_id, $declared->value, $earlier, $user_id, $made_at, $context );

		return true;
	}
}
