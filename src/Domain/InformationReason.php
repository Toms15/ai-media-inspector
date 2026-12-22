<?php
/**
 * Why a Signal is only other information.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Why a Signal is under "Other information" in the technical details, rather
 * than with those that agree with the Detected status (ADR 0017).
 */
enum InformationReason: string {

	/**
	 * A kind that never decides the status, such as a C2PA AI disclosure or a
	 * Declared watermark.
	 */
	case InformationOnly = 'information_only';

	/**
	 * A value that is no Marker, such as `digitalCapture`.
	 */
	case NotAMarker = 'not_a_marker';

	/**
	 * An AI Signal from a C2PA manifest whose signature is invalid.
	 */
	case InvalidSignature = 'invalid_signature';

	/**
	 * It gives `edited` when the Detected status is `generated`, or the reverse.
	 */
	case Conflict = 'conflict';
}
