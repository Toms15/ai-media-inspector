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
 * IptcAiInformation and AiDisclosure are information only.
 */
enum SignalKind: string {

	/**
	 * An IPTC or C2PA Digital Source Type value (see DigitalSourceType).
	 */
	case DigitalSourceType = 'digital_source_type';

	/**
	 * Generation parameters in PNG text or EXIF (Stable Diffusion web UIs,
	 * ComfyUI, InvokeAI, NovelAI).
	 */
	case GenerationParameters = 'generation_parameters';

	/**
	 * A known generator's name in a software or creator-tool field.
	 */
	case KnownGenerator = 'known_generator';

	/**
	 * An IPTC AI field that says AI was used: AI System Used or AI Prompt
	 * Information, filled in. The value is the field's name, never its text.
	 */
	case IptcAiField = 'iptc_ai_field';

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
}
