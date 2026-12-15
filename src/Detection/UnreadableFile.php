<?php
/**
 * Unreadable file exception.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The file is missing, cannot be opened, or its structure is corrupt or over
 * a cap. Thrown by the readers and parsers, and caught by the PHP detector,
 * which turns it into Status::Error: it never reaches WordPress.
 */
final class UnreadableFile extends RuntimeException {
}
