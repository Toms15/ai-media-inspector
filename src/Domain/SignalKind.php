<?php
/**
 * Signal kind vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What kind of Marker a Signal is, from the strongest to the weakest;
 * IptcAiInformation, AiDisclosure and DeclaredWatermark are information only.
 */
enum SignalKind: string {

	/**
	 * An IPTC or C2PA Digital Source Type value (see DigitalSourceType).
	 */
	case DigitalSourceType = 'digital_source_type';

	/**
	 * An AIGC label (GB 45438-2025). The value is what it says (see
	 * AigcLabel), never its text.
	 */
	case AigcLabel = 'aigc_label';

	/**
	 * Generation parameters in PNG text or EXIF (Stable Diffusion web UIs,
	 * ComfyUI, InvokeAI, NovelAI).
	 */
	case GenerationParameters = 'generation_parameters';

	/**
	 * An IPTC AI field that says AI was used: AI System Used or AI Prompt
	 * Information, filled in. The value is the field's name, never its text.
	 */
	case IptcAiField = 'iptc_ai_field';

	/**
	 * A known generator's name in a software or creator-tool field.
	 */
	case KnownGenerator = 'known_generator';

	/**
	 * An AI tool's name, or a phrase such as "AI generated", in free text a
	 * person may have typed (ADR 0016). The value is the entry of the
	 * plugin's lists that matched, the field is kept beside it, and the text
	 * around it never is.
	 */
	case AiMention = 'ai_mention';

	/**
	 * An IPTC AI field that carries no AI claim of its own: AI Prompt Writer
	 * Name or AI System Version Used. Information only, like AiDisclosure;
	 * the value is the field's name, never its text (ADR 0016).
	 */
	case IptcAiInformation = 'iptc_ai_information';

	/**
	 * A C2PA `c2pa.ai-disclosure` assertion. Kept for the technical details
	 * only: it never decides the status (decision 13 in #1).
	 */
	case AiDisclosure = 'ai_disclosure';

	/**
	 * An invisible watermark the C2PA active manifest declares (ADR 0016).
	 * Information only: the pixels are never read, and a watermark does not
	 * say the image is AI. The value is the algorithm's name, or '' when the
	 * manifest names none.
	 */
	case DeclaredWatermark = 'declared_watermark';
}
