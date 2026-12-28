<?php
/**
 * Why Marker writing refused a file.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Metadata;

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
	 * Not a JPEG, a PNG or a WebP.
	 */
	case UnsupportedFormat = 'unsupported_format';

	/**
	 * The container or its XMP cannot be read safely.
	 */
	case Malformed = 'malformed';

	/**
	 * A simple-format WebP whose own data states another size than the one
	 * WordPress recorded: the header to add would be a guess.
	 */
	case SizeMismatch = 'size_mismatch';

	/**
	 * The XMP continues in Extended XMP segments.
	 */
	case ExtendedXmp = 'extended_xmp';

	/**
	 * More than one XMP packet: which one counts is ambiguous.
	 */
	case MultiplePackets = 'multiple_packets';

	/**
	 * A JPEG with the index of its other pictures before the XMP to change:
	 * the pictures would no longer be where the index says.
	 */
	case PictureIndex = 'picture_index';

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
