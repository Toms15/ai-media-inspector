<?php
/**
 * Translated text of an Analysis error.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Detection\PhpDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Says an Analysis error in the reader's language. The Detector calls no
 * WordPress function and the error is stored with the Analysis, so both keep
 * the English text and it is translated here, when shown. An error added to
 * the Detector or the Analyzer needs an entry; one without is shown as it is.
 */
final class ErrorText {

	/**
	 * The error to show, not escaped.
	 *
	 * @param string $error Stored error, in English.
	 */
	public static function of( string $error ): string {
		if ( str_starts_with( $error, PhpDetector::PARTIAL_READ ) ) {
			/* translators: %s: why the rest of the file could not be read, a full sentence. */
			return sprintf( __( 'Partial read: %s', 'ai-media-inspector' ), self::reason( substr( $error, strlen( PhpDetector::PARTIAL_READ ) ) ) );
		}

		return self::reason( $error );
	}

	/**
	 * One reason, as a full sentence.
	 *
	 * @param string $reason Reason, in English.
	 */
	private static function reason( string $reason ): string {
		return match ( $reason ) {
			'A 32-bit length is too large for this PHP build.' => __( 'A 32-bit length is too large for this PHP build.', 'ai-media-inspector' ),
			'A 64-bit length is too large.' => __( 'A 64-bit length is too large.', 'ai-media-inspector' ),
			'A C2PA CBOR item has a false length.' => __( 'A C2PA CBOR item has a false length.', 'ai-media-inspector' ),
			'A C2PA CBOR item has an indefinite or reserved length.' => __( 'A C2PA CBOR item has an indefinite or reserved length.', 'ai-media-inspector' ), // No longer given; kept for stored analyses.
			'A C2PA CBOR item has trailing bytes.' => __( 'A C2PA CBOR item has trailing bytes.', 'ai-media-inspector' ),
			'A C2PA CBOR item is larger than the analysis limit.' => __( 'A C2PA CBOR item is larger than the analysis limit.', 'ai-media-inspector' ),
			'A C2PA CBOR item is malformed.' => __( 'A C2PA CBOR item is malformed.', 'ai-media-inspector' ),
			'A C2PA JSON assertion is malformed.' => __( 'A C2PA JSON assertion is malformed.', 'ai-media-inspector' ),
			'A C2PA JSON box is larger than the analysis limit.' => __( 'A C2PA JSON box is larger than the analysis limit.', 'ai-media-inspector' ),
			'A JPEG segment has a false length.' => __( 'A JPEG segment has a false length.', 'ai-media-inspector' ),
			'A JUMBF box has a false length or is truncated.' => __( 'A JUMBF box has a false length or is truncated.', 'ai-media-inspector' ),
			'A JUMBF superbox has more boxes than the analysis limit.' => __( 'A JUMBF superbox has more boxes than the analysis limit.', 'ai-media-inspector' ),
			'A JUMBF superbox has no description box.' => __( 'A JUMBF superbox has no description box.', 'ai-media-inspector' ),
			'A PNG chunk has a false length.' => __( 'A PNG chunk has a false length.', 'ai-media-inspector' ),
			'A WebP chunk has a false length.' => __( 'A WebP chunk has a false length.', 'ai-media-inspector' ),
			'A length or offset points outside the file.' => __( 'A length or offset points outside the file.', 'ai-media-inspector' ),
			'A length or offset points outside the metadata.' => __( 'A length or offset points outside the metadata.', 'ai-media-inspector' ),
			'A raw profile in the PNG is malformed or has a false length.' => __( 'A raw profile in the PNG is malformed or has a false length.', 'ai-media-inspector' ),
			'A string in the metadata is not terminated.' => __( 'A string in the metadata is not terminated.', 'ai-media-inspector' ),
			'An EXIF directory has too many entries.' => __( 'An EXIF directory has too many entries.', 'ai-media-inspector' ),
			'An Extended XMP chunk has a false length or offset.' => __( 'An Extended XMP chunk has a false length or offset.', 'ai-media-inspector' ),
			'An ISOBMFF box has a false length.' => __( 'An ISOBMFF box has a false length.', 'ai-media-inspector' ),
			'An ISOBMFF extent has a false offset.' => __( 'An ISOBMFF extent has a false offset.', 'ai-media-inspector' ),
			'An ISOBMFF field has an invalid size.' => __( 'An ISOBMFF field has an invalid size.', 'ai-media-inspector' ),
			'An ISOBMFF item has too many extents.' => __( 'An ISOBMFF item has too many extents.', 'ai-media-inspector' ),
			'An XMP comment, CDATA section or processing instruction is longer than the analysis limit.' => __( 'An XMP comment, CDATA section or processing instruction is longer than the analysis limit.', 'ai-media-inspector' ),
			"An XMP element has more '>' in its values than the analysis limit." => __( "An XMP element has more '>' in its values than the analysis limit.", 'ai-media-inspector' ),
			'An XMP element has more attributes than the analysis limit.' => __( 'An XMP element has more attributes than the analysis limit.', 'ai-media-inspector' ),
			'An XMP namespace URI is longer than the analysis limit.' => __( 'An XMP namespace URI is longer than the analysis limit.', 'ai-media-inspector' ),
			'Compressed metadata cannot be read.' => __( 'Compressed metadata cannot be read.', 'ai-media-inspector' ),
			'Compressed metadata cannot be read: the zlib extension is missing.' => __( 'Compressed metadata cannot be read: the zlib extension is missing.', 'ai-media-inspector' ),
			'Compressed metadata is corrupt.' => __( 'Compressed metadata is corrupt.', 'ai-media-inspector' ),
			'Compressed metadata is larger than the decompression limit.' => __( 'Compressed metadata is larger than the decompression limit.', 'ai-media-inspector' ),
			'Compressed metadata is truncated.' => __( 'Compressed metadata is truncated.', 'ai-media-inspector' ),
			'The C2PA box is truncated.' => __( 'The C2PA box is truncated.', 'ai-media-inspector' ),
			'The C2PA manifest store has more manifests than the analysis limit.' => __( 'The C2PA manifest store has more manifests than the analysis limit.', 'ai-media-inspector' ),
			'The C2PA manifest store has more signals than the analysis limit.' => __( 'The C2PA manifest store has more signals than the analysis limit.', 'ai-media-inspector' ),
			'The C2PA manifest store has the wrong type.' => __( 'The C2PA manifest store has the wrong type.', 'ai-media-inspector' ),
			'The C2PA manifest store is larger than the analysis limit.' => __( 'The C2PA manifest store is larger than the analysis limit.', 'ai-media-inspector' ),
			'The C2PA manifest store is not a JUMBF superbox.' => __( 'The C2PA manifest store is not a JUMBF superbox.', 'ai-media-inspector' ),
			'The C2PA manifest store is truncated.' => __( 'The C2PA manifest store is truncated.', 'ai-media-inspector' ),
			'The C2PA manifest store uses a 64-bit length, which is not supported.' => __( 'The C2PA manifest store uses a 64-bit length, which is not supported.', 'ai-media-inspector' ),
			'The C2PA segments are missing, repeated or do not agree.' => __( 'The C2PA segments are missing, repeated or do not agree.', 'ai-media-inspector' ),
			'The EXIF block has no valid TIFF header.' => __( 'The EXIF block has no valid TIFF header.', 'ai-media-inspector' ),
			'The Extended XMP chunks do not join up.' => __( 'The Extended XMP chunks do not join up.', 'ai-media-inspector' ),
			'The Extended XMP named by the main XMP is missing.' => __( 'The Extended XMP named by the main XMP is missing.', 'ai-media-inspector' ),
			'The ISOBMFF item list is too long.' => __( 'The ISOBMFF item list is too long.', 'ai-media-inspector' ),
			'The ISOBMFF item lists have too many items.' => __( 'The ISOBMFF item lists have too many items.', 'ai-media-inspector' ),
			'The ISOBMFF item locations have too many extents.' => __( 'The ISOBMFF item locations have too many extents.', 'ai-media-inspector' ),
			'The ISOBMFF item locations use an unknown version.' => __( 'The ISOBMFF item locations use an unknown version.', 'ai-media-inspector' ),
			'The ISOBMFF metadata boxes have too many child boxes.' => __( 'The ISOBMFF metadata boxes have too many child boxes.', 'ai-media-inspector' ),
			'The JPEG file has too many segments.' => __( 'The JPEG file has too many segments.', 'ai-media-inspector' ),
			'The JPEG structure is corrupt.' => __( 'The JPEG structure is corrupt.', 'ai-media-inspector' ),
			'The PNG file has too many chunks.' => __( 'The PNG file has too many chunks.', 'ai-media-inspector' ),
			'The PNG has more compressed generation parameters than the analysis limit.' => __( 'The PNG has more compressed generation parameters than the analysis limit.', 'ai-media-inspector' ),
			'The WebP file has a false length.' => __( 'The WebP file has a false length.', 'ai-media-inspector' ),
			'The WebP file has too many chunks.' => __( 'The WebP file has too many chunks.', 'ai-media-inspector' ),
			'The XMP metadata declares a DTD, which is not allowed.' => __( 'The XMP metadata declares a DTD, which is not allowed.', 'ai-media-inspector' ),
			'The XMP metadata declares more namespaces than the analysis limit.' => __( 'The XMP metadata declares more namespaces than the analysis limit.', 'ai-media-inspector' ),
			'The XMP metadata has more XML processing instructions than the analysis limit.' => __( 'The XMP metadata has more XML processing instructions than the analysis limit.', 'ai-media-inspector' ),
			'The XMP metadata is larger than the analysis limit.' => __( 'The XMP metadata is larger than the analysis limit.', 'ai-media-inspector' ),
			'The XMP metadata is not UTF-8.' => __( 'The XMP metadata is not UTF-8.', 'ai-media-inspector' ),
			'The XMP metadata is not well-formed.' => __( 'The XMP metadata is not well-formed.', 'ai-media-inspector' ),
			'The analysis failed unexpectedly.' => __( 'The analysis failed unexpectedly.', 'ai-media-inspector' ),
			'The attachment has no file.' => __( 'The attachment has no file.', 'ai-media-inspector' ),
			'The file could not be analysed.' => __( 'The file could not be analysed.', 'ai-media-inspector' ),
			'The file could not be opened.' => __( 'The file could not be opened.', 'ai-media-inspector' ),
			'The file could not be read.' => __( 'The file could not be read.', 'ai-media-inspector' ),
			'The file has more boxes than the analysis limit.' => __( 'The file has more boxes than the analysis limit.', 'ai-media-inspector' ),
			'The file has more than one C2PA manifest store.' => __( 'The file has more than one C2PA manifest store.', 'ai-media-inspector' ),
			'The file is empty.' => __( 'The file is empty.', 'ai-media-inspector' ),
			'The file is missing or not readable.' => __( 'The file is missing or not readable.', 'ai-media-inspector' ),
			'The file is not readable on this server; it may be kept on remote storage. It was not downloaded, so it was not analysed.' => __( 'The file is not readable on this server; it may be kept on remote storage. It was not downloaded, so it was not analysed.', 'ai-media-inspector' ),
			'The metadata is larger than the analysis limit.' => __( 'The metadata is larger than the analysis limit.', 'ai-media-inspector' ),
			default => $reason,
		};
	}
}
