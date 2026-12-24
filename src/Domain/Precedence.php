<?php
/**
 * Precedence of the sources that decide a Detected status.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The steps of the precedence ladder StatusDerivation applies, from the
 * highest: when a file has several AI Signals, the highest step decides
 * (ADR 0007, ADR 0016). Information-only kinds have no step. Described on
 * the "How it works" tab from the Rule catalogue (ADR 0019).
 */
enum Precedence: string {

	/**
	 * A Digital Source Type in the C2PA active manifest.
	 */
	case C2paActiveSourceType = 'c2pa_active_source_type';

	/**
	 * A Digital Source Type in XMP.
	 */
	case XmpSourceType = 'xmp_source_type';

	/**
	 * A Digital Source Type in a PNG property chunk.
	 */
	case PngPropertySourceType = 'png_property_source_type';

	/**
	 * An AIGC label that states generated content with certainty.
	 */
	case AigcLabel = 'aigc_label';

	/**
	 * Generation parameters, in PNG text or EXIF.
	 */
	case GenerationParameters = 'generation_parameters';

	/**
	 * An AI Signal in a C2PA ingredient.
	 */
	case C2paIngredient = 'c2pa_ingredient';

	/**
	 * An IPTC AI field that says AI was used, or an uncertain AIGC label.
	 */
	case IptcAiField = 'iptc_ai_field';

	/**
	 * A Known generator in a software field.
	 */
	case KnownGenerator = 'known_generator';

	/**
	 * An AI mention in free text.
	 */
	case AiMention = 'ai_mention';

	/**
	 * The Signal kind this step is mainly about: an uncertain AIGC label
	 * shares the step of the IPTC AI fields.
	 */
	public function kind(): SignalKind {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Enum cases are objects in PHP 8.2.
		return match ( $this ) {
			self::C2paActiveSourceType,
			self::XmpSourceType,
			self::PngPropertySourceType,
			self::C2paIngredient       => SignalKind::DigitalSourceType,
			self::AigcLabel            => SignalKind::AigcLabel,
			self::GenerationParameters => SignalKind::GenerationParameters,
			self::IptcAiField          => SignalKind::IptcAiField,
			self::KnownGenerator       => SignalKind::KnownGenerator,
			self::AiMention            => SignalKind::AiMention,
		};
	}
}
