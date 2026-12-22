<?php
/**
 * AIGC label vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What an AIGC label (GB 45438-2025) says about the image: the value its
 * Signal keeps. The codes and numbers beside its `Label` never are (ADR 0016).
 */
enum AigcLabel: string {

	/**
	 * `Label` is exactly 1: the content is generated or synthesised.
	 */
	case Generated = 'generated';

	/**
	 * Any other `Label`, none, or a label that cannot be read.
	 */
	case Uncertain = 'uncertain';

	/**
	 * The Detected status it gives.
	 */
	public function status(): Status {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Enum cases are objects in PHP 8.2.
		return self::Generated === $this ? Status::Generated : Status::Review;
	}

	/**
	 * How far it can be relied on.
	 */
	public function confidence(): Confidence {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Enum cases are objects in PHP 8.2.
		return self::Generated === $this ? Confidence::Medium : Confidence::Low;
	}
}
