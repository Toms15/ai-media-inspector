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
	 * Most attributes accepted on one element, namespace declarations included.
	 * libxml 2.9 compares each attribute with all the others, inside one read(),
	 * so they are counted before it starts.
	 */
	private const MAX_ATTRIBUTES = 1024;

	/**
	 * Most namespace declarations accepted in the whole packet: libxml 2.9 goes
	 * through those in scope for every name.
	 */
	private const MAX_DECLARATIONS = 1024;

	/**
	 * Most processing instructions accepted whose name starts with `xml`, in any
	 * case, the XML declaration included: libxml 2.9 keeps a warning for each
	 * but the declaration, `xml-stylesheet` and `xml-model`. Within the limit
	 * that warning is damage too, see step().
	 */
	private const MAX_RESERVED_INSTRUCTIONS = 1024;

	/**
	 * Most `>` characters accepted, as written, in all the quoted values of one
	 * element: libxml 2.9 goes through the tag again for each. The length of a
	 * value has no limit of its own, since some apps store a whole image in one.
	 */
	private const MAX_QUOTED_GT = 1024;

	/**
	 * Longest comment, CDATA section or processing instruction accepted, in
	 * bytes between its delimiters: in libxml 2.9 the time to read one can grow
	 * with the square of its length.
	 */
	private const MAX_MARKUP_LENGTH = 256 * 1024;

	/**
	 * Most values kept per property.
	 */
	private const MAX_VALUES = 32;

	/**
	 * Longest value kept, in bytes; longer text is cut.
	 */
	private const MAX_VALUE_LENGTH = 4096;

	/**
	 * The entities XML predefines.
	 */
	private const ENTITIES = array( 'amp', 'lt', 'gt', 'quot', 'apos' );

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
	 * @throws UnreadableFile When the packet or something in it is over its cap (ADR 0008), or the packet is not UTF-8, holds a DTD, or is not well-formed.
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

		self::check_markup( $xml );

		$values   = self::read( $xml );
		$date     = $values['date'][0] ?? null;
		$guid     = $values['guid'][0] ?? null;
		$software = $values['software'] ?? array();

		return new XmpFacts( $values['dst'] ?? array(), $software, $date, $guid, $values['provenance'] ?? array() );
	}

	/**
	 * Refuses, in one pass over the bytes and before libxml starts, the markup
	 * that libxml 2.9 handles badly inside a single read(), where nothing can
	 * stop it: whatever is over MAX_ATTRIBUTES, MAX_QUOTED_GT,
	 * MAX_DECLARATIONS, MAX_RESERVED_INSTRUCTIONS or MAX_MARKUP_LENGTH, and
	 * damage it can report without limit, which is `--` in comments, bad
	 * references in text and quoted values, colons in processing instruction
	 * names, and whatever does not end. Never refuses well-formed XML within the
	 * limits; other damage is left to libxml, which stops there, so what is seen
	 * from then on does not matter.
	 *
	 * @param string $xml UTF-8 XMP packet with no DTD.
	 *
	 * @throws UnreadableFile When something is over its cap, or the XML is not well-formed.
	 */
	private static function check_markup( string $xml ): void {
		$declarations = 0;
		$reserved     = 0;
		$end          = 0;

		while ( true ) {
			$at = strpos( $xml, '<', $end );
			if ( self::has_bad_reference( $xml, $end, false === $at ? strlen( $xml ) : $at ) ) {
				throw new UnreadableFile( 'The XMP metadata is not well-formed.' );
			}
			if ( false === $at ) {
				return;
			}

			$next = $xml[ $at + 1 ] ?? '';
			if ( '?' === $next && 0 === substr_compare( $xml, 'xml', $at + 2, 3, true ) && ++$reserved > self::MAX_RESERVED_INSTRUCTIONS ) {
				throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
			}

			$end = '?' === $next || '!' === $next ? self::skip_non_tag( $xml, $at ) : self::skip_tag( $xml, $at + 1, $declarations );
			if ( null === $end ) {
				throw new UnreadableFile( 'The XMP metadata is not well-formed.' );
			}
		}
	}

	/**
	 * The offset after the processing instruction, comment or CDATA section at
	 * $at; null when it is damaged. The end is looked for after the opening,
	 * which it may not overlap (`<!-->`).
	 *
	 * @param string $xml The packet.
	 * @param int    $at  Offset of its `<`.
	 *
	 * @throws UnreadableFile When it is longer than MAX_MARKUP_LENGTH.
	 */
	private static function skip_non_tag( string $xml, int $at ): ?int {
		if ( '?' === $xml[ $at + 1 ] ) {
			$at += 2;
			if ( ':' === ( $xml[ $at + strcspn( $xml, ":? \t\r\n", $at ) ] ?? '' ) ) {
				return null;
			}
			$close = '?>';
		} elseif ( 0 === substr_compare( $xml, '<!--', $at, 4 ) ) {
			$at   += 4;
			$close = '--'; // A comment ends at its first `--`, or is damaged.
		} elseif ( 0 === substr_compare( $xml, '<![CDATA[', $at, 9 ) ) {
			$at   += 9;
			$close = ']]>';
		} else {
			return null;
		}

		$end = strpos( $xml, $close, $at );
		if ( false === $end || ( '--' === $close && '>' !== ( $xml[ $end + 2 ] ?? '' ) ) ) {
			return null;
		}
		if ( $end - $at > self::MAX_MARKUP_LENGTH ) {
			throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
		}

		return $end + ( '--' === $close ? 3 : strlen( $close ) );
	}

	/**
	 * The offset after the start or end tag whose name is at $at; null when it
	 * does not end or a quoted value holds a bad reference. Each quoted value is
	 * an attribute, whose name is what follows the element's name or the
	 * previous value.
	 *
	 * @param string $xml          The packet.
	 * @param int    $at           Offset after its `<`.
	 * @param int    $declarations Namespace declarations met so far in the packet.
	 *
	 * @throws UnreadableFile When the tag has more than MAX_ATTRIBUTES attributes or MAX_QUOTED_GT `>` in their values, or the packet more than MAX_DECLARATIONS namespace declarations.
	 */
	private static function skip_tag( string $xml, int $at, int &$declarations ): ?int {
		$count = 0;
		$gt    = 0;
		$at   += strcspn( $xml, " \t\r\n\"'>", $at );

		while ( true ) {
			$at   += strspn( $xml, " \t\r\n", $at );
			$name  = $at;
			$at   += strcspn( $xml, '"\'>', $at );
			$quote = $xml[ $at ] ?? null;
			if ( null === $quote ) {
				return null;
			}
			++$at;
			if ( '>' === $quote ) {
				return $at;
			}

			$end = strpos( $xml, $quote, $at );
			if ( false === $end || self::has_bad_reference( $xml, $at, $end ) ) {
				return null;
			}
			$gt += substr_count( $xml, '>', $at, $end - $at );

			// `xmlns` or `xmlns:prefix`, but not a longer name such as `xmlnsq`.
			if ( 0 === substr_compare( $xml, 'xmlns', $name, 5 ) && 1 === strspn( $xml, ":= \t\r\n", $name + 5, 1 ) ) {
				++$declarations;
			}
			if ( ++$count > self::MAX_ATTRIBUTES || $gt > self::MAX_QUOTED_GT || $declarations > self::MAX_DECLARATIONS ) {
				throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
			}
			$at = $end + 1;
		}
	}

	/**
	 * Whether an `&` between two offsets of $xml opens neither a predefined
	 * entity nor a reference to a character XML allows. With no DTD there are
	 * no other entities.
	 *
	 * @param string $xml  The packet.
	 * @param int    $from Offset of the first byte.
	 * @param int    $end  Offset after the last byte.
	 */
	private static function has_bad_reference( string $xml, int $from, int $end ): bool {
		while ( true ) {
			$from += strcspn( $xml, '&', $from, $end - $from );
			if ( $from >= $end ) {
				return false;
			}

			++$from;
			$length = strcspn( $xml, ';', $from, $end - $from );
			if ( $from + $length >= $end ) {
				return true;
			}

			$name = substr( $xml, $from, $length );
			if ( ! in_array( $name, self::ENTITIES, true ) && ! self::is_character_reference( $name ) ) {
				return true;
			}
			$from += $length + 1;
		}
	}

	/**
	 * Whether $name, the text between `&` and `;`, is the number of a character
	 * XML 1.0 allows.
	 *
	 * @param string $name Such as `#65` or `#x1F600`.
	 */
	private static function is_character_reference( string $name ): bool {
		if ( 1 !== preg_match( '/^#(?:x0*+([0-9a-fA-F]{1,6})|0*+([0-9]{1,7}))$/D', $name, $digits ) ) {
			return false;
		}
		$code = isset( $digits[2] ) ? (int) $digits[2] : (int) hexdec( $digits[1] );

		return in_array( $code, array( 0x9, 0xA, 0xD ), true )
			|| ( $code >= 0x20 && $code <= 0xD7FF )
			|| ( $code >= 0xE000 && $code <= 0xFFFD )
			|| ( $code >= 0x10000 && $code <= 0x10FFFF );
	}

	/**
	 * Streams the packet, collecting the values of PROPERTIES by key.
	 *
	 * @param string $xml UTF-8 XMP packet with no DTD, passed by check_markup().
	 * @return array<string, list<string>>
	 *
	 * @throws UnreadableFile When the packet is not well-formed, or a namespace URI in it is over the cap.
	 */
	private static function read( string $xml ): array {
		$reader   = new XMLReader();
		$previous = libxml_use_internal_errors( true );
		$values   = array();
		libxml_clear_errors(); // An error left by other code is not this packet's; see step().

		try {
			$whole = '' !== $xml
				&& $reader->XML( $xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING )
				&& self::walk( $reader, $values );
			if ( ! $whole ) {
				throw new UnreadableFile( 'The XMP metadata is not well-formed.' );
			}
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		return array_map( static fn( array $found ): array => array_slice( $found, 0, self::MAX_VALUES ), $values );
	}

	/**
	 * Moves the reader to the next node; false at the end. Any libxml error is
	 * damage and stops the reading, because libxml 2.9 keeps them all. That
	 * alone does not bound them, since one read() can add any number:
	 * check_markup() has already refused the damage that does so. Only the last
	 * error is asked for, as turning a long list into PHP objects takes memory.
	 *
	 * @param XMLReader $reader Reader over the packet.
	 *
	 * @throws UnreadableFile When libxml reports an error.
	 */
	private static function step( XMLReader $reader ): bool {
		$more = $reader->read();
		if ( false !== libxml_get_last_error() ) {
			throw new UnreadableFile( 'The XMP metadata is not well-formed.' );
		}

		return $more;
	}

	/**
	 * Walks every node; false when the document holds a DTD.
	 *
	 * @param XMLReader                   $reader Reader over the packet.
	 * @param array<string, list<string>> $values Values found, by key.
	 *
	 * @throws UnreadableFile When the packet is not well-formed, or a namespace URI in it is over the cap.
	 */
	private static function walk( XMLReader $reader, array &$values ): bool {
		while ( self::step( $reader ) ) {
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

		return true;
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
	 * @throws UnreadableFile When the packet is not well-formed, or a namespace URI declared inside is over the cap.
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

		while ( self::step( $reader ) && $reader->depth > $depth ) {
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
