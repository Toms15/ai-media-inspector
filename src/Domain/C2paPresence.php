<?php
/**
 * C2PA presence vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Whether, and how, a file carries C2PA provenance (ADR 0010).
 */
enum C2paPresence: string {

	/**
	 * The file embeds a C2PA manifest store, readable or not. It always wins
	 * over a Remote manifest reference (C2PA §14.5.2.1).
	 */
	case Embedded = 'embedded';

	/**
	 * No embedded store, but the XMP points at a manifest stored elsewhere
	 * (`dcterms:provenance`). Information only: never fetched, never a Signal.
	 */
	case RemoteReference = 'remote_reference';

	/**
	 * Neither an embedded store nor a Remote manifest reference.
	 */
	case None = 'none';
}
