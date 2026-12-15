<?php
/**
 * Confidence vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * How much a Signal, or the status drawn from it, can be relied on.
 */
enum Confidence: string {

	case High   = 'high';
	case Medium = 'medium';
	case Low    = 'low';
}
