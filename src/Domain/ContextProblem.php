<?php
/**
 * What can be wrong with the context of a Manual choice.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Why ManualChoiceContext refuses a context. The wording lives where the
 * error is built, because the domain does not translate.
 */
enum ContextProblem {

	case TooMany;
	case Key;
	case Type;
	case Encoding;
	case TooLong;
}
