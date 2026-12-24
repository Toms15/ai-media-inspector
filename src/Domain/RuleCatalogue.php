<?php
/**
 * Rule catalogue.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The description of every Signal kind (GLOSSARY.md, ADR 0019): the single
 * source of the "How it works" tab. The match is exhaustive, so a new kind
 * without an entry fails PHPStan and the tests. It describes the rules; the
 * Detector and StatusDerivation apply them, and the unit tests hold the two
 * together. A detection change that adds or changes a kind updates its
 * entry here in the same PR.
 */
final class RuleCatalogue {

	/**
	 * The entry of a Signal kind.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	public static function rule( SignalKind $kind ): Rule {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => new Rule(
				array( Container::Xmp, Container::PngProperty, Container::C2pa ),
				array( Status::Generated, Status::Edited, Status::Review ),
				Confidence::High,
				StoredValue::SourceType
			),
			SignalKind::AigcLabel            => new Rule(
				array( Container::Xmp, Container::Exif, Container::PngText ),
				array( Status::Generated, Status::Review ),
				Confidence::Medium,
				StoredValue::LabelStatement
			),
			SignalKind::GenerationParameters => new Rule(
				array( Container::PngText, Container::Exif ),
				array( Status::Generated ),
				Confidence::Medium,
				StoredValue::FieldName
			),
			SignalKind::IptcAiField          => new Rule(
				array( Container::Xmp, Container::PngProperty ),
				array( Status::Review ),
				Confidence::Low,
				StoredValue::FieldNameAndTool
			),
			SignalKind::KnownGenerator       => new Rule(
				array( Container::Xmp, Container::Exif, Container::Iptc, Container::PngText, Container::PngProperty, Container::C2pa ),
				array( Status::Review ),
				Confidence::Low,
				StoredValue::Software
			),
			SignalKind::AiMention            => new Rule(
				array( Container::Xmp, Container::Exif, Container::Iptc, Container::PngText, Container::PngProperty, Container::JpegComment ),
				array( Status::Review ),
				Confidence::Low,
				StoredValue::Mention
			),
			SignalKind::IptcAiInformation    => new Rule( array( Container::Xmp, Container::PngProperty ), array(), null, StoredValue::FieldName ),
			SignalKind::AiDisclosure         => new Rule( array( Container::C2pa ), array(), null, StoredValue::DisclosureSummary ),
			SignalKind::DeclaredWatermark    => new Rule( array( Container::C2pa ), array(), null, StoredValue::WatermarkAlgorithm ),
		};
	}
}
