<?php
/**
 * Manual choice record value object.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * A Manual choice with who made it and when (ADR 0003). Stored apart from
 * the Analysis, which never writes it.
 */
final class ManualChoiceRecord {

	/**
	 * Builds a ManualChoiceRecord.
	 *
	 * @param ManualChoice           $choice  What a person declared.
	 * @param int|null               $user_id Who declared it, null for `auto` never set.
	 * @param DateTimeImmutable|null $made_at When it was declared, null for `auto` never set.
	 */
	public function __construct(
		public readonly ManualChoice $choice,
		public readonly ?int $user_id = null,
		public readonly ?DateTimeImmutable $made_at = null,
	) {}

	/**
	 * The record as other plugins receive it.
	 *
	 * @return array{choice: string, user_id: int|null, made_at: DateTimeImmutable|null}
	 */
	public function to_array(): array {
		return array(
			'choice'  => $this->choice->value,
			'user_id' => $this->user_id,
			'made_at' => $this->made_at,
		);
	}
}
