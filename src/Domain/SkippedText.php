<?php
/**
 * Skipped field value object.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A free-text field, or a PNG chunk, the Detector could not read and skipped:
 * noted for the technical details, never an error (ADR 0008, ADR 0016). Only
 * its name is kept: for a chunk that is not one field, its keyword or its type.
 */
final class SkippedText {

	/**
	 * The field name of a Digital Source Type, as in Detection\PngProperties.
	 */
	public const SOURCE_TYPE = 'DigitalSourceType';

	/**
	 * The keyword of a PNG text chunk holding an XMP packet.
	 */
	public const XMP_CHUNK = 'XML:com.adobe.xmp';

	/**
	 * The keyword of an ImageMagick raw profile holding an XMP packet.
	 */
	public const XMP_PROFILE = 'Raw profile type xmp';

	/**
	 * Container and name of what, once skipped, leaves unknown whether the file
	 * has a Digital Source Type that counts as IPTC: that property in a chunk of
	 * its own, or a whole XMP packet (ADR 0017). The one list of the rule, for
	 * ProvenanceDeclaration and ProvenanceQuery.
	 */
	public const SOURCE_TYPE_PLACES = array(
		array( Container::PngProperty, self::SOURCE_TYPE ),
		array( Container::Xmp, self::XMP_CHUNK ),
		array( Container::Xmp, self::XMP_PROFILE ),
	);

	/**
	 * Builds a SkippedText.
	 *
	 * @param Container $container Where the field is.
	 * @param string    $field     Name of the field, as in Signal::$field, or of the chunk.
	 */
	public function __construct(
		public readonly Container $container,
		public readonly string $field,
	) {}
}
