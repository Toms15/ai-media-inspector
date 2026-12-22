<?php
/**
 * XMP parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use XMLReader;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the few XMP properties the detector needs, streaming with XMLReader
 * so no DOM is built. Properties are found by namespace URI and local name,
 * never by prefix (research §3), as an attribute, as element text, as
 * rdf:resource, or as the rdf:li items of an array. The packet is size-capped
 * and must be UTF-8; a DTD is refused outright, so no entity is ever declared,
 * let alone expanded; libxml runs with the network off.
 */
final class XmpParser {

	/**
	 * Largest XMP accepted, in bytes, Extended XMP included.
	 */
	public const MAX_XMP_LENGTH = 4 * 1024 * 1024;

	/**
	 * Longest namespace URI accepted, in bytes. XMLReader copies the URI for
	 * every name in the namespace, so a long one makes a small packet slow.
	 */
	private const MAX_NAMESPACE_LENGTH = 1024;

	/**
	 * Most values kept per property.
	 */
	private const MAX_VALUES = 32;

	/**
	 * Longest value kept, in bytes; longer text is cut.
	 */
	private const MAX_VALUE_LENGTH = 4096;

	private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

	/**
	 * The properties read, as "namespace URI local name" => key.
	 */
	private const PROPERTIES = array(
		'http://iptc.org/std/Iptc4xmpExt/2008-02-29/ DigitalSourceType' => 'dst',
		'http://ns.adobe.com/xap/1.0/ CreatorTool'     => 'software',
		'http://ns.adobe.com/tiff/1.0/ Software'       => 'software',
		'http://ns.adobe.com/xap/1.0/ CreateDate'      => 'date',
		'http://ns.adobe.com/xmp/note/ HasExtendedXMP' => 'guid',
		'http://purl.org/dc/terms/ provenance'         => 'provenance',
	);

	/**
	 * The detector's XMP properties in $xml.
	 *
	 * @param string $xml XMP packet (untrusted).
	 *
	 * @throws UnreadableFile When the packet or one of its namespace URIs is over its cap, or the packet is not UTF-8, holds a DTD, or is not well-formed.
	 */
	public static function parse( string $xml ): XmpFacts {
		if ( strlen( $xml ) > self::MAX_XMP_LENGTH ) {
			throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
		}

		// Padding after the packet is NULs or whitespace; any NUL left means
		// UTF-16 or UTF-32, which this parser does not read.
		$xml = rtrim( $xml, "\x00 \t\r\n" );
		if ( str_contains( $xml, "\x00" ) || str_starts_with( $xml, "\xFE\xFF" ) || str_starts_with( $xml, "\xFF\xFE" ) ) {
			throw new UnreadableFile( 'The XMP metadata is not UTF-8.' );
		}

		if ( false !== stripos( $xml, '<!DOCTYPE' ) || false !== stripos( $xml, '<!ENTITY' ) ) {
			throw new UnreadableFile( 'The XMP metadata declares a DTD, which is not allowed.' );
		}

		$values   = self::read( $xml );
		$date     = $values['date'][0] ?? null;
		$guid     = $values['guid'][0] ?? null;
		$software = $values['software'] ?? array();

		return new XmpFacts( $values['dst'] ?? array(), $software, $date, $guid, $values['provenance'] ?? array() );
	}

