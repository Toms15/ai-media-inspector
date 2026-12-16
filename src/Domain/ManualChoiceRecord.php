<?php
/**
 * Manual choice record value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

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
}
