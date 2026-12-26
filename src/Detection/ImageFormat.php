<?php
/**
 * Image format vocabulary.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * The image formats the PHP detector reads. Anything else is unsupported.
 */
enum ImageFormat: string {

	case Jpeg = 'jpeg';
	case Png  = 'png';
	case Webp = 'webp';
	case Avif = 'avif';

	/**
	 * HEIC and other HEIF images.
	 */
	case Heif = 'heif';
}
