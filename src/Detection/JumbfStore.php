<?php
/**
 * C2PA manifest store, split into its JUMBF boxes.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the JUMBF boxes of one C2PA manifest store (docs/research/
 * c2pa-jumbf-layout.md §1, §6) and keeps, for each manifest in store order,
 * its label, its kind, the content of its claim and of each assertion. Only
 * the fixed C2PA layout is walked (store, manifest, assertion store,
 * assertion, content box), so nesting needs no recursion. Boxes of unknown
 * types are skipped; thumbnails and signatures are never copied out.
 */
final class JumbfStore {

	/**
	 * Largest manifest store read, in bytes.
	 */
	public const MAX_STORE_LENGTH = 4 * 1024 * 1024;

	/**
	 * Most boxes walked inside one superbox.
	 */
	private const MAX_BOXES = 1024;

	/**
	 * Most manifests kept from one store.
	 */
	private const MAX_MANIFESTS = 128;

	/**
	 * The 12 bytes that end every C2PA and JUMBF content type UUID, after a
	 * four-character code.
	 */
	private const UUID_SUFFIX = "\x00\x11\x00\x10\x80\x00\x00\xAA\x00\x38\x9B\x71";

	/**
	 * Manifest kinds by the four-character code of their type UUID; `c2md` is
	 * the deprecated code of a standard manifest.
	 */
	private const MANIFEST_KINDS = array(
		'c2ma' => 'standard',
		'c2md' => 'standard',
		'c2um' => 'update',
		'c2cm' => 'compressed',
	);

	/**
	 * Builds a store from its manifests.
	 *
	 * @param list<array{label: string, kind: string, claim: array{string, string}|null, assertions: list<array{string, string, string}>}> $manifests Manifests in store order: label, kind, claim as content type and bytes, and assertions as label, content type and bytes.
	 */
	private function __construct( public readonly array $manifests ) {}

	/**
	 * Splits a manifest store. Bytes after the store box are ignored: ISOBMFF
	 * pads it.
	 *
	 * @param string $data Manifest store bytes (untrusted).
	 *
	 * @throws UnreadableFile When a box is false or truncated, or it is not a C2PA store.
	 */
	public static function parse( string $data ): self {
		if ( strlen( $data ) > self::MAX_STORE_LENGTH ) {
			throw new UnreadableFile( 'The C2PA manifest store is larger than the analysis limit.' );
		}

		$store = self::box( $data, 0, strlen( $data ) );
		if ( 'jumb' !== $store['type'] ) {
			throw new UnreadableFile( 'The C2PA manifest store is not a JUMBF superbox.' );
		}

		[ $code, $label, $children ] = self::describe( $data, $store );
		if ( 'c2pa' !== $code || 'c2pa' !== $label ) {
			throw new UnreadableFile( 'The C2PA manifest store has the wrong type.' );
		}

		$manifests = array();
		foreach ( self::children( $data, $children, $store['end'] ) as $box ) {
			if ( 'jumb' !== $box['type'] ) {
				continue;
			}

			[ $code, $label, $start ] = self::describe( $data, $box );
			$kind                     = self::MANIFEST_KINDS[ $code ] ?? null;
			if ( null === $kind ) {
				continue; // Unknown boxes may sit in a store.
			}

			if ( count( $manifests ) >= self::MAX_MANIFESTS ) {
				throw new UnreadableFile( 'The C2PA manifest store has more manifests than the analysis limit.' );
			}

			$manifests[] = self::manifest( $data, $label, $kind, $start, $box['end'] );
		}

		return new self( $manifests );
	}

	/**
	 * One manifest's claim and assertions. A compressed manifest holds only
	 * Brotli data, which is not read.
	 *
	 * @param string $data  Store bytes.
	 * @param string $label Manifest label.
	 * @param string $kind  Manifest kind.
	 * @param int    $start First child box after the description.
	 * @param int    $end   End of the manifest box.
	 * @return array{label: string, kind: string, claim: array{string, string}|null, assertions: list<array{string, string, string}>}
	 *
	 * @throws UnreadableFile When a box is false or truncated.
	 */
	private static function manifest( string $data, string $label, string $kind, int $start, int $end ): array {
		$manifest = array(
			'label'      => $label,
			'kind'       => $kind,
			'claim'      => null,
			'assertions' => array(),
		);

		if ( 'compressed' === $kind ) {
			return $manifest;
		}

		foreach ( self::children( $data, $start, $end ) as $box ) {
			if ( 'jumb' !== $box['type'] ) {
				continue;
			}

			[ $code, , $inner ] = self::describe( $data, $box );

			if ( 'c2cl' === $code ) {
				$manifest['claim'] ??= self::content( $data, $inner, $box['end'] );
			} elseif ( 'c2as' === $code ) {
				foreach ( self::children( $data, $inner, $box['end'] ) as $assertion ) {
					if ( 'jumb' !== $assertion['type'] ) {
						continue;
					}

					[ , $assertion_label, $content ] = self::describe( $data, $assertion );
					$found                           = self::content( $data, $content, $assertion['end'] );
					if ( null !== $found ) {
						$manifest['assertions'][] = array( $assertion_label, $found[0], $found[1] );
					}
				}
			}
		}

		return $manifest;
	}

