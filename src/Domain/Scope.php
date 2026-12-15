<?php
/**
 * Signal scope vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a Signal describes the file itself or one of the C2PA ingredients
 * it was made from (decision 10 in #1).
 */
enum Scope: string {

	/**
	 * The file itself: any non-C2PA metadata, or the C2PA active manifest.
	 */
	case Active = 'active';

	/**
	 * A `parentOf` ingredient: the file is an edit of that asset.
	 */
	case ParentOf = 'parent_of';

	/**
	 * A `componentOf` ingredient: that asset was placed into the file.
	 */
	case ComponentOf = 'component_of';

	/**
	 * An ingredient whose relationship to the file cannot be told.
	 */
	case Ingredient = 'ingredient';
}
