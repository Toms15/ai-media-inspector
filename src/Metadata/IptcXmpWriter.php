<?php
/**
 * Adds an IPTC Digital Source Type to the XMP of a JPEG, a PNG or a WebP.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Metadata;

use Imprinta\Detection\BoundedReader;
use Imprinta\Detection\FormatSniffer;
use Imprinta\Detection\GenerationParameters;
use Imprinta\Detection\ImageFormat;
use Imprinta\Detection\InflateBudget;
use Imprinta\Detection\Inflater;
use Imprinta\Detection\Latin1Fallback;
use Imprinta\Detection\PngProperties;
use Imprinta\Detection\PngReader;
use Imprinta\Detection\RawProfile;
use Imprinta\Detection\UnreadableFile;
use Imprinta\Detection\WebpReader;
use Imprinta\Detection\XmpParser;
use Imprinta\Domain\BoundedText;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\IptcOrigin;
use Imprinta\Domain\WriteRecord;
use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Marker writing at the byte level (ADR 0018). It only adds: the Digital
 * Source Type when the file has none, the AI system name when the file has
 * none. The same value already present is no change; a different one is a
 * refusal. The file is hostile input: it is walked once to check every
 * length and to find the XMP, then written to a new file; nothing is ever
 * written in place. No external entity, no DTD, no network.
 */
final class IptcXmpWriter {

	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the image; WP_Filesystem has no stream API and may ask for credentials.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen above.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded reads of the image.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes the new image to its temporary file.

	/**
	 * Largest XMP packet read or written, in bytes.
	 */
	public const MAX_PACKET = 1024 * 1024;

	/**
	 * Largest payload of a JPEG segment: its length field counts itself.
	 */
	private const MAX_JPEG_PAYLOAD = 65533;

	/**
	 * Bytes copied per step.
	 */
	private const STEP = 1024 * 1024;

	private const XMP_ID     = "http://ns.adobe.com/xap/1.0/\0";
	private const XMP_EXT_ID = "http://ns.adobe.com/xmp/extension/\0";

	/**
	 * How the APP2 segment with the index of the other pictures in a JPEG
	 * starts (CIPA DC-007).
	 */
	private const JPEG_INDEX = "MPF\0";

	private const PNG_XMP    = "XML:com.adobe.xmp\0";
	private const PNG_HEADER = "\x89PNG\r\n\x1A\n";

	/**
	 * ImageMagick's profile of XMP, which the Detector reads as a packet.
	 */
	private const PNG_PROFILE = 'Raw profile type xmp';

	/**
	 * Most `DigitalSourceType` and `AISystemUsed` property chunks read in a
	 * PNG: as many text chunks as the Detector reads. ImageMagick writes one
	 * of each.
	 */
	private const MAX_PROPERTY_CHUNKS = 32;

	/**
	 * Largest property chunk read: enough to inflate its text cap from data
	 * that barely compresses.
	 */
	private const MAX_PROPERTY_LENGTH = 2 * GenerationParameters::MAX_TEXT_LENGTH + PngReader::KEYWORD_PROBE;

	/**
	 * The IPTC properties written, by local name.
	 */
	private const SOURCE_TYPE = 'DigitalSourceType';
	private const AI_SYSTEM   = 'AISystemUsed';

	/**
	 * Bytes kept of a value in a packet: what a refusal shows, and the end of
	 * a character that starts within it. No value written is that long, so a
	 * cut one always differs. Values can be nested, each holding a copy of the
	 * text inside it, so whole ones would take hundreds of MiB.
	 */
	private const MAX_VALUE = WriteRefused::MAX_EXISTING_BYTES + 3;

	/**
	 * Flags in the first byte of a WebP `VP8X` chunk.
	 */
	private const WEBP_ALPHA     = 0x10;
	private const WEBP_XMP       = 0x04;
	private const WEBP_ANIMATION = 0x02;

	/**
	 * Largest RIFF size of a WebP: the specification stops at 2^32 - 10.
	 */
	private const MAX_RIFF_SIZE = 0xFFFFFFF6;

	private const IPTC     = 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/';
	private const RDF      = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
	private const META     = 'adobe:ns:meta/';
	private const XMP_NOTE = 'http://ns.adobe.com/xmp/note/';

