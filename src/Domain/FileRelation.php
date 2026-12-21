<?php
/**
 * How the file about to be read relates to the earlier result.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What happened to an attachment's file since its earlier result, as far as
 * WordPress tells: the input StandingResult decides from (ADR 0011).
 */
enum FileRelation {

	/**
	 * A new upload, or a Replacement: another image, the earlier result is dropped.
	 */
	case NewImage;

	/**
	 * A file read for the first time for the same attachment: a better
	 * Original file arrived, or the plugin itself wrote the file (ADR 0018).
	 * The earlier result is not known, but an `error` still covers it.
	 */
	case ReadAfresh;

	/**
	 * The same image, maybe changed, after its upload.
	 */
	case SameImage;

	/**
	 * The same image while it is still being uploaded.
	 */
	case SameImageDuringUpload;
}
