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
 * the last one is information only.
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
	 * A C2PA `c2pa.ai-disclosure` assertion. Kept for the technical details
	 * only: it never decides the status (decision 13 in #1).
	 */
	case AiDisclosure = 'ai_disclosure';
}
