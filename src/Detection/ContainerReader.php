<?php
/**
 * Container reader seam.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Walks one image format's structure and lifts out its metadata payloads,
 * reading only the parts it needs.
 */
interface ContainerReader {

	/**
	 * Collects the metadata payloads of $file into $payloads.
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void;
}