	/**
	 * Streams the packet, collecting the values of PROPERTIES by key.
	 *
	 * @param string $xml UTF-8 XMP packet with no DTD.
	 * @return array<string, list<string>>
	 *
	 * @throws UnreadableFile When the packet is not well-formed, or a namespace URI in it is over the cap.
	 */
	private static function read( string $xml ): array {
		$reader   = new XMLReader();
		$previous = libxml_use_internal_errors( true );
		$values   = array();
		$failed   = '' === $xml;

		try {
			if ( ! $failed && $reader->XML( $xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
				$failed = ! self::walk( $reader, $values );
			}
			$failed = $failed || array() !== libxml_get_errors();
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		if ( $failed ) {
			throw new UnreadableFile( 'The XMP metadata is not well-formed.' );
		}

		return array_map( static fn( array $found ): array => array_slice( $found, 0, self::MAX_VALUES ), $values );
	}

	/**
	 * Walks every node; false when the document is not well-formed or holds a DTD.
	 *
	 * @param XMLReader                   $reader Reader over the packet.
	 * @param array<string, list<string>> $values Values found, by key.
	 *
	 * @throws UnreadableFile When a namespace URI is over the cap.
	 */
	private static function walk( XMLReader $reader, array &$values ): bool {
		while ( true ) {
			$more = $reader->read();
			if ( ! $more ) {
				return array() === libxml_get_errors();
			}

			if ( XMLReader::DOC_TYPE === $reader->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
				return false;
			}

			if ( XMLReader::ELEMENT !== $reader->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
				continue;
			}

			self::check_namespaces( $reader );
			self::attributes( $reader, $values );

			$key = self::property_key( $reader );
			if ( null !== $key ) {
				foreach ( self::element_values( $reader ) as $value ) {
					self::add( $values, $key, $value );
				}
			}
		}
	}

	/**
	 * Refuses a namespace URI over MAX_NAMESPACE_LENGTH declared on the current
	 * element, used or not. Called on every element before any namespaceURI is
	 * read there, so no long URI is ever copied once per name.
	 *
	 * @param XMLReader $reader Reader on an element, where it is left.
	 *
	 * @throws UnreadableFile When a namespace URI is over the cap.
	 */
	private static function check_namespaces( XMLReader $reader ): void {
		while ( $reader->moveToNextAttribute() ) {
			$name = $reader->name;
			if ( ( 'xmlns' === $name || str_starts_with( $name, 'xmlns:' ) ) && strlen( $reader->value ) > self::MAX_NAMESPACE_LENGTH ) {
				throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
			}
		}

		$reader->moveToElement();
	}

	/**
	 * Values of PROPERTIES written as attributes of the current element.
	 *
	 * @param XMLReader                   $reader Reader on an element.
	 * @param array<string, list<string>> $values Values found, by key.
	 */
	private static function attributes( XMLReader $reader, array &$values ): void {
		if ( ! $reader->moveToFirstAttribute() ) {
			return;
		}

		do {
			$key = self::property_key( $reader );
			if ( null !== $key ) {
				self::add( $values, $key, $reader->value );
			}
		} while ( $reader->moveToNextAttribute() );

		$reader->moveToElement();
	}

	/**
	 * The values of the property element under the reader: its rdf:resource,
	 * its rdf:li items, or its text. Leaves the reader on the element's end.
	 *
	 * @param XMLReader $reader Reader on a property element.
	 * @return list<string>
	 *
	 * @throws UnreadableFile When a namespace URI declared inside is over the cap.
	 */
	private static function element_values( XMLReader $reader ): array {
		$resource = $reader->getAttributeNs( 'resource', self::RDF );
		if ( null !== $resource ) {
			return array( $resource );
		}

		if ( $reader->isEmptyElement ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
			return array();
		}

		$depth = $reader->depth;
		$text  = '';
		$items = array();
		$item  = null;

		while ( $reader->read() && $reader->depth > $depth ) {
			$type = $reader->nodeType; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.

			if ( XMLReader::ELEMENT === $type ) {
				self::check_namespaces( $reader );
			}

			if ( XMLReader::ELEMENT === $type && 'li' === $reader->localName && self::RDF === $reader->namespaceURI ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
				if ( null !== $item ) {
					$items[] = $item;
				}
				$item = '';
			} elseif ( XMLReader::TEXT === $type || XMLReader::CDATA === $type ) {
				$value = substr( $reader->value, 0, self::MAX_VALUE_LENGTH );
				if ( null === $item ) {
					$text .= $value;
				} else {
					$item .= $value;
				}
			}
		}

		if ( null !== $item ) {
			$items[] = $item;
		}

		return $items ? $items : array( $text );
	}

	/**
	 * The PROPERTIES key of the current node, or null when it is not one of
	 * them. The local name goes first because it is short, while XMLReader
	 * copies the whole namespace URI each time it is asked for.
	 *
	 * @param XMLReader $reader Reader on an element or attribute.
	 */
	private static function property_key( XMLReader $reader ): ?string {
		static $known = null;
		if ( null === $known ) {
			$known = array();
			foreach ( array_keys( self::PROPERTIES ) as $name ) {
				$known[ substr( $name, (int) strrpos( $name, ' ' ) + 1 ) ] = true;
			}
		}

		$local = $reader->localName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
		if ( ! isset( $known[ $local ] ) ) {
			return null;
		}

		return self::PROPERTIES[ $reader->namespaceURI . ' ' . $local ] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
	}

	/**
	 * Adds a trimmed, non-empty value under $key, cut to MAX_VALUE_LENGTH.
	 *
	 * @param array<string, list<string>> $values Values found, by key.
	 * @param string                      $key    Property key.
	 * @param string                      $value  Raw value.
	 */
	private static function add( array &$values, string $key, string $value ): void {
		$value = trim( substr( $value, 0, self::MAX_VALUE_LENGTH ) );
		if ( '' !== $value && count( $values[ $key ] ?? array() ) < self::MAX_VALUES ) {
			$values[ $key ][] = $value;
		}
	}
}
