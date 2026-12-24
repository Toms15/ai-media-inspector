<?php
/**
 * XMP properties in PNG text chunks of their own.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * The text chunks ImageMagick writes for the simple XMP properties of an image,
 * beside the XMP profile or, once that is dropped, alone. The keyword is the
 * property's name with the prefix the XMP used; no namespace is written, so it
 * is matched exactly, against a closed list, and each property follows the rule
 * it has in XMP (ADR 0016).
 */
final class PngProperties {

	/**
	 * The keywords read: what each is, and the property's local name.
	 */
	private const KEYWORDS = array(
		'Iptc4xmpExt:DigitalSourceType'   => array( self::SOURCE_TYPE, 'DigitalSourceType' ),
		'xmp:CreatorTool'                 => array( self::SOFTWARE, 'CreatorTool' ),
		'tiff:Software'                   => array( self::SOFTWARE, 'Software' ),
		'exif:Software'                   => array( self::SOFTWARE, 'Software' ),
		'Iptc4xmpExt:AISystemUsed'        => array( self::AI_SYSTEM, 'AISystemUsed' ),
		'Iptc4xmpExt:AIPromptInformation' => array( self::AI_FIELD, 'AIPromptInformation' ),
		'Iptc4xmpExt:AISystemVersionUsed' => array( self::AI_FIELD, 'AISystemVersionUsed' ),
		'Iptc4xmpExt:AIPromptWriterName'  => array( self::AI_FIELD, 'AIPromptWriterName' ),
		'photoshop:Credit'                => array( self::FREE_TEXT, 'Credit' ),
		'photoshop:Headline'              => array( self::FREE_TEXT, 'Headline' ),
		'photoshop:Instructions'          => array( self::FREE_TEXT, 'Instructions' ),
	);

	private const SOURCE_TYPE = 'source_type';
	private const SOFTWARE    = 'software';
	private const AI_SYSTEM   = 'ai_system';
	private const AI_FIELD    = 'ai_field';
	private const FREE_TEXT   = 'free_text';

	/**
	 * The local name of the property a keyword stands for, or null when the
	 * keyword is not one of those read.
	 *
	 * @param string $keyword Chunk keyword (untrusted).
	 */
	public static function field( string $keyword ): ?string {
		return self::KEYWORDS[ $keyword ][1] ?? null;
	}

	/**
	 * What the properties say. A blank value says nothing. The text of an IPTC
	 * AI field is dropped here, except that of AI System Used, only looked
	 * through for listed names.
	 *
	 * @param list<array{string, string}> $chunks Keyword, one of those read, and text (untrusted) of each chunk.
	 */
	public static function facts( array $chunks ): XmpFacts {
		$source_types = array();
		$software     = array();
		$fields       = array();
		$systems      = array();
		$free_text    = array();

		foreach ( $chunks as [ $keyword, $text ] ) {
			$text = trim( $text );
			if ( '' === $text ) {
				continue;
			}

			[ $kind, $field ] = self::KEYWORDS[ $keyword ];
			if ( self::FREE_TEXT === $kind ) {
				$free_text[] = array( $field, $text ); // Decoded where it is searched.
			} elseif ( self::SOURCE_TYPE === $kind ) {
				$source_types[] = self::decoded( $text );
			} elseif ( self::SOFTWARE === $kind ) {
				$software[] = self::decoded( $text );
			} else {
				$fields[ $field ] = true;
				if ( self::AI_SYSTEM === $kind ) {
					$systems[] = self::decoded( $text );
				}
			}
		}

		return new XmpFacts( $source_types, $software, iptc_ai_fields: array_keys( $fields ), free_text: $free_text, ai_systems: $systems );
	}

	/**
	 * A value as UTF-8, as far as it is used.
	 *
	 * @param string $text Trimmed value (untrusted).
	 */
	private static function decoded( string $text ): string {
		return Latin1Fallback::decode_start( $text, KnownGenerators::MAX_FIELD_LENGTH );
	}
}
