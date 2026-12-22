<?php
/**
 * What an XMP packet says.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\AigcLabel;

defined( 'ABSPATH' ) || exit;

/**
 * The XMP properties the detector uses, as raw untrusted strings.
 */
final class XmpFacts {

	/**
	 * Builds XmpFacts.
	 *
	 * @param string[]                    $digital_source_types Iptc4xmpExt:DigitalSourceType values.
	 * @param string[]                    $software             xmp:CreatorTool and tiff:Software values.
	 * @param string|null                 $create_date          xmp:CreateDate, if present.
	 * @param string|null                 $extended_guid        xmpNote:HasExtendedXMP, if present.
	 * @param string[]                    $provenance           dcterms:provenance values, in document order.
	 * @param string[]                    $iptc_ai_fields       Local names of the IPTC AI fields filled in (AISystemUsed...); never their text.
	 * @param list<array{string, string}> $free_text Free text a person may have typed: local name of the field, text.
	 * @param string[]                    $ai_systems           Iptc4xmpExt:AISystemUsed values, only to look for listed names in them; never stored.
	 * @param AigcLabel[]                 $aigc_labels          What the TC260:AIGC labels say; never their text.
	 */
	public function __construct(
		public readonly array $digital_source_types = array(),
		public readonly array $software = array(),
		public readonly ?string $create_date = null,
		public readonly ?string $extended_guid = null,
		public readonly array $provenance = array(),
		public readonly array $iptc_ai_fields = array(),
		public readonly array $free_text = array(),
		public readonly array $ai_systems = array(),
		public readonly array $aigc_labels = array(),
	) {}
}
