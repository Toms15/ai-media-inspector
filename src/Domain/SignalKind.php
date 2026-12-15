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
 * What kind of Marker a Signal is, from the strongest to the weakest.
 */
enum SignalKind: string {

	/**
	 * An IPTC or C2PA Digital Source Type value (see DigitalSourceType).
	 */
	case DigitalSourceType = 'digital_source_type';

	/**
	 * Generation parameters in a PNG text chunk (Stable Diffusion, ComfyUI).
	 */
	case GenerationParameters = 'generation_parameters';

	/**
	 * A known generator's name in a software or creator-tool field.
	 */
	case KnownGenerator = 'known_generator';
}
