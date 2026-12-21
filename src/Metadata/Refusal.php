<?php
/**
 * Why Marker writing refused a file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Every reason the writer leaves a file as it was (ADR 0018).
 */
enum Refusal: string {

	/**
	 * The Detected status is already `generated` or `edited`: writing is not
	 * offered.
	 */
	case AlreadyMarked = 'already_marked';

	/**
	 * Not a JPEG or a PNG.
	 */
	case UnsupportedFormat = 'unsupported_format';

	/**
	 * The container or its XMP cannot be read safely.
	 */
	case Malformed = 'malformed';

	/**
	 * The XMP continues in Extended XMP segments.
	 */
	case ExtendedXmp = 'extended_xmp';

	/**
	 * More than one XMP packet: which one counts is ambiguous.
	 */
	case MultiplePackets = 'multiple_packets';

	/**
	 * An embedded C2PA manifest store or a Remote manifest reference: added
	 * bytes would break its hard binding.
	 */
	case C2pa = 'c2pa';

	/**
	 * The XMP would be too large to read or to write.
	 */
	case TooLarge = 'too_large';

	/**
	 * The file already carries another Digital Source Type.
	 */
	case DifferentSourceType = 'different_source_type';

	/**
	 * The file already carries another AI system name.
	 */
	case DifferentAiSystem = 'different_ai_system';

	/**
	 * The file could not be read or the result could not be saved.
	 */
	case Io = 'io';
}
