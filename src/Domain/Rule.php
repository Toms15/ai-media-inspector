<?php
/**
 * Rule value object.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The Rule catalogue's entry for one Signal kind: where it is read, what it
 * leads to and what is stored (ADR 0019).
 */
final class Rule {

	/**
	 * Builds a Rule.
	 *
	 * @param Container[]     $containers Containers it is read from.
	 * @param Status[]        $statuses   Detected statuses it can give; empty for information only.
	 * @param Confidence|null $confidence Highest confidence it can give; null for information only.
	 * @param StoredValue     $stored     What its Signal keeps from the file.
	 */
	public function __construct(
		public readonly array $containers,
		public readonly array $statuses,
		public readonly ?Confidence $confidence,
		public readonly StoredValue $stored,
	) {}

	/**
	 * Whether the kind can decide a status, rather than being information only.
	 */
	public function decides(): bool {
		return array() !== $this->statuses;
	}
}
