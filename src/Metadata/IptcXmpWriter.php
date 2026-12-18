<?php
/**
 * Writes IPTC Extension properties into JPEG and PNG XMP packets.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Metadata;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Updates XMP in JPEG APP1 segments or PNG iTXt chunks while preserving other
 * XMP properties. WebP and HEIF/AVIF are reported as unsupported.
 */
final class IptcXmpWriter {

	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The writer must stream the JPEG and atomically replace the private copy; WP_Filesystem may require interactive credentials and has no stream API.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the raw stream handles above.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The writer must stream JPEG segments without loading the complete image into memory.
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes transformed JPEG segments to the private temporary copy.
	// phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replacement of the user's new copy after a complete rewrite.

	private const XMP_ID     = "http://ns.adobe.com/xap/1.0/\0";
	private const XMP_EXT_ID = "http://ns.adobe.com/xmp/extension/\0";
	private const IPTC       = 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/';
	private const RDF        = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
	private const X          = 'adobe:ns:meta/';
	private const MAX_PACKET = 4 * 1024 * 1024;

	/**
	 * Writes Digital Source Type and optional AI System Used into JPEG or PNG.
	 *
	 * @param string      $path        JPEG or PNG path.
	 * @param string|null $source_type Full IPTC URI, or null to leave it unset.
	 * @param string|null $ai_system   Optional AI system name.
	 * @throws RuntimeException When the file is unsupported or malformed.
	 * @throws RuntimeException When the output copy cannot be written or replaced.
	 * @throws Throwable When an unexpected runtime or library error occurs.
	 */
	public function write( string $path, ?string $source_type, ?string $ai_system ): void {
		$input = fopen( $path, 'rb' );
		if ( false === $input ) {
			throw new RuntimeException( 'The image file could not be opened.' );
		}
		$temp = tempnam( dirname( $path ), '.aimi-' );
		if ( false === $temp ) {
			fclose( $input );
			throw new RuntimeException( 'A temporary image file could not be created.' );
		}
		$output = fopen( $temp, 'wb' );
		if ( false === $output ) {
			fclose( $input );
			unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes our private temporary file.
			throw new RuntimeException( 'A temporary image file could not be opened.' );
		}

		try {
			$this->rewrite( $input, $output, $source_type, $ai_system );
		} catch ( Throwable $error ) {
			fclose( $input );
			fclose( $output );
			unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes our private temporary file.
			if ( $error instanceof RuntimeException ) {
				throw $error; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Rethrows the error; it is not rendered as output.
			}
			throw new RuntimeException( 'The image could not be safely updated.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Keeps the original exception as a cause; it is not rendered as output.
		}
		fclose( $input );
		if ( ! fclose( $output ) ) {
			unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes our private temporary file.
			throw new RuntimeException( 'The updated image could not be saved.' );
		}
		$permissions = fileperms( $path );
		$mode        = false === $permissions ? 0644 : $permissions & 0777;
		if ( ! chmod( $temp, $mode ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve the copy's existing web-readable mode when atomically replacing it.
			unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes our private temporary file.
			throw new RuntimeException( 'The updated image permissions could not be preserved.' );
		}
		if ( ! rename( $temp, $path ) ) {
			unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes our private temporary file.
			throw new RuntimeException( 'The updated image could not be saved.' );
		}
	}

	/**
	 * Rewrites the JPEG and substitutes its XMP segment.
	 *
	 * @param resource    $input       Source stream.
	 * @param resource    $output      Temporary output stream.
	 * @param string|null $source_type Digital Source Type URI.
	 * @param string|null $ai_system   Optional AI system name.
	 * @throws RuntimeException When JPEG segments cannot be safely rewritten.
	 */
	private function rewrite( $input, $output, ?string $source_type, ?string $ai_system ): void {
		$header = $this->read( $input, 8 );
		if ( "\xFF\xD8" === substr( $header, 0, 2 ) ) {
			fseek( $input, 2 );
			$this->rewrite_jpeg( $input, $output, $source_type, $ai_system );
			return;
		}
		if ( "\x89PNG\r\n\x1A\n" === $header ) {
			$this->put( $output, $header );
			$this->rewrite_png( $input, $output, $source_type, $ai_system );
			return;
		}
		throw new RuntimeException( 'IPTC writing supports JPEG and PNG images.' );
	}

	/**
	 * Rewrites the JPEG and substitutes its XMP segment.
	 *
	 * @param resource    $input       Source stream.
	 * @param resource    $output      Temporary output stream.
	 * @param string|null $source_type Digital Source Type URI.
	 * @param string|null $ai_system   Optional AI system name.
	 * @throws RuntimeException When JPEG segments cannot be safely rewritten.
	 */
	private function rewrite_jpeg( $input, $output, ?string $source_type, ?string $ai_system ): void {
		$this->put( $output, "\xFF\xD8" );
		$packet   = null;
		$inserted = false;

		while ( ! feof( $input ) ) {
			$prefix = fread( $input, 1 );
			if ( false === $prefix || '' === $prefix ) {
				break;
			}
			if ( "\xFF" !== $prefix ) {
				throw new RuntimeException( 'The JPEG marker sequence is invalid.' );
			}
			$marker_byte = $this->read( $input, 1 );
			while ( "\xFF" === $marker_byte ) {
				$marker_byte = $this->read( $input, 1 );
			}
			$marker = ord( $marker_byte );
			if ( 0xDA === $marker ) {
				if ( ! $inserted ) {
					$packet ??= $this->packet( '', $source_type, $ai_system );
					$this->write_xmp( $output, $packet );
				}
				$this->put( $output, "\xFF" . $marker_byte );
				$this->copy_stream( $input, $output );
				return;
			}
			if ( in_array( $marker, array( 0xD8, 0xD9, 0x01 ), true ) || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				$this->put( $output, "\xFF" . $marker_byte );
				continue;
			}
			$length_bytes  = $this->read( $input, 2 );
			$parsed_length = unpack( 'nlength', $length_bytes );
			if ( false === $parsed_length ) {
				throw new RuntimeException( 'The JPEG segment length is invalid.' );
			}
			$length = $parsed_length['length'];
			if ( $length < 2 ) {
				throw new RuntimeException( 'The JPEG segment length is invalid.' );
			}
			$segment = $this->read( $input, $length - 2 );
			if ( 0xE1 === $marker && str_starts_with( $segment, self::XMP_EXT_ID ) ) {
				throw new RuntimeException( 'Extended XMP is not supported for safe metadata updates.' );
			}
			$is_xmp = 0xE1 === $marker && str_starts_with( $segment, self::XMP_ID );
			if ( $is_xmp ) {
				if ( $inserted ) {
					throw new RuntimeException( 'The JPEG contains multiple XMP packets; refusing an ambiguous edit.' );
				}
				$xml    = substr( $segment, strlen( self::XMP_ID ) );
				$packet = $this->packet( $xml, $source_type, $ai_system );
				$this->write_xmp( $output, $packet );
				$inserted = true;
				continue;
			}
			$this->put( $output, "\xFF" . $marker_byte . $length_bytes . $segment );
		}
		throw new RuntimeException( 'The JPEG has no image data segment.' );
	}

	/**
	 * Rewrites PNG chunks, updating or inserting the XMP iTXt chunk.
	 *
	 * @param resource    $input       Source stream after the PNG signature.
	 * @param resource    $output      Temporary output stream.
	 * @param string|null $source_type Digital Source Type URI.
	 * @param string|null $ai_system   Optional AI system name.
	 * @throws RuntimeException When chunks are malformed or XMP is ambiguous.
	 */
	private function rewrite_png( $input, $output, ?string $source_type, ?string $ai_system ): void {
		$inserted = false;
		while ( ! feof( $input ) ) {
			$header        = $this->read( $input, 8 );
			$parsed_length = unpack( 'Nlength', substr( $header, 0, 4 ) );
			if ( false === $parsed_length ) {
				throw new RuntimeException( 'The PNG chunk length is invalid.' );
			}
			$length = $parsed_length['length'];
			$type   = substr( $header, 4, 4 );
			if ( 'iTXt' === $type && $length > self::MAX_PACKET + 1024 ) {
				throw new RuntimeException( 'The PNG has an iTXt chunk too large to inspect safely.' );
			}
			if ( 'IDAT' === $type && ! $inserted ) {
				$this->write_png_xmp( $output, $this->packet( '', $source_type, $ai_system ) );
				$inserted = true;
			}
			if ( 'iTXt' === $type ) {
				$data = $this->read( $input, $length );
				$crc  = $this->read( $input, 4 );
				if ( str_starts_with( $data, "XML:com.adobe.xmp\0" ) ) {
					if ( $inserted ) {
						throw new RuntimeException( 'The PNG contains multiple XMP packets; refusing an ambiguous edit.' );
					}
					$xml = $this->png_itxt_xml( $data );
					$this->write_png_xmp( $output, $this->packet( $xml, $source_type, $ai_system ) );
					$inserted = true;
					continue;
				}
				$this->put( $output, $header . $data . $crc );
				continue;
			}
			$this->put( $output, $header );
			$this->copy_bytes( $input, $output, $length + 4 );
			if ( 'IEND' === $type ) {
				if ( ! $inserted ) {
					throw new RuntimeException( 'The PNG has no image data chunk.' );
				}
				$this->copy_stream( $input, $output );
				return;
			}
		}
		throw new RuntimeException( 'The PNG ended before its IEND chunk.' );
	}

	/**
	 * Extracts the XMP text of an uncompressed or zlib-compressed iTXt chunk.
	 *
	 * @param string $data PNG iTXt chunk data.
	 * @throws RuntimeException When the XMP chunk is malformed or unsupported.
	 */
	private function png_itxt_xml( string $data ): string {
		$offset = strlen( "XML:com.adobe.xmp\0" );
		if ( strlen( $data ) < $offset + 5 ) {
			throw new RuntimeException( 'The PNG XMP chunk is malformed.' );
		}
		$compressed = ord( $data[ $offset ] );
		$method     = ord( $data[ $offset + 1 ] );
		$language   = strpos( $data, "\0", $offset + 2 );
		$translated = false === $language ? false : strpos( $data, "\0", $language + 1 );
		if ( false === $translated ) {
			throw new RuntimeException( 'The PNG XMP chunk is malformed.' );
		}
		$text = substr( $data, $translated + 1 );
		if ( 1 === $compressed && 0 === $method ) {
			$xml = gzuncompress( $text, self::MAX_PACKET );
			if ( false === $xml ) {
				throw new RuntimeException( 'The PNG XMP chunk cannot be decompressed.' );
			}
			return $xml;
		}
		if ( 0 !== $compressed || 0 !== $method || strlen( $text ) > self::MAX_PACKET ) {
			throw new RuntimeException( 'The PNG XMP chunk uses an unsupported encoding.' );
		}
		return $text;
	}

	/**
	 * Writes an uncompressed XMP iTXt chunk with a fresh CRC.
	 *
	 * @param resource $output Output stream.
	 * @param string   $xml    XMP packet.
	 * @throws RuntimeException When the stream cannot accept all bytes.
	 */
	private function write_png_xmp( $output, string $xml ): void {
		$type = 'iTXt';
		$data = "XML:com.adobe.xmp\0\0\0\0\0" . $xml;
		$this->put( $output, pack( 'N', strlen( $data ) ) . $type . $data . pack( 'H*', hash( 'crc32b', $type . $data ) ) );
	}

	/**
	 * Copies exactly $length bytes in bounded chunks.
	 *
	 * @param resource $input  Input stream.
	 * @param resource $output Output stream.
	 * @param int      $length Number of bytes.
	 * @throws RuntimeException When the stream ends before the requested length.
	 */
	private function copy_bytes( $input, $output, int $length ): void {
		while ( $length > 0 ) {
			$count = min( $length, 1024 * 1024 );
			$chunk = $this->read( $input, $count );
			$this->put( $output, $chunk );
			$length -= strlen( $chunk );
		}
	}

	/**
	 * Updates the Digital Source Type and AI System Used XMP properties.
	 *
	 * @param string      $xml         Existing XMP, or empty when absent.
	 * @param string|null $source_type Digital Source Type URI.
	 * @param string|null $ai_system   Optional AI system name.
	 * @throws RuntimeException When existing XMP cannot safely be updated.
	 */
	private function packet( string $xml, ?string $source_type, ?string $ai_system ): string {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			$loaded = '' !== $xml && strlen( $xml ) <= self::MAX_PACKET && false === stripos( $xml, '<!DOCTYPE' ) && $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		if ( '' !== $xml && ! $loaded ) {
			throw new RuntimeException( 'The existing XMP packet is unreadable; refusing to replace it.' );
		}
		if ( ! empty( $loaded ) ) {
			$xpath = new DOMXPath( $document );
			$xpath->registerNamespace( 'rdf', self::RDF );
			$xpath->registerNamespace( 'iptc', self::IPTC );
			$descriptions = $xpath->query( '//rdf:Description' );
			if ( false === $descriptions || 0 === $descriptions->length || false !== stripos( $xml, 'HasExtendedXMP' ) ) {
				throw new RuntimeException( 'The existing XMP packet cannot be safely updated.' );
			}
			$description = $descriptions->item( 0 );
		} else {
			$document->loadXML( '<x:xmpmeta xmlns:x="' . self::X . '"><rdf:RDF xmlns:rdf="' . self::RDF . '"><rdf:Description rdf:about="" xmlns:Iptc4xmpExt="' . self::IPTC . '"/></rdf:RDF></x:xmpmeta>' );
			$xpath = new DOMXPath( $document );
			$xpath->registerNamespace( 'rdf', self::RDF );
			$descriptions = $xpath->query( '//rdf:Description' );
			if ( false === $descriptions ) {
				throw new RuntimeException( 'The XMP packet has no RDF description.' );
			}
			$description = $descriptions->item( 0 );
		}
		if ( ! $description instanceof DOMElement ) {
			throw new RuntimeException( 'The XMP packet has no RDF description.' );
		}
		$description->setAttributeNS( 'http://www.w3.org/2000/xmlns/', 'xmlns:Iptc4xmpExt', self::IPTC );
		foreach ( array(
			'DigitalSourceType' => $source_type,
			'AISystemUsed'      => $ai_system,
		) as $property => $value ) {
			foreach ( $descriptions as $rdf_description ) {
				if ( $rdf_description instanceof DOMElement ) {
					$rdf_description->removeAttributeNS( self::IPTC, $property );
				}
			}
			$xpath = new DOMXPath( $document );
			$xpath->registerNamespace( 'rdf', self::RDF );
			$xpath->registerNamespace( 'iptc', self::IPTC );
			$nodes = $xpath->query( '//iptc:' . $property );
			if ( false === $nodes ) {
				throw new RuntimeException( 'The XMP packet could not be updated.' );
			}
			foreach ( $nodes as $node ) {
				if ( ! $node instanceof \DOMNode ) {
					continue;
				}
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode API property.
				$node->parentNode?->removeChild( $node );
			}
			if ( null !== $value && '' !== $value ) {
				$description->setAttributeNS( self::IPTC, 'Iptc4xmpExt:' . $property, $value );
			}
		}
		$serialized = $document->saveXML();
		if ( false === $serialized || strlen( $serialized ) > self::MAX_PACKET ) {
			throw new RuntimeException( 'The updated XMP packet is too large.' );
		}
		return $serialized;
	}

	/**
	 * Writes one JPEG APP1 XMP segment.
	 *
	 * @param resource $output Output stream.
	 * @param string   $packet XMP XML.
	 * @throws RuntimeException When the packet exceeds the JPEG segment limit.
	 */
	private function write_xmp( $output, string $packet ): void {
		$segment = self::XMP_ID . $packet;
		if ( strlen( $segment ) + 2 > 65535 ) {
			throw new RuntimeException( 'This JPEG XMP packet exceeds the format limit.' );
		}
		$this->put( $output, "\xFF\xE1" . pack( 'n', strlen( $segment ) + 2 ) . $segment );
	}

	/**
	 * Reads an exact number of bytes from a stream.
	 *
	 * @param resource $stream Stream.
	 * @param int      $length Number of bytes.
	 * @throws RuntimeException When the stream ends before the requested length.
	 */
	private function read( $stream, int $length ): string {
		if ( $length < 1 ) {
			throw new RuntimeException( 'The requested JPEG segment length is invalid.' );
		}
		$value = '';
		$read  = 0;
		while ( $read < $length ) {
			$remaining = $length - $read;
			if ( $remaining < 1 ) {
				throw new RuntimeException( 'The requested JPEG segment length is invalid.' );
			}
			$chunk = fread( $stream, $remaining );
			if ( false === $chunk || '' === $chunk ) {
				throw new RuntimeException( 'The JPEG ended unexpectedly.' );
			}
			$value .= $chunk;
			$read  += strlen( $chunk );
		}
		return $value;
	}

	/**
	 * Writes bytes completely to a stream.
	 *
	 * @param resource $output Output stream.
	 * @param string   $bytes  Bytes.
	 * @throws RuntimeException When the stream cannot accept all bytes.
	 */
	private function put( $output, string $bytes ): void {
		if ( strlen( $bytes ) !== fwrite( $output, $bytes ) ) {
			throw new RuntimeException( 'The updated image could not be written.' );
		}
	}

	/**
	 * Copies the remaining stream in bounded chunks.
	 *
	 * @param resource $input  Input stream.
	 * @param resource $output Output stream.
	 * @throws RuntimeException When a read or write fails.
	 */
	private function copy_stream( $input, $output ): void {
		while ( ! feof( $input ) ) {
			$chunk = fread( $input, 1024 * 1024 );
			if ( false === $chunk ) {
				throw new RuntimeException( 'The image data could not be read.' );
			}
			if ( '' !== $chunk ) {
				$this->put( $output, $chunk );
			}
		}
	}
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fread
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	// phpcs:enable WordPress.WP.AlternativeFunctions.rename_rename
}
