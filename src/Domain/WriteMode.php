<?php
/**
 * Where Marker writing writes.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The two modes of Marker writing (ADR 0018).
 */
enum WriteMode: string {

	/**
	 * A new attachment made from the Original file: the default.
	 */
	case Copy = 'copy';

	/**
	 * The attachment's own files, when the site turned the setting on.
	 */
	case Original = 'original';
}
