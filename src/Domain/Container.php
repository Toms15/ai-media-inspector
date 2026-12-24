<?php
/**
 * Container vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The metadata structure inside the file a Signal was read from, whatever the
 * image format carrying it (JPEG segment, PNG/WebP chunk, ISOBMFF item).
 */
enum Container: string {

	/**
	 * Where a Digital Source Type counts as IPTC (ADR 0017): the XMP, and the
	 * PNG property chunks, which are copies of it.
	 */
	public const IPTC_SOURCES = array( self::Xmp, self::PngProperty );

	case Xmp     = 'xmp';
	case Exif    = 'exif';
	case Iptc    = 'iptc';
	case C2pa    = 'c2pa';
	case PngText = 'png_text';

	/**
	 * A PNG text chunk holding one XMP property, as ImageMagick writes them
	 * beside or in place of the XMP profile.
	 */
	case PngProperty = 'png_property';

	/**
	 * A JPEG comment (COM segment).
	 */
	case JpegComment = 'jpeg_comment';
}
