<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\UnreadableFile;
use AiMediaInspector\Detection\XmpParser;
use AiMediaInspector\Tests\Fixtures\FixtureFactory;
use PHPUnit\Framework\TestCase;

/**
 * XMP read by namespace URI, with no DTD, no entities and no network.
 */
final class XmpParserTest extends TestCase {

	private const AI = FixtureFactory::DST_URI . 'trainedAlgorithmicMedia';

	/**
	 * Each case: rdf:Description attributes, rdf:Description content.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function dst_forms(): array {
		$ns = 'xmlns:ext="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"';

		return array(
			'element'            => array( $ns, '<ext:DigitalSourceType>' . self::AI . '</ext:DigitalSourceType>' ),
			'attribute'          => array( $ns . ' ext:DigitalSourceType="' . self::AI . '"', '' ),
			'rdf:resource'       => array( $ns, '<ext:DigitalSourceType rdf:resource="' . self::AI . '"/>' ),
			'bag (malformed)'    => array( $ns, '<ext:DigitalSourceType><rdf:Bag><rdf:li>' . self::AI . '</rdf:li></rdf:Bag></ext:DigitalSourceType>' ),
			'any prefix, padded' => array( $ns, "<ext:DigitalSourceType>\n  " . self::AI . "\n</ext:DigitalSourceType>" ),
		);
	}

	/**
	 * Research §3: element, attribute and rdf:resource forms, matched by
	 * namespace URI whatever the prefix.
	 *
	 * @dataProvider dst_forms
	 *
	 * @param string $attributes rdf:Description attributes.
	 * @param string $content    rdf:Description content.
	 */
	public function test_reads_the_digital_source_type_in_every_rdf_form( string $attributes, string $content ): void {
		$facts = XmpParser::parse( FixtureFactory::xmp_packet( $attributes, $content ) );

		$this->assertSame( array( self::AI ), $facts->digital_source_types );
	}

	public function test_a_prefix_bound_to_another_namespace_does_not_match(): void {
		$xml = FixtureFactory::xmp_packet( 'xmlns:Iptc4xmpExt="http://example.com/other/"', '<Iptc4xmpExt:DigitalSourceType>' . self::AI . '</Iptc4xmpExt:DigitalSourceType>' );

		$this->assertSame( array(), XmpParser::parse( $xml )->digital_source_types );
	}

	public function test_reads_creator_tool_software_create_date_and_extended_guid(): void {
		$xml = FixtureFactory::xmp_packet(
			'xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:tiff="http://ns.adobe.com/tiff/1.0/" xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmp:CreateDate="2026-11-30T09:15:00+01:00" xmpNote:HasExtendedXMP="0123456789ABCDEF0123456789ABCDEF"',
			'<xmp:CreatorTool>Midjourney</xmp:CreatorTool><tiff:Software>GIMP 2.10</tiff:Software>'
		);

		$facts = XmpParser::parse( $xml );

		$this->assertSame( array( 'Midjourney', 'GIMP 2.10' ), $facts->software );
		$this->assertSame( '2026-11-30T09:15:00+01:00', $facts->create_date );
		$this->assertSame( '0123456789ABCDEF0123456789ABCDEF', $facts->extended_guid );
	}

	public function test_an_error_left_by_other_code_is_not_the_packets(): void {
		$xml      = FixtureFactory::xmp_packet( 'xmlns:ext="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"', '<ext:DigitalSourceType>' . self::AI . '</ext:DigitalSourceType>' );
		$previous = libxml_use_internal_errors( true );

		try {
			simplexml_load_string( '<a>' );
			$this->assertNotFalse( libxml_get_last_error() );

			$this->assertSame( array( self::AI ), XmpParser::parse( $xml )->digital_source_types );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}

	/**
	 * Instructions named `xml…` are damage with or without the limit on them, so
	 * the corpus cannot see it; it stops them before libxml 2.9 keeps a warning
	 * for each.
	 */
	public function test_reserved_instructions_over_the_limit_never_reach_libxml(): void {
		$refusals = array();
		foreach ( array( 1024, 1025 ) as $count ) {
			try {
				XmpParser::parse( str_repeat( '<?xmla?>', $count ) . '<r/>' );
			} catch ( UnreadableFile $e ) {
				$refusals[ $count ] = $e->getMessage();
			}
		}

		$this->assertSame(
			array(
				1024 => 'The XMP metadata is not well-formed.',
				1025 => 'The XMP metadata is larger than the analysis limit.',
			),
			$refusals
		);
	}

	/**
	 * Each case: hostile XMP.
	 *
	 * @return array<string, array{string}>
	 */
	public static function hostile(): array {
		$external = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'
			. FixtureFactory::xmp_packet( 'xmlns:ext="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"', '<ext:DigitalSourceType>&e;</ext:DigitalSourceType>' );
		$laughs   = '<!DOCTYPE x [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]><x>&b;</x>';

		return array(
			'external entity'     => array( $external ),
			'entity expansion'    => array( $laughs ),
			'not well-formed'     => array( '<x:xmpmeta><rdf:RDF>' ),
			'utf-16be with a dtd' => array( "\xFE\xFF" . self::utf16be( '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>' ) ),
			'utf-16be'            => array( "\xFE\xFF" . self::utf16be( '<x/>' ) ),
			'over the cap'        => array( FixtureFactory::xmp_packet( '', str_repeat( ' ', XmpParser::MAX_XMP_LENGTH ) ) ),
		);
	}

	private static function utf16be( string $ascii ): string {
		return implode( '', array_map( static fn( string $c ): string => "\x00" . $c, str_split( $ascii ) ) );
	}

	/**
	 * A DTD, broken XML or an oversized packet is refused, never expanded,
	 * and raises no PHP warning.
	 *
	 * @dataProvider hostile
	 *
	 * @param string $xml Hostile XMP.
	 */
	public function test_refuses_hostile_xmp( string $xml ): void {
		$this->expectException( UnreadableFile::class );
		XmpParser::parse( $xml );
	}
}
