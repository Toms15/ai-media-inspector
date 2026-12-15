<?php
/**
 * XMP parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the few XMP properties the detector needs. Properties are found by
 * namespace URI and local name, never by prefix (research §3). The packet is
 * size-capped, a DTD is refused outright (so no entity is ever declared, let
 * alone expanded), and libxml runs with the network off.
 */
final class XmpParser {

	/**
	 * Largest XMP accepted, in bytes, Extended XMP included.
	 */
	public const MAX_XMP_LENGTH = 4 * 1024 * 1024;

	/**
	 * Most values kept per property.
	 */
	private const MAX_VALUES = 32;

	private const NAMESPACES = array(
		'rdf'     => 'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
		'iptcExt' => 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/',
		'xmp'     => 'http://ns.adobe.com/xap/1.0/',
		'tiff'    => 'http://ns.adobe.com/tiff/1.0/',
		'xmpNote' => 'http://ns.adobe.com/xmp/note/',
	);

	/**
	 * The detector's XMP properties in $xml.
	 *
	 * @param string $xml XMP packet (untrusted).
	 *
	 * @throws UnreadableFile When the packet is over the cap, holds a DTD, or is not well-formed.
	 */
	public static function parse( string $xml ): XmpFacts {
		if ( strlen( $xml ) > self::MAX_XMP_LENGTH ) {
			throw new UnreadableFile( 'The XMP metadata is larger than the analysis limit.' );
		}

		if ( false !== stripos( $xml, '<!DOCTYPE' ) || false !== stripos( $xml, '<!ENTITY' ) ) {
			throw new UnreadableFile( 'The XMP metadata declares a DTD, which is not allowed.' );
		}

		$xpath = self::load( rtrim( $xml, "\x00 \t\r\n" ) );

		$create_date = self::values( $xpath, 'xmp', 'CreateDate' );
		$guid        = self::values( $xpath, 'xmpNote', 'HasExtendedXMP' );

		return new XmpFacts(
			self::values( $xpath, 'iptcExt', 'DigitalSourceType' ),
			array_merge( self::values( $xpath, 'xmp', 'CreatorTool' ), self::values( $xpath, 'tiff', 'Software' ) ),
			$create_date[0] ?? null,
			$guid[0] ?? null,
		);
	}

	/**
	 * Parses the packet with the network off, entities unexpanded and libxml
	 * errors kept out of PHP's error handler.
	 *
	 * @param string $xml XMP packet.
	 *
	 * @throws UnreadableFile When the packet is not well-formed.
	 */
	private static function load( string $xml ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );

		try {
			$loaded = '' !== $xml && $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		if ( ! $loaded || null !== $document->doctype ) {
			throw new UnreadableFile( 'The XMP metadata is not well-formed.' );
		}

		$xpath = new DOMXPath( $document );
		foreach ( self::NAMESPACES as $prefix => $uri ) {
			$xpath->registerNamespace( $prefix, $uri );
		}

		return $xpath;
	}

	/**
	 * Every value of one property: as an attribute, as element text, as
	 * rdf:resource, or as the rdf:li items of an array.
	 *
	 * @param DOMXPath $xpath  Parsed packet.
	 * @param string   $prefix Prefix registered in NAMESPACES.
	 * @param string   $name   Local name.
	 * @return list<string>
	 */
	private static function values( DOMXPath $xpath, string $prefix, string $name ): array {
		$values = array();

		foreach ( self::nodes( $xpath, "//@{$prefix}:{$name}" ) as $attribute ) {
			$values[] = self::text( $xpath, $attribute );
		}

		foreach ( self::nodes( $xpath, "//{$prefix}:{$name}" ) as $element ) {
			if ( ! $element instanceof DOMElement ) {
				continue;
			}

			if ( $element->hasAttributeNS( self::NAMESPACES['rdf'], 'resource' ) ) {
				$values[] = $element->getAttributeNS( self::NAMESPACES['rdf'], 'resource' );
				continue;
			}

			$items = self::nodes( $xpath, './/rdf:li', $element );
			foreach ( $items as $item ) {
				$values[] = self::text( $xpath, $item );
			}

			if ( ! $items ) {
				$values[] = self::text( $xpath, $element );
			}
		}

		$values = array_filter( array_map( 'trim', $values ), static fn( string $v ): bool => '' !== $v );

		return array_slice( array_values( $values ), 0, self::MAX_VALUES );
	}

	/**
	 * The nodes an XPath query selects, as a list.
	 *
	 * @param DOMXPath     $xpath   Parsed packet.
	 * @param string       $query   XPath expression.
	 * @param DOMNode|null $context Context node.
	 * @return list<DOMNode>
	 */
	private static function nodes( DOMXPath $xpath, string $query, ?DOMNode $context = null ): array {
		$nodes = $xpath->query( $query, $context );
		if ( false === $nodes ) {
			return array();
		}

		$list = array();
		foreach ( $nodes as $node ) {
			if ( $node instanceof DOMNode ) {
				$list[] = $node;
			}
		}

		return $list;
	}

	/**
	 * The text content of a node.
	 *
	 * @param DOMXPath $xpath Parsed packet.
	 * @param DOMNode  $node  Element or attribute.
	 */
	private static function text( DOMXPath $xpath, DOMNode $node ): string {
		return (string) $xpath->evaluate( 'string(.)', $node );
	}
}