	/**
	 * Writes the marked image to a new temporary file in $directory, with
	 * the permissions of $source, and returns its path; null when $source
	 * already carries these values and nothing needs writing. $source is
	 * never changed: the caller renames the temporary file into place.
	 *
	 * @param string      $source    JPEG, PNG or WebP to read.
	 * @param string      $directory Where to create the temporary file.
	 * @param IptcOrigin  $origin    Digital Source Type to add.
	 * @param string|null $ai_system AI system name to add, or null.
	 * @param array|null  $recorded  Width and height WordPress recorded for the file, or null when it recorded none.
	 *
	 * @phpstan-param array{int, int}|null $recorded
	 *
	 * @throws WriteRefused When the file is not written; no temporary file is left.
	 */
	public function prepare( string $source, string $directory, IptcOrigin $origin, ?string $ai_system, ?array $recorded = null ): ?string {
		$format = self::format( $source );
		if ( ! is_dir( $directory ) || ! is_writable( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checked before tempnam(), which would otherwise fall back to the system temp directory with a notice.
			throw new WriteRefused( Refusal::Io, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$input = fopen( $source, 'rb' );
		$temp  = tempnam( $directory, '.imprinta-' );
		if ( false === $input || false === $temp ) {
			if ( false !== $input ) {
				fclose( $input );
			}
			if ( false !== $temp ) {
				self::remove( $temp );
			}
			throw new WriteRefused( Refusal::Io, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$output  = fopen( $temp, 'wb' );
		$changed = false;
		$done    = false;
		try {
			if ( false === $output ) {
				throw new WriteRefused( Refusal::Io, $format );
			}
			$changed = $this->mark( $input, $output, $origin, $ai_system, $recorded );
			$closed  = fclose( $output );
			$output  = false;
			if ( ! $closed ) {
				throw new WriteRefused( Refusal::Io, $format );
			}
			$done = true;
		} finally {
			fclose( $input );
			if ( false !== $output ) {
				fclose( $output );
			}
			if ( ! $done ) {
				self::remove( $temp );
			}
		}

		$permissions = fileperms( $source );
		if ( ! $changed || ! chmod( $temp, false === $permissions ? 0644 : $permissions & 0777 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- The new file keeps the mode of the file it replaces.
			self::remove( $temp );
			if ( $changed ) {
				throw new WriteRefused( Refusal::Io, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}

			return null;
		}

		return $temp;
	}

	/**
	 * Copies the image from $input to $output with the values added, both
	 * seekable streams. Returns false, writing nothing, when the image
	 * already carries them.
	 *
	 * @param resource    $input     Image (untrusted).
	 * @param resource    $output    Empty stream for the result.
	 * @param IptcOrigin  $origin    Digital Source Type to add.
	 * @param string|null $ai_system AI system name to add, or null.
	 * @param array|null  $recorded  Width and height WordPress recorded for the file, or null when it recorded none.
	 *
	 * @phpstan-param array{int, int}|null $recorded
	 *
	 * An AI system name that is not plain UTF-8 text within its budget is an
	 * InvalidArgumentException: the REST route validates it first.
	 *
	 * @throws WriteRefused When the image is refused; $output may then hold part of it.
	 */
	public function mark( $input, $output, IptcOrigin $origin, ?string $ai_system, ?array $recorded = null ): bool {
		$ai_system = self::name( $ai_system );
		$stat      = fstat( $input );
		$size      = false === $stat ? 0 : (int) $stat['size'];
		$head      = $size >= 8 ? self::read( $input, 0, min( 12, $size ), '' ) : '';

		if ( str_starts_with( $head, "\xFF\xD8\xFF" ) ) {
			return $this->mark_jpeg( $input, $output, $size, $origin, $ai_system );
		}
		if ( str_starts_with( $head, self::PNG_HEADER ) ) {
			return $this->mark_png( $input, $output, $size, $origin, $ai_system );
		}
		if ( str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8 ) ) {
			return $this->mark_webp( $input, $output, $size, $origin, $ai_system, $recorded );
		}

		throw new WriteRefused( Refusal::UnsupportedFormat ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
	}

	/**
	 * Walks the JPEG segments up to the image data, then writes the XMP
	 * segment in place of the old one, or after the leading APP0 and Exif
	 * segments when there was none.
	 *
	 * An index of other pictures states their offsets from its own place. A
	 * new segment always goes before it, so index and pictures move together;
	 * an XMP segment that changes after it would move the pictures alone.
	 *
	 * @param resource    $input     Image.
	 * @param resource    $output    Result.
	 * @param int         $size      Size of the image in bytes.
	 * @param IptcOrigin  $origin    Digital Source Type.
	 * @param string|null $ai_system AI system name.
	 *
	 * @throws WriteRefused When the JPEG is refused.
	 */
	private function mark_jpeg( $input, $output, int $size, IptcOrigin $origin, ?string $ai_system ): bool {
		$format   = 'JPEG';
		$offset   = 2;
		$xmp      = null;
		$insert   = 2;
		$in_front = true;
		$indexed  = false; // An index of other pictures was found.
		$stranded = false; // It was found before the XMP segment.

		while ( true ) {
			$marker = self::read( $input, $offset, 2, $format );
			if ( "\xFF" !== $marker[0] ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$code = ord( $marker[1] );
			if ( 0xFF === $code ) { // A fill byte.
				++$offset;
				continue;
			}
			if ( 0xDA === $code ) { // Start of scan: the metadata is behind.
				break;
			}
			if ( 0xD9 === $code || 0xD8 === $code ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			if ( 0x01 === $code || ( $code >= 0xD0 && $code <= 0xD7 ) ) { // No length.
				$offset  += 2;
				$in_front = false;
				continue;
			}

			$length = self::u16( self::read( $input, $offset + 2, 2, $format ) );
			$end    = $offset + 2 + $length;
			if ( $length < 2 || $end > $size ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}

			$payload = $length - 2;
			$start   = $payload > 0 ? self::read( $input, $offset + 4, min( $payload, strlen( self::XMP_EXT_ID ) ), $format ) : '';
			if ( 0xE1 === $code && str_starts_with( $start, self::XMP_EXT_ID ) ) {
				throw new WriteRefused( Refusal::ExtendedXmp, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			if ( 0xE1 === $code && str_starts_with( $start, self::XMP_ID ) ) {
				if ( null !== $xmp ) {
					throw new WriteRefused( Refusal::MultiplePackets, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
				}
				$xmp      = array( $offset, $end );
				$stranded = $indexed;
			}
			if ( 0xE2 === $code && str_starts_with( $start, self::JPEG_INDEX ) ) {
				$indexed = true;
			}
			if ( 0xEB === $code && str_starts_with( $start, 'JP' ) ) { // APP11 JUMBF: where C2PA lives.
				throw new WriteRefused( Refusal::C2pa, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}

			// The new segment goes after APP0 (JFIF) and Exif, which readers expect first.
			$in_front = $in_front && ( 0xE0 === $code || ( 0xE1 === $code && null === $xmp ) );
			if ( $in_front ) {
				$insert = $end;
			}
			$offset = $end;
		}

		$at  = $xmp[0] ?? $insert;
		$end = $xmp[1] ?? $insert;
		$xml = null === $xmp ? '' : self::read( $input, $at + 4 + strlen( self::XMP_ID ), $end - $at - 4 - strlen( self::XMP_ID ), $format );

		$packet = $this->packet( $xml, $origin, $ai_system, $format );
		if ( null === $packet ) {
			return false;
		}
		if ( $stranded ) {
			throw new WriteRefused( Refusal::PictureIndex, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		$segment = self::XMP_ID . $packet;
		if ( strlen( $segment ) > self::MAX_JPEG_PAYLOAD ) {
			throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		self::copy( $input, $output, 0, $at, $format );
		self::put( $output, "\xFF\xE1" . pack( 'n', strlen( $segment ) + 2 ) . $segment, $format );
		self::copy( $input, $output, $end, $size - $end, $format );

		return true;
	}

	/**
	 * Walks the PNG chunks up to IEND, then writes the XMP `iTXt` chunk in
	 * place of the old one, or before the first IDAT when there was none. The
	 * other places where the Detector reads a Digital Source Type or an AI
	 * System Used are checked too, and stay as they are.
	 *
	 * @param resource    $input     Image.
	 * @param resource    $output    Result.
	 * @param int         $size      Size of the image in bytes.
	 * @param IptcOrigin  $origin    Digital Source Type.
	 * @param string|null $ai_system AI system name.
	 *
	 * @throws WriteRefused When the PNG is refused.
	 */
	private function mark_png( $input, $output, int $size, IptcOrigin $origin, ?string $ai_system ): bool {
		$format = 'PNG';
		$offset = 8;
		$xmp    = null;
		$idat   = null;
		$others = array(); // Where the other packets are, by keyword.
		$chunks = array(); // Where the property chunks are, and the property of each.

		while ( true ) {
			$header = self::read( $input, $offset, 8, $format );
			$length = self::u32( substr( $header, 0, 4 ) );
			$type   = substr( $header, 4, 4 );
			$end    = $offset + 12 + $length;
			if ( $length > 0x7FFFFFFF || $end > $size || 1 !== preg_match( '/^[A-Za-z]{4}$/D', $type ) ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			if ( 'caBX' === $type ) {
				throw new WriteRefused( Refusal::C2pa, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$keyword = in_array( $type, array( 'tEXt', 'zTXt', 'iTXt' ), true )
				? strstr( self::read( $input, $offset + 8, min( PngReader::KEYWORD_PROBE, $length ), $format ), "\0", true )
				: false;
			if ( 'iTXt' === $type && rtrim( self::PNG_XMP, "\0" ) === $keyword ) {
				if ( null !== $xmp ) {
					throw new WriteRefused( Refusal::MultiplePackets, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
				}
				$xmp = array( $offset, $end );
			} elseif ( rtrim( self::PNG_XMP, "\0" ) === $keyword || self::PNG_PROFILE === $keyword ) {
				if ( isset( $others[ $keyword ] ) ) {
					throw new WriteRefused( Refusal::MultiplePackets, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
				}
				$others[ $keyword ] = array( $offset, $type, $length );
			} elseif ( false !== $keyword && in_array( PngProperties::field( $keyword ), array( self::SOURCE_TYPE, self::AI_SYSTEM ), true ) ) {
				if ( count( $chunks ) >= self::MAX_PROPERTY_CHUNKS ) {
					throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
				}
				$chunks[] = array( $offset, $type, $length, (string) PngProperties::field( $keyword ) );
			}
			if ( 'IDAT' === $type ) {
				$idat ??= $offset;
			}
			if ( 'IEND' === $type ) {
				break;
			}
			$offset = $end;
		}
		if ( null === $idat ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$at  = $xmp[0] ?? $idat;
		$end = $xmp[1] ?? $idat;
		$xml = '';
		if ( null !== $xmp ) {
			if ( $end - $at - 12 > self::MAX_PACKET + 1024 ) {
				throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$xml = self::itxt_text( self::read( $input, $at + 8, $end - $at - 12, $format ), $format );
		}

		$declared = array(
			self::SOURCE_TYPE => array(),
			self::AI_SYSTEM   => array(),
		);
		foreach ( $others as $keyword => [ $offset, $type, $length ] ) {
			$xpath = self::xpath( self::other_packet( $input, $offset, $type, $length, self::PNG_PROFILE === $keyword, $format ), $format );
			foreach ( array_keys( $declared ) as $property ) {
				array_push( $declared[ $property ], ...self::values( $xpath, $property ) );
			}
			unset( $xpath ); // One packet in memory at a time.
		}
		foreach ( $chunks as [ $offset, $type, $length, $property ] ) {
			$value = self::property_text( $input, $offset, $type, $length, $format );
			if ( '' !== $value ) {
				$declared[ $property ][] = $value;
			}
		}

		$packet = $this->packet( $xml, $origin, $ai_system, $format, $declared );
		if ( null === $packet ) {
			return false;
		}
		$data = self::PNG_XMP . "\0\0\0\0" . $packet;

		self::copy( $input, $output, 0, $at, $format );
		self::put( $output, pack( 'N', strlen( $data ) ) . 'iTXt' . $data . pack( 'N', crc32( 'iTXt' . $data ) ), $format );
		self::copy( $input, $output, $end, $size - $end, $format );

		return true;
	}

	/**
	 * Walks the WebP chunks up to the end of the RIFF, then writes the `XMP `
	 * chunk in place of the old one, or after the image data and any `EXIF`
	 * when there was none, and sets the XMP flag of `VP8X`. A simple-format
	 * image gets a `VP8X` chunk with the size its own data states.
	 *
	 * @param resource    $input     Image.
	 * @param resource    $output    Result.
	 * @param int         $size      Size of the image in bytes.
	 * @param IptcOrigin  $origin    Digital Source Type.
	 * @param string|null $ai_system AI system name.
	 * @param array|null  $recorded  Width and height WordPress recorded, or null.
	 *
	 * @phpstan-param array{int, int}|null $recorded
	 *
	 * @throws WriteRefused When the WebP is refused.
	 */
	private function mark_webp( $input, $output, int $size, IptcOrigin $origin, ?string $ai_system, ?array $recorded ): bool {
		$format = 'WebP';
		if ( self::u32le( self::read( $input, 4, 4, $format ) ) !== $size - 8 ) { // Cut short, or bytes after the RIFF.
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$offset    = 12;
		$chunks    = 0;
		$canvas    = null; // Of VP8X: width, height and flags.
		$image     = null; // Of the still image: width, height and whether it has alpha.
		$animation = false;
		$frames    = 0;
		$xmp       = null;
		$insert    = 0;

		while ( $offset < $size ) {
			$header = self::read( $input, $offset, 8, $format );
			$type   = substr( $header, 0, 4 );
			$length = self::u32le( substr( $header, 4 ) );
			$data   = $offset + 8;
			$end    = $data + $length + ( $length % 2 );
			if ( $end > $size || ++$chunks > WebpReader::MAX_CHUNKS ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}

			switch ( $type ) {
				case 'C2PA':
					throw new WriteRefused( Refusal::C2pa, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
				case 'XMP ':
					if ( null !== $xmp ) {
						throw new WriteRefused( Refusal::MultiplePackets, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
					}
					$xmp = array( $offset, $end, $length );
					break;
				case 'VP8X':
					if ( 12 !== $offset || 10 !== $length ) {
						throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
					}
					$bytes  = self::read( $input, $data, 10, $format );
					$canvas = array( 1 + self::u24le( $bytes, 4 ), 1 + self::u24le( $bytes, 7 ), ord( $bytes[0] ) );
					break;
				case 'VP8 ':
				case 'VP8L':
					if ( null !== $image ) {
						throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
					}
					$image  = self::webp_image( $type, self::read( $input, $data, min( $length, 10 ), $format ), $format );
					$insert = $end;
					break;
				case 'ANIM':
					$animation = true;
					break;
				case 'ANMF':
					$frame = $length < 16 || null === $canvas ? null : self::read( $input, $data, 12, $format );
					if ( null === $frame
						|| 2 * self::u24le( $frame, 0 ) + 1 + self::u24le( $frame, 6 ) > $canvas[0]
						|| 2 * self::u24le( $frame, 3 ) + 1 + self::u24le( $frame, 9 ) > $canvas[1] ) {
						throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
					}
					++$frames;
					$insert = $end;
					break;
				case 'EXIF':
					$insert = $end;
					break;
			}
			$offset = $end;
		}

		// The Detector must reach the new chunks too.
		if ( $chunks + ( null === $xmp ? 1 : 0 ) + ( null === $canvas ? 1 : 0 ) > WebpReader::MAX_CHUNKS ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		if ( null === $canvas ) { // Simple format: the image and nothing else.
			if ( null === $image || 1 !== $chunks ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			if ( null !== $recorded && array( $image[0], $image[1] ) !== $recorded ) {
				throw new WriteRefused( Refusal::SizeMismatch, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$flags = self::WEBP_XMP | ( $image[2] ? self::WEBP_ALPHA : 0 );
			$vp8x  = chr( $flags ) . "\0\0\0" . substr( pack( 'V', $image[0] - 1 ), 0, 3 ) . substr( pack( 'V', $image[1] - 1 ), 0, 3 );
			$body  = 12;
		} else {
			$animated = 0 !== ( $canvas[2] & self::WEBP_ANIMATION );
			$whole    = $animated
				? $animation && $frames > 0 && null === $image
				: ! $animation && 0 === $frames && null !== $image && $image[0] === $canvas[0] && $image[1] === $canvas[1];
			if ( ! $whole ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$vp8x = chr( $canvas[2] | self::WEBP_XMP ) . self::read( $input, 21, 9, $format );
			$body = 30;
		}

		$at  = $xmp[0] ?? $insert;
		$end = $xmp[1] ?? $insert;
		$xml = '';
		if ( null !== $xmp ) {
			if ( $xmp[2] > self::MAX_PACKET ) {
				throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$xml = self::read( $input, $at + 8, $xmp[2], $format );
		}

		$packet = $this->packet( $xml, $origin, $ai_system, $format );
		if ( null === $packet ) {
			return false;
		}
		$head  = 'WEBPVP8X' . pack( 'V', 10 ) . $vp8x;
		$chunk = 'XMP ' . pack( 'V', strlen( $packet ) ) . $packet . ( strlen( $packet ) % 2 ? "\0" : '' );
		$riff  = strlen( $head ) + $at - $body + strlen( $chunk ) + $size - $end;
		if ( $riff > self::MAX_RIFF_SIZE ) {
			throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		self::put( $output, 'RIFF' . pack( 'V', $riff ) . $head, $format );
		self::copy( $input, $output, $body, $at - $body, $format );
		self::put( $output, $chunk, $format );
		self::copy( $input, $output, $end, $size - $end, $format );

		return true;
	}

	/**
	 * Width, height and whether there is alpha, as the image data of a still
	 * WebP states them. A `VP8 ` chunk never says there is alpha: that is in
	 * `ALPH`, which only the extended format has.
	 *
	 * @param string $type   `VP8 ` or `VP8L`.
	 * @param string $start  First bytes of the chunk data, at most 10 (untrusted).
	 * @param string $format Format name.
	 * @return array{int, int, bool}
	 *
	 * @throws WriteRefused When the header is cut or is not one of a still image.
	 */
	private static function webp_image( string $type, string $start, string $format ): array {
		if ( 'VP8L' === $type ) {
			// 0x2F, then 14 bits each for width and height less one, 1 of alpha, 3 of version.
			$bits = strlen( $start ) >= 5 && "\x2F" === $start[0] ? self::u32le( substr( $start, 1, 4 ) ) : null;
			if ( null === $bits || 0 !== $bits >> 29 ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}

			return array( 1 + ( $bits & 0x3FFF ), 1 + ( ( $bits >> 14 ) & 0x3FFF ), 0 !== ( $bits & 1 << 28 ) );
		}

		// Three bytes whose lowest bit is 0 for a key frame, the start code, then 14 bits of size and 2 of scaling, twice.
		if ( strlen( $start ) < 10 || 0 !== ( ord( $start[0] ) & 1 ) || "\x9D\x01\x2A" !== substr( $start, 3, 3 ) ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		$width  = ( ord( $start[6] ) | ord( $start[7] ) << 8 ) & 0x3FFF;
		$height = ( ord( $start[8] ) | ord( $start[9] ) << 8 ) & 0x3FFF;
		if ( 0 === $width || 0 === $height ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		return array( $width, $height, false );
	}

	/**
	 * The XMP text of a PNG `iTXt` chunk, inflated under a cap when it is
	 * compressed.
	 *
	 * @param string $data   Chunk data.
	 * @param string $format Format name.
	 *
	 * @throws WriteRefused When the chunk is malformed or inflates past the cap.
	 */
	private static function itxt_text( string $data, string $format ): string {
		$at       = strlen( self::PNG_XMP );
		$language = strlen( $data ) >= $at + 2 ? strpos( $data, "\0", $at + 2 ) : false;
		$keyword  = false === $language ? false : strpos( $data, "\0", $language + 1 );
		if ( false === $keyword ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$text       = substr( $data, $keyword + 1 );
		$compressed = ord( $data[ $at ] );
		$method     = ord( $data[ $at + 1 ] );
		if ( 0 === $compressed ) {
			return $text;
		}
		if ( 1 !== $compressed || 0 !== $method ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		try {
			[ $xml, $cut, $ended ] = Inflater::inflate( $text, self::MAX_PACKET );
		} catch ( UnreadableFile ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		if ( $cut ) {
			throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		if ( ! $ended ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		return $xml;
	}

	/**
	 * The body of a PNG text chunk that may declare a value, and whether it is
	 * zlib data. What a damaged one declares cannot be known, so it is refused,
	 * a bad CRC included.
	 *
	 * @param resource $input  Image.
	 * @param int      $offset Chunk start.
	 * @param string   $type   Chunk type.
	 * @param int      $length Chunk data length, already checked against the file.
	 * @param int      $max    Largest length accepted.
	 * @param string   $format Format name.
	 * @return array{string, bool}
	 *
	 * @throws WriteRefused When the chunk is damaged or over $max.
	 */
	private static function text_chunk( $input, int $offset, string $type, int $length, int $max, string $format ): array {
		if ( $length > $max ) {
			throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		$data = self::read( $input, $offset + 8, $length, $format );
		if ( hash( 'crc32b', $type . $data, true ) !== self::read( $input, $offset + 8 + $length, 4, $format ) ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		try {
			return PngReader::text_body( $type, $data );
		} catch ( UnreadableFile ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
	}

	/**
	 * An XMP packet of a PNG that is read but never written: the one in
	 * ImageMagick's profile, or one under the XMP keyword outside `iTXt`.
	 *
	 * @param resource $input   Image.
	 * @param int      $offset  Chunk start.
	 * @param string   $type    Chunk type.
	 * @param int      $length  Chunk data length.
	 * @param bool     $profile Whether it is a raw profile.
	 * @param string   $format  Format name.
	 *
	 * @throws WriteRefused When it is damaged or over MAX_PACKET.
	 */
	private static function other_packet( $input, int $offset, string $type, int $length, bool $profile, string $format ): string {
		[ $text, $compressed ] = self::text_chunk( $input, $offset, $type, $length, RawProfile::max_text( self::MAX_PACKET ) + PngReader::KEYWORD_PROBE, $format );

		try {
			$header = $profile ? RawProfile::from_head( $compressed ? Inflater::inflate( $text, RawProfile::MAX_HEADER )[0] : $text ) : null;
			$size   = null === $header ? self::MAX_PACKET : $header->length;
			if ( $size > self::MAX_PACKET ) {
				throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			if ( $compressed ) {
				// One byte over is enough for the text to be refused.
				[ $text ] = ( new InflateBudget() )->inflate( $text, 1 + ( null === $header ? $size : $header->text_limit() ) );
			}

			if ( null === $header && strlen( $text ) > self::MAX_PACKET ) { // Cut: the part read may be blank and the rest not.
				throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}

			return null === $header ? $text : $header->decode( $text );
		} catch ( UnreadableFile ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
	}

	/**
	 * The value of a PNG property chunk, trimmed and decoded as the Detector
	 * does it (ADR 0016).
	 *
	 * @param resource $input  Image.
	 * @param int      $offset Chunk start.
	 * @param string   $type   Chunk type.
	 * @param int      $length Chunk data length.
	 * @param string   $format Format name.
	 *
	 * @throws WriteRefused When the chunk is damaged or its text over the cap.
	 */
	private static function property_text( $input, int $offset, string $type, int $length, string $format ): string {
		[ $text, $compressed ] = self::text_chunk( $input, $offset, $type, $length, self::MAX_PROPERTY_LENGTH, $format );
		$cut                   = strlen( $text ) > GenerationParameters::MAX_TEXT_LENGTH;
		$ended                 = true;
		if ( $compressed ) {
			try {
				[ $text, $cut, $ended ] = Inflater::inflate( $text, GenerationParameters::MAX_TEXT_LENGTH );
			} catch ( UnreadableFile ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
		}
		if ( $cut || ! $ended ) {
			throw new WriteRefused( $cut ? Refusal::TooLarge : Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		return Latin1Fallback::decode_start( trim( $text ), WriteRefused::MAX_EXISTING_BYTES );
	}

	/**
	 * The XMP packet with the values added, wrapped in `xpacket`; null when
	 * the file already carries them. Every other property stays.
	 *
	 * @param string      $xml       Existing packet (untrusted), '' for none.
	 * @param IptcOrigin  $origin    Digital Source Type.
	 * @param string|null $ai_system AI system name.
	 * @param string      $format    Format name.
	 * @param array       $elsewhere Values the file declares outside this packet, by property.
	 *
	 * @phpstan-param array{DigitalSourceType?: list<string>, AISystemUsed?: list<string>} $elsewhere
	 *
	 * @throws WriteRefused When the packet is unsafe or ambiguous, or the file says something else.
	 */
	private function packet( string $xml, IptcOrigin $origin, ?string $ai_system, string $format, array $elsewhere = array() ): ?string {
		$xpath    = self::xpath( $xml, $format );
		$document = $xpath->document;

		$has_type = false;
		foreach ( array_merge( self::values( $xpath, self::SOURCE_TYPE ), $elsewhere[ self::SOURCE_TYPE ] ?? array() ) as $value ) {
			if ( strlen( $value ) > WriteRefused::MAX_EXISTING_BYTES || self::code( $value ) !== strtolower( $origin->code() ) ) { // A cut value is never the same.
				throw new WriteRefused( Refusal::DifferentSourceType, $format, self::shown( $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$has_type = true;
		}

		$has_name = null === $ai_system;
		foreach ( null === $ai_system ? array() : array_merge( self::values( $xpath, self::AI_SYSTEM ), $elsewhere[ self::AI_SYSTEM ] ?? array() ) as $value ) {
			if ( $value !== $ai_system ) {
				throw new WriteRefused( Refusal::DifferentAiSystem, $format, self::shown( $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$has_name = true;
		}

		if ( $has_type && $has_name ) {
			return null;
		}

		$description = self::description( $document, $xpath, $format );
		if ( ! $has_type ) {
			$description->setAttributeNS( self::IPTC, 'Iptc4xmpExt:DigitalSourceType', $origin->uri() );
		}
		if ( ! $has_name ) {
			$description->setAttributeNS( self::IPTC, 'Iptc4xmpExt:AISystemUsed', (string) $ai_system );
		}

		$root   = $document->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		$body   = null === $root ? false : $document->saveXML( $root );
		$packet = "<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n" . $body . "\n<?xpacket end=\"w\"?>";
		if ( false === $body || strlen( $packet ) > self::MAX_PACKET ) {
			throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		return $packet;
	}

	/**
	 * The packet ready to be queried, once it is known that the file can be
	 * written beside it.
	 *
	 * @param string $xml    Existing packet (untrusted), '' for none.
	 * @param string $format Format name.
	 *
	 * @throws WriteRefused When the packet is unsafe, continues elsewhere or refers to a C2PA manifest.
	 */
	private static function xpath( string $xml, string $format ): DOMXPath {
		$xpath = new DOMXPath( self::document( $xml, $format ) );
		$xpath->registerNamespace( 'rdf', self::RDF );
		$xpath->registerNamespace( 'iptc', self::IPTC );
		$xpath->registerNamespace( 'xmpNote', self::XMP_NOTE );

		if ( self::count( $xpath, '//xmpNote:HasExtendedXMP' ) + self::count( $xpath, '//@xmpNote:HasExtendedXMP' ) > 0 ) {
			throw new WriteRefused( Refusal::ExtendedXmp, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		if ( '' !== trim( $xml, " \t\r\n\0" ) && self::has_remote_reference( $xml ) ) {
			throw new WriteRefused( Refusal::C2pa, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		return $xpath;
	}

	/**
	 * The packet parsed, or a new empty one. No DTD, no entity, no network.
	 *
	 * @param string $xml    Existing packet (untrusted), '' for none.
	 * @param string $format Format name.
	 *
	 * @throws WriteRefused When the packet is too large, has a DTD or is not XML.
	 */
	private static function document( string $xml, string $format ): DOMDocument {
		$document = new DOMDocument( '1.0', 'UTF-8' );
		if ( '' === trim( $xml, " \t\r\n\0" ) ) {
			$document->loadXML( '<x:xmpmeta xmlns:x="' . self::META . '"><rdf:RDF xmlns:rdf="' . self::RDF . '"><rdf:Description rdf:about=""/></rdf:RDF></x:xmpmeta>' );
			$document->encoding = 'UTF-8';

			return $document;
		}
		if ( strlen( $xml ) > self::MAX_PACKET ) {
			throw new WriteRefused( Refusal::TooLarge, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		if ( 1 === preg_match( '/<!\s*(DOCTYPE|ENTITY)/i', $xml ) ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$previous = libxml_use_internal_errors( true );
		try {
			$loaded = $document->loadXML( rtrim( $xml, " \t\r\n\0" ), LIBXML_NONET );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		if ( ! $loaded || null === $document->documentElement ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		$document->encoding = 'UTF-8'; // A packet has no XML declaration: keep names as UTF-8, not character references.

		return $document;
	}

	/**
	 * The `rdf:Description` to add to: the first one, or a new one in
	 * `rdf:RDF`.
	 *
	 * @param DOMDocument $document Packet.
	 * @param DOMXPath    $xpath    Its XPath.
	 * @param string      $format   Format name.
	 *
	 * @throws WriteRefused When the packet has no `rdf:RDF`.
	 */
	private static function description( DOMDocument $document, DOMXPath $xpath, string $format ): DOMElement {
		$found = $xpath->query( '//rdf:Description' );
		$first = false === $found ? null : $found->item( 0 );
		if ( $first instanceof DOMElement ) {
			return $first;
		}

		$rdf  = $xpath->query( '//rdf:RDF' );
		$root = false === $rdf ? null : $rdf->item( 0 );
		if ( ! $root instanceof DOMElement ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		$description = $document->createElementNS( self::RDF, 'rdf:Description' );
		$description->setAttributeNS( self::RDF, 'rdf:about', '' );
		$root->appendChild( $description );

		return $description;
	}

	/**
	 * Every value of an IPTC Extension property, as an attribute or an
	 * element (text or `rdf:resource`), trimmed and cut to MAX_VALUE, empty
	 * ones left out.
	 *
	 * @param DOMXPath $xpath    Packet.
	 * @param string   $property Local name.
	 * @return list<string>
	 */
	private static function values( DOMXPath $xpath, string $property ): array {
		$values = array();
		// Not a union of elements and attributes: libxml merges one in quadratic time.
		$elements = $xpath->query( sprintf( '//*[self::iptc:%1$s or @iptc:%1$s]', $property ) );
		foreach ( false === $elements ? array() : $elements as $element ) {
			if ( ! $element instanceof DOMElement ) {
				continue;
			}
			$found = array(); // In document order: an element comes before its attributes.
			if ( $property === $element->localName && self::IPTC === $element->namespaceURI ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				$found[] = $element->hasAttributeNS( self::RDF, 'resource' )
					? $element->getAttributeNS( self::RDF, 'resource' )
					: (string) $element->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			}
			$found[] = $element->getAttributeNS( self::IPTC, $property );
			foreach ( $found as $value ) {
				$value = trim( $value );
				if ( '' !== $value ) {
					$values[] = substr( $value, 0, self::MAX_VALUE );
				}
			}
		}

		return $values;
	}

	/**
	 * Whether the packet holds a Remote manifest reference, read as the
	 * Detector reads it (ADR 0010): every `dcterms:provenance` value, as an
	 * attribute, an element's text or `rdf:resource`, or `rdf:li` items of a
	 * Bag, Seq or Alt; one valid https URI among them is enough.
	 *
	 * @param string $xml Existing packet (untrusted), already checked for DTDs and size.
	 */
	private static function has_remote_reference( string $xml ): bool {
		try {
			$values = XmpParser::parse( $xml )->provenance;
		} catch ( UnreadableFile ) {
			return false; // The writer's own parse refuses what cannot be read.
		}
		foreach ( $values as $value ) {
			if ( DetectionResult::is_remote_manifest_uri( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How many nodes an XPath query finds.
	 *
	 * @param DOMXPath $xpath Packet.
	 * @param string   $query Query.
	 */
	private static function count( DOMXPath $xpath, string $query ): int {
		$nodes = $xpath->query( $query );

		return false === $nodes ? 0 : $nodes->length;
	}

	/**
	 * The IPTC code of a Digital Source Type value, lower case: the full URI
	 * (http or https, optional trailing slash), the QCode or the bare code.
	 *
	 * @param string $value Value from the file.
	 */
	private static function code( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = (string) preg_replace( '#^(https?://cv\.iptc\.org/newscodes/digitalsourcetype/|digsrctype:)#', '', $value );

		return rtrim( $value, '/' );
	}

	/**
	 * An existing value as it may be shown: valid UTF-8 within its budget.
	 *
	 * @param string $value Value from the file.
	 */
	private static function shown( string $value ): string {
		return BoundedText::cut( $value, WriteRefused::MAX_EXISTING_BYTES );
	}

	/**
	 * The AI system name to write: trimmed, null when empty.
	 *
	 * @param string|null $name Name from the request.
	 *
	 * @throws InvalidArgumentException When it is not plain UTF-8 text within its budget.
	 */
	private static function name( ?string $name ): ?string {
		$name = null === $name ? '' : trim( $name );
		if ( '' === $name ) {
			return null;
		}
		if ( strlen( $name ) > WriteRecord::MAX_AI_SYSTEM_BYTES || 1 !== preg_match( '/^[^\p{Cc}]+$/uD', $name ) ) {
			throw new InvalidArgumentException( 'The AI system name must be plain text within its byte budget.' );
		}

		return $name;
	}

	/**
	 * The format of a file, as a name for messages.
	 *
	 * @param string $path File.
	 *
	 * @throws WriteRefused When the file is not a JPEG, a PNG or a WebP, or cannot be read.
	 */
	private static function format( string $path ): string {
		try {
			$format = FormatSniffer::sniff( BoundedReader::open( $path ) );
		} catch ( UnreadableFile ) {
			throw new WriteRefused( Refusal::Io ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$name = match ( $format ) {
			ImageFormat::Jpeg => 'JPEG',
			ImageFormat::Png  => 'PNG',
			ImageFormat::Webp => 'WebP',
			ImageFormat::Avif => 'AVIF',
			ImageFormat::Heif => 'HEIC',
			null              => '',
		};
		if ( ! in_array( $name, array( 'JPEG', 'PNG', 'WebP' ), true ) ) {
			throw new WriteRefused( Refusal::UnsupportedFormat, $name ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		return $name;
	}

	/**
	 * Exactly $length bytes at $offset.
	 *
	 * @param resource $stream Stream.
	 * @param int      $offset Offset.
	 * @param int      $length Length, at least 0.
	 * @param string   $format Format name.
	 *
	 * @throws WriteRefused When the stream ends first.
	 */
	private static function read( $stream, int $offset, int $length, string $format ): string {
		if ( 0 === $length ) {
			return '';
		}
		if ( $length < 0 || 0 !== fseek( $stream, $offset ) ) {
			throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$bytes = '';
		$read  = 0;
		while ( $read < $length ) {
			$chunk = fread( $stream, max( 1, min( self::STEP, $length - $read ) ) );
			if ( false === $chunk || '' === $chunk ) {
				throw new WriteRefused( Refusal::Malformed, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
			}
			$bytes .= $chunk;
			$read  += strlen( $chunk );
		}

		return $bytes;
	}

	/**
	 * Copies $length bytes from $offset, a step at a time.
	 *
	 * @param resource $input  Image.
	 * @param resource $output Result.
	 * @param int      $offset Offset.
	 * @param int      $length Length.
	 * @param string   $format Format name.
	 *
	 * @throws WriteRefused When a read or a write fails.
	 */
	private static function copy( $input, $output, int $offset, int $length, string $format ): void {
		for ( $done = 0; $done < $length; $done += self::STEP ) {
			self::put( $output, self::read( $input, $offset + $done, min( self::STEP, $length - $done ), $format ), $format );
		}
	}

	/**
	 * Writes every byte.
	 *
	 * @param resource $output Result.
	 * @param string   $bytes  Bytes.
	 * @param string   $format Format name.
	 *
	 * @throws WriteRefused When the stream does not take them all.
	 */
	private static function put( $output, string $bytes, string $format ): void {
		if ( strlen( $bytes ) !== fwrite( $output, $bytes ) ) {
			throw new WriteRefused( Refusal::Io, $format ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
	}

	/**
	 * A big-endian 16-bit integer.
	 *
	 * @param string $bytes Two bytes.
	 */
	private static function u16( string $bytes ): int {
		return ( ord( $bytes[0] ) << 8 ) | ord( $bytes[1] );
	}

	/**
	 * A big-endian 32-bit integer.
	 *
	 * @param string $bytes Four bytes.
	 */
	private static function u32( string $bytes ): int {
		return ( ord( $bytes[0] ) << 24 ) | ( ord( $bytes[1] ) << 16 ) | ( ord( $bytes[2] ) << 8 ) | ord( $bytes[3] );
	}

	/**
	 * A little-endian 32-bit integer.
	 *
	 * @param string $bytes Four bytes.
	 */
	private static function u32le( string $bytes ): int {
		return self::u32( strrev( $bytes ) );
	}

	/**
	 * A little-endian 24-bit integer.
	 *
	 * @param string $bytes  Bytes read.
	 * @param int    $offset Where it starts, with three bytes there.
	 */
	private static function u24le( string $bytes, int $offset ): int {
		return self::u32le( substr( $bytes, $offset, 3 ) . "\0" );
	}

	/**
	 * Deletes one of our temporary files.
	 *
	 * @param string $path Temporary file.
	 */
	private static function remove( string $path ): void {
		if ( is_file( $path ) ) {
			unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Our own temporary file; the unit suite has no WordPress.
		}
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fread
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
}