	/**
	 * The first CBOR or JSON content box among the children, as its type and
	 * bytes; other content types (embedded files, UUID data) are not used.
	 *
	 * @param string $data  Store bytes.
	 * @param int    $start First child after the description box.
	 * @param int    $end   End of the superbox.
	 * @return array{string, string}|null
	 *
	 * @throws UnreadableFile When a box is false or truncated.
	 */
	private static function content( string $data, int $start, int $end ): ?array {
		foreach ( self::children( $data, $start, $end ) as $box ) {
			if ( 'cbor' === $box['type'] || 'json' === $box['type'] ) {
				return array( $box['type'], substr( $data, $box['start'], $box['end'] - $box['start'] ) );
			}
		}

		return null;
	}

	/**
	 * The four-character code of a superbox's type UUID (empty when the UUID
	 * is not of the C2PA form), its label (empty when it has none), and where
	 * its children start. The first child must be the description box.
	 *
	 * @param string                                    $data Store bytes.
	 * @param array{type: string, start: int, end: int} $box  Superbox.
	 * @return array{string, string, int}
	 *
	 * @throws UnreadableFile When the description box is missing or false.
	 */
	private static function describe( string $data, array $box ): array {
		$jumd = self::box( $data, $box['start'], $box['end'] );
		if ( 'jumd' !== $jumd['type'] ) {
			throw new UnreadableFile( 'A JUMBF superbox has no description box.' );
		}

		$description = substr( $data, $jumd['start'], $jumd['end'] - $jumd['start'] );
		$uuid        = Bytes::slice( $description, 0, 16 );
		$toggles     = Bytes::u8( $description, 16 );
		$label       = '';
		if ( 0 !== ( $toggles & 0x02 ) ) {
			[ $label, ] = Bytes::cstring( $description, 17 );
		}

		$code = self::UUID_SUFFIX === substr( $uuid, 4 ) ? substr( $uuid, 0, 4 ) : '';

		return array( $code, $label, $jumd['end'] );
	}

	/**
	 * The boxes between $start and $end, which they must fill exactly.
	 *
	 * @param string $data  Store bytes.
	 * @param int    $start First box.
	 * @param int    $end   End of the parent.
	 * @return list<array{type: string, start: int, end: int}>
	 *
	 * @throws UnreadableFile When a box is false or there are too many.
	 */
	private static function children( string $data, int $start, int $end ): array {
		$boxes = array();

		while ( $start < $end ) {
			if ( count( $boxes ) >= self::MAX_BOXES ) {
				throw new UnreadableFile( 'A JUMBF superbox has more boxes than the analysis limit.' );
			}

			$box     = self::box( $data, $start, $end );
			$boxes[] = $box;
			$start   = $box['end'];
		}

		return $boxes;
	}

	/**
	 * Type, content start and end of the box at $offset, which must end by
	 * $end. A length of 0 ("to the end") is refused inside a store.
	 *
	 * @param string $data   Store bytes.
	 * @param int    $offset Box start.
	 * @param int    $end    End of the parent.
	 * @return array{type: string, start: int, end: int}
	 *
	 * @throws UnreadableFile When the length is false or the box is truncated.
	 */
	private static function box( string $data, int $offset, int $end ): array {
		$length = Bytes::u32be( $data, $offset );
		$type   = Bytes::slice( $data, $offset + 4, 4 );
		$header = 8;

		if ( 1 === $length ) {
			$length = Bytes::u64be( $data, $offset + 8 );
			$header = 16;
		}

		if ( $length < $header || $length > $end - $offset ) {
			throw new UnreadableFile( 'A JUMBF box has a false length or is truncated.' );
		}

		return array(
			'type'  => $type,
			'start' => $offset + $header,
			'end'   => $offset + $length,
		);
	}
}
