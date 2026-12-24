<?php
/**
 * XMP parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\AigcLabel;
use XMLReader;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the few XMP properties the detector needs, whether the IPTC AI
 * fields are filled in, what an AIGC label says, and the free text that may hold an AI mention,
 * streaming with XMLReader so no DOM is built. Properties are found by namespace URI and local name,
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
	 * case, the XML declaration included: libxml 2.9 keeps a warning for each.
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
	 * Longest value kept, in bytes; longer text is cut before the character
	 * that does not fit whole.
	 */
	private const MAX_VALUE_LENGTH = 4096;

	/**
	 * Start of the name of the processing instruction put after the packet to
	 * tell that libxml read it all. The packet's SHA-256 completes the name, so
	 * the packet cannot hold the instruction itself; the name alone proves
	 * nothing about fatal errors, which are checked apart.
	 */
	private const END_PREFIX = 'aimi-';

	/**
	 * The entities XML predefines.
	 */
	private const ENTITIES = array( 'amp', 'lt', 'gt', 'quot', 'apos' );

	/**
	 * Codes of the libxml warning and errors that are damage though not fatal:
	 * an XML version other than 1.0, and the violations of Namespaces in XML.
	 */
	private const XML_VERSION_UNKNOWN    = 97;
	private const NS_XML_NAMESPACE       = 200; // Misuse of `xml` or `xmlns`, or an empty URI for a prefix.
	private const NS_UNDEFINED_NAMESPACE = 201; // Undeclared prefix.
	private const NS_QNAME               = 202; // Name such as `a:b:c`.
	private const NS_ATTRIBUTE_REDEFINED = 203; // Two attributes with one expanded name.
	private const NS_EMPTY               = 204;
	private const NS_COLON               = 205; // Colon in a processing instruction name.

	private const DAMAGE_CODES = array(
		self::XML_VERSION_UNKNOWN,
		self::NS_XML_NAMESPACE,
		self::NS_UNDEFINED_NAMESPACE,
		self::NS_QNAME,
		self::NS_ATTRIBUTE_REDEFINED,
		self::NS_EMPTY,
		self::NS_COLON,
	);

	/**
	 * Recoverable errors after which recent libxml versions stop reporting
	 * more: from there on the names are checked in a second pass.
	 */
	private const MAX_RECOVERABLE_ERRORS = 100;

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
	 * The IPTC 2025.1 AI fields, as "namespace URI local name" => local name,
	 * in the order they are reported. Only whether each is filled in is kept,
	 * never its text: one of them holds the prompt (ADR 0016). The text of
	 * AI_SYSTEM alone is handed to the detector, which looks for listed names
	 * in it and drops it.
	 */
	private const AI_FIELDS = array(
		'http://iptc.org/std/Iptc4xmpExt/2008-02-29/ AISystemUsed'        => 'AISystemUsed',
		'http://iptc.org/std/Iptc4xmpExt/2008-02-29/ AIPromptInformation' => 'AIPromptInformation',
		'http://iptc.org/std/Iptc4xmpExt/2008-02-29/ AISystemVersionUsed' => 'AISystemVersionUsed',
		'http://iptc.org/std/Iptc4xmpExt/2008-02-29/ AIPromptWriterName'  => 'AIPromptWriterName',
	);

	/**
	 * The AI field that names a system.
	 */
	private const AI_SYSTEM = 'AISystemUsed';

	/**
	 * The AIGC label (GB 45438-2025), as "namespace URI local name"; only what
	 * it says is kept, never its text (ADR 0016, research §1).
	 */
	private const AIGC = 'http://www.tc260.org.cn/ns/AIGC/1.0/ AIGC';

	/**
	 * The free-text properties read, as "namespace URI local name" => local
	 * name: descriptions, titles, credit, instructions and comments (ADR 0016).
	 */
	private const FREE_TEXT = array(
		'http://purl.org/dc/elements/1.1/ description'    => 'description',
		'http://purl.org/dc/elements/1.1/ title'          => 'title',
		'http://ns.adobe.com/photoshop/1.0/ Headline'     => 'Headline',
		'http://ns.adobe.com/photoshop/1.0/ Credit'       => 'Credit',
		'http://ns.adobe.com/photoshop/1.0/ Instructions' => 'Instructions',
		'http://ns.adobe.com/tiff/1.0/ ImageDescription'  => 'ImageDescription',
		'http://ns.adobe.com/exif/1.0/ UserComment'       => 'UserComment',
	);

	/**
	 * The detector's XMP properties in $xml.
	 *
	 * @param string $xml XMP packet (untrusted).
	 *
	 * @throws UnreadableFile When the packet or something in it is over its cap (ADR 0008), or the packet is not UTF-8, holds a DTD, is not XML 1.0, or is not well-formed, namespaces included.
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

		$filled = $values['ai_fields'] ?? array();
		$ai     = array_values( array_filter( self::AI_FIELDS, static fn( string $field ): bool => in_array( $field, $filled, true ) ) );

		$texts = array();
		foreach ( self::FREE_TEXT as $field ) {
			foreach ( $values[ 'text ' . $field ] ?? array() as $text ) {
				$texts[] = array( $field, $text );
			}
		}

		return new XmpFacts( $values['dst'] ?? array(), $software, $date, $guid, $values['provenance'] ?? array(), $ai, $texts, $values['ai_system'] ?? array(), array_map( AigcLabel::from( ... ), $values['aigc'] ?? array() ) );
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
				throw new UnreadableFile( 'The XMP metadata has more XML processing instructions than the analysis limit.' );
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
			throw new UnreadableFile( 'An XMP comment, CDATA section or processing instruction is longer than the analysis limit.' );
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
			if ( ++$count > self::MAX_ATTRIBUTES ) {
				throw new UnreadableFile( 'An XMP element has more attributes than the analysis limit.' );
			}
			if ( $gt > self::MAX_QUOTED_GT ) {
				throw new UnreadableFile( "An XMP element has more '>' in its values than the analysis limit." );
			}
			if ( $declarations > self::MAX_DECLARATIONS ) {
				throw new UnreadableFile( 'The XMP metadata declares more namespaces than the analysis limit.' );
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
	 * Damage is a fatal libxml error or one of DAMAGE_CODES: other warnings and
	 * recoverable errors, such as an invalid namespace URI, are ignored
	 * (ADR 0008). Recent libxml versions do not report text after the root once
	 * they met a recoverable error, so the walk must also reach the instruction
	 * put after the packet (END_PREFIX).
	 *
	 * @param string $xml UTF-8 XMP packet with no DTD, passed by check_markup().
	 * @return array<string, list<string>>
	 *
	 * @throws UnreadableFile When the packet is damaged, or a namespace URI in it is over the cap.
	 */
	private static function read( string $xml ): array {
		$reader      = new XMLReader();
		$previous    = libxml_use_internal_errors( true );
		$values      = array();
		$recoverable = 0;
		$end         = self::END_PREFIX . hash( 'sha256', $xml );
		libxml_clear_errors(); // An error left by other code is not this packet's; see step().

		try {
			$whole = '' !== $xml
				&& $reader->XML( $xml . '<?' . $end . '?>', 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING )
				&& self::walk( $reader, $values, $end, $recoverable );
			if ( ! $whole || ( $recoverable >= self::MAX_RECOVERABLE_ERRORS && self::has_bad_name( $xml ) ) ) {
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
	 * Moves the reader to the next node; false at the end or on a fatal error.
	 * The errors libxml met on the way are read and dropped, because libxml 2.9
	 * keeps them all. That alone does not bound them, since one read() can add
	 * any number: check_markup() has already refused the markup that does so.
	 * After a failed read() they are left unread, as turning them into PHP
	 * objects takes memory and the packet is damaged anyway; see walk().
	 *
	 * @param XMLReader $reader      Reader over the packet.
	 * @param int       $recoverable Recoverable errors met so far.
	 *
	 * @throws UnreadableFile When the XML is not namespace-well-formed or not version 1.0.
	 */
	private static function step( XMLReader $reader, int &$recoverable ): bool {
		if ( ! $reader->read() ) {
			return false;
		}
		self::judge_errors( $recoverable );

		return true;
	}

	/**
	 * Counts the recoverable errors libxml holds, and drops them all.
	 *
	 * @param int $recoverable Recoverable errors met so far.
	 *
	 * @throws UnreadableFile When one of them is damage.
	 */
	private static function judge_errors( int &$recoverable ): void {
		$errors = libxml_get_errors();

		foreach ( $errors as $error ) {
			if ( LIBXML_ERR_FATAL === $error->level || in_array( $error->code, self::DAMAGE_CODES, true ) ) {
				throw new UnreadableFile( 'The XMP metadata is not well-formed.' );
			}
			if ( LIBXML_ERR_ERROR === $error->level ) {
				++$recoverable;
			}
		}
		if ( $errors ) {
			libxml_clear_errors();
		}
	}

	/**
	 * Whether a name in $xml breaks Namespaces in XML, seen on the nodes and not
	 * in the errors: a prefix libxml could not resolve stays in the local name,
	 * with its colon, and a repeated attribute shows twice. Runs only after a
	 * whole walk, so every namespace URI is within MAX_NAMESPACE_LENGTH.
	 *
	 * @param string $xml Well-formed UTF-8 XMP packet with no DTD.
	 */
	private static function has_bad_name( string $xml ): bool {
		$reader = new XMLReader();
		if ( ! $reader->XML( $xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			return true;
		}

		try {
			while ( $reader->read() ) {
				libxml_clear_errors(); // Already judged in the walk; kept, they would pile up (see step()).

				$type = $reader->nodeType; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
				if ( XMLReader::ELEMENT !== $type && XMLReader::PI !== $type ) {
					continue;
				}

				// The file chooses the names: as array keys they could all collide and
				// take quadratic time, so they are sorted and neighbours compared. Kept
				// as digests, since each would otherwise hold a copy of its namespace URI;
				// a collision made on purpose only gets its own file refused.
				$names = array();
				do {
					if ( str_contains( $reader->localName, ':' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
						return true;
					}
					if ( XMLReader::ATTRIBUTE === $reader->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
						$names[] = hash( 'xxh128', self::name( $reader ), true );
					}
				} while ( XMLReader::ELEMENT === $type && $reader->moveToNextAttribute() );

				sort( $names, SORT_STRING );
				$last = count( $names ) - 1;
				for ( $i = 0; $i < $last; $i++ ) {
					if ( $names[ $i ] === $names[ $i + 1 ] ) {
						return true;
					}
				}
			}
		} finally {
			$reader->close();
		}

		return false;
	}

	/**
	 * Walks every node; false when the walk does not end on $end or meets a DTD.
	 *
	 * @param XMLReader                   $reader      Reader over the packet.
	 * @param array<string, list<string>> $values      Values found, by key.
	 * @param string                      $end         Name of the instruction put after the packet.
	 * @param int                         $recoverable Recoverable errors met so far.
	 *
	 * @throws UnreadableFile When the packet is damaged, or a namespace URI in it is over the cap.
	 */
	private static function walk( XMLReader $reader, array &$values, string $end, int &$recoverable ): bool {
		$ended = false;

		while ( self::step( $reader, $recoverable ) ) {
			$ended = XMLReader::PI === $reader->nodeType && $end === $reader->name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.

			if ( XMLReader::DOC_TYPE === $reader->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
				return false;
			}

			if ( XMLReader::ELEMENT !== $reader->nodeType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
				continue;
			}

			self::check_namespaces( $reader );
			self::attributes( $reader, $values );

			$name = self::known_name( $reader );
			if ( null === $name ) {
				continue;
			}

			$key = self::PROPERTIES[ $name ] ?? null;
			if ( null !== $key ) {
				foreach ( self::element_values( $reader, $recoverable ) as $value ) {
					self::add( $values, $key, $value );
				}
			} elseif ( isset( self::AI_FIELDS[ $name ] ) ) {
				self::add_presence( $values, self::AI_FIELDS[ $name ], self::element_values( $reader, $recoverable ) );
			} elseif ( self::AIGC === $name ) {
				// One byte past the cap tells a cut value from a whole one.
				self::add_aigc_labels( $values, self::element_values( $reader, $recoverable, AigcParser::MAX_TEXT_LENGTH + 1 ) );
			} elseif ( isset( self::FREE_TEXT[ $name ] ) ) {
				foreach ( self::element_values( $reader, $recoverable, AiMentions::MAX_TEXT_LENGTH ) as $value ) {
					self::add( $values, 'text ' . self::FREE_TEXT[ $name ], $value, AiMentions::MAX_TEXT_LENGTH );
				}
			}
		}

		if ( $ended ) {
			// An element left open can show only here, past the last node.
			self::judge_errors( $recoverable );
		}

		return $ended;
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
				throw new UnreadableFile( 'An XMP namespace URI is longer than the analysis limit.' );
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
			$name = self::known_name( $reader );
			if ( null === $name ) {
				continue;
			}

			$key = self::PROPERTIES[ $name ] ?? null;
			if ( null !== $key ) {
				self::add( $values, $key, $reader->value );
			} elseif ( isset( self::AI_FIELDS[ $name ] ) ) {
				self::add_presence( $values, self::AI_FIELDS[ $name ], array( $reader->value ) );
			} elseif ( self::AIGC === $name ) {
				self::add_aigc_labels( $values, array( $reader->value ) );
			} elseif ( isset( self::FREE_TEXT[ $name ] ) ) {
				self::add( $values, 'text ' . self::FREE_TEXT[ $name ], $reader->value, AiMentions::MAX_TEXT_LENGTH );
			}
		} while ( $reader->moveToNextAttribute() );

		$reader->moveToElement();
	}

	/**
	 * The values of the property element under the reader: its rdf:resource,
	 * its rdf:li items, or its text. Leaves the reader on the element's end.
	 *
	 * @param XMLReader $reader      Reader on a property element.
	 * @param int       $recoverable Recoverable errors met so far.
	 * @param int       $max_length  Longest text node kept, in bytes, plus the rest of a character that crosses it.
	 * @return list<string>
	 *
	 * @throws UnreadableFile When the packet is damaged, or a namespace URI declared inside is over the cap.
	 */
	private static function element_values( XMLReader $reader, int &$recoverable, int $max_length = self::MAX_VALUE_LENGTH ): array {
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

		while ( self::step( $reader, $recoverable ) && $reader->depth > $depth ) {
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
				// The character across the limit is kept whole: add() cuts before it, once the nodes are joined.
				$value = $reader->value;
				$end   = $max_length;
				while ( "\x80" === ( ( $value[ $end ] ?? '' ) & "\xC0" ) ) {
					++$end;
				}
				$value = substr( $value, 0, $end );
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
	 * "namespace URI local name" of the current node.
	 *
	 * @param XMLReader $reader Reader on an element or attribute.
	 */
	private static function name( XMLReader $reader ): string {
		return $reader->namespaceURI . ' ' . $reader->localName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
	}

	/**
	 * The name() of the current node when its local name is one of those read,
	 * otherwise null. The local name goes first because it is short, while
	 * XMLReader copies the whole namespace URI each time it is asked for.
	 *
	 * @param XMLReader $reader Reader on an element or attribute.
	 */
	private static function known_name( XMLReader $reader ): ?string {
		static $known = null;
		if ( null === $known ) {
			$known = array();
			foreach ( array( ...array_keys( self::PROPERTIES + self::AI_FIELDS + self::FREE_TEXT ), self::AIGC ) as $name ) {
				$known[ substr( $name, (int) strrpos( $name, ' ' ) + 1 ) ] = true;
			}
		}

		return isset( $known[ $reader->localName ] ) ? self::name( $reader ) : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
	}

	/**
	 * Records $field under `ai_fields` when any of its values is not blank;
	 * the values themselves are dropped, except those of AI_SYSTEM, added
	 * under `ai_system`.
	 *
	 * @param array<string, list<string>> $values Values found, by key.
	 * @param string                      $field  Local name of an IPTC AI field.
	 * @param string[]                    $found  Its raw values.
	 */
	private static function add_presence( array &$values, string $field, array $found ): void {
		foreach ( self::AI_SYSTEM === $field ? $found : array() as $value ) {
			self::add( $values, 'ai_system', $value );
		}

		foreach ( $found as $value ) {
			if ( '' !== trim( $value ) && ! in_array( $field, $values['ai_fields'] ?? array(), true ) ) {
				$values['ai_fields'][] = $field;
				return;
			}
		}
	}

	/**
	 * Records under `aigc` what each label says, at most
	 * AigcParser::MAX_LABELS; blank ones are none.
	 *
	 * @param array<string, list<string>> $values Values found, by key.
	 * @param string[]                    $found  Raw values of the property.
	 */
	private static function add_aigc_labels( array &$values, array $found ): void {
		foreach ( $found as $text ) {
			if ( count( $values['aigc'] ?? array() ) >= AigcParser::MAX_LABELS ) {
				return;
			}

			$label = AigcParser::xmp( $text );
			if ( null !== $label ) {
				$values['aigc'][] = $label->value;
			}
		}
	}

	/**
	 * Adds a non-empty value under $key, cut to $max_length between two
	 * characters, then trimmed.
	 *
	 * @param array<string, list<string>> $values     Values found, by key.
	 * @param string                      $key        Property key.
	 * @param string                      $value      Raw value.
	 * @param int                         $max_length Longest value kept, in bytes.
	 */
	private static function add( array &$values, string $key, string $value, int $max_length = self::MAX_VALUE_LENGTH ): void {
		if ( strlen( $value ) > $max_length ) {
			// libxml gives valid UTF-8, so stepping back over continuation bytes is enough: at most 3.
			$end = $max_length;
			while ( $end > 0 && 0x80 === ( ord( $value[ $end ] ) & 0xC0 ) ) {
				--$end;
			}
			$value = substr( $value, 0, $end );
		}

		$value = trim( $value );
		if ( '' !== $value && count( $values[ $key ] ?? array() ) < self::MAX_VALUES ) {
			$values[ $key ][] = $value;
		}
	}
}
