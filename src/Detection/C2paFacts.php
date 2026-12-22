<?php
/**
 * What a C2PA manifest store says.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\Signal;

defined( 'ABSPATH' ) || exit;

/**
 * The parts of one C2PA manifest store the detector uses.
 */
final class C2paFacts {

	/**
	 * Builds the facts.
	 *
	 * @param Signal[]    $signals   Digital Source Types and AI disclosures, each with its Scope.
	 * @param string|null $generator Claim generator of the active manifest.
	 * @param bool        $readable  False when a manifest could not be read (Brotli-compressed).
	 * @param string[]    $agents    Software agents of the active manifest's actions, each once.
	 * @param string[]    $watermarks Algorithm of each watermark the active manifest declares, each once; '' when it names none.
	 */
	public function __construct(
		public readonly array $signals,
		public readonly ?string $generator,
		public readonly bool $readable,
		public readonly array $agents = array(),
		public readonly array $watermarks = array(),
	) {}
}
