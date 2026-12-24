<?php
/**
 * Minimal bounded CBOR decoder.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Decodes the CBOR (RFC 8949) that C2PA claims and assertions are written in,
 * into plain PHP values: integers, strings (text and byte strings alike),
 * lists, and maps keyed by their text keys only. Tags are unwrapped; simple
 * values and floats become bool or null, since nothing read from C2PA needs a
 * number with a fraction. array_is_list() is false for every map but an empty
 * one, which PHP cannot tell from an empty list.
 *
 * C2PA requires deterministic encoding, but real files hold strings, lists and
 * maps of indefinite length (ADR 0009), so those are read. Non-shortest
 * integers are accepted (C2PA allows them for hash ranges). Every length is
 * checked against the bytes left, and nesting depth and the number of items are
 * capped, each chunk of a string of indefinite length counting as an item.
 */
final class Cbor {

	/**
	 * Additional information of an indefinite length, or of the break code.
	 */
	private const INDEFINITE = 31;

	/**
	 * Break code, which closes an item of indefinite length.
	 */
	private const BREAK_CODE = 0xFF;

	/**
	 * Deepest nesting of arrays, maps and tags.
	 */
	public const MAX_DEPTH = 16;

	/**
	 * Most items decoded from one document, chunks of strings included. Also
	 * the most in a C2PA JSON box, counted by JsonItems.
	 */
	public const MAX_ITEMS = 65536;

	/**
	 * Key added, with a null value, to a map that PHP would take for a list.
	 * C2paParser adds it to the maps of a JSON claim too.
	 */
	public const MAP_MARK = 'aimi:map';

	/**
	 * Position of the next byte to decode.
	 *
	 * @var int
	 */
	private int $offset = 0;

	/**
	 * Items decoded so far.
	 *
	 * @var int
	 */
	private int $items = 0;

	/**
	 * Builds a decoder over one document.
	 *
	 * @param string $data CBOR bytes (untrusted).
	 */
	private function __construct( private readonly string $data ) {}

	/**
	 * The single data item that $data holds; trailing bytes are refused.
	 *
	 * @param string $data CBOR bytes (untrusted).
	 *
	 * @throws UnreadableFile When the encoding is malformed, truncated or over a cap.
	 */
	public static function decode( string $data ): mixed {
		$decoder = new self( $data );
		$value   = $decoder->item( 0 );

		if ( strlen( $data ) !== $decoder->offset ) {
			throw new UnreadableFile( 'A C2PA CBOR item has trailing bytes.' );
		}

		return $value;
	}

	/**
	 * The item at the current position.
	 *
	 * @param int $depth Nesting depth of this item.
	 *
	 * @throws UnreadableFile When the item is malformed, truncated or over a cap.
	 */
	private function item( int $depth ): mixed {
		if ( $depth > self::MAX_DEPTH ) {
			throw new UnreadableFile( 'A C2PA CBOR item is larger than the analysis limit.' );
		}
		$this->count_item();

		$initial = Bytes::u8( $this->data, $this->offset++ );
		$major   = $initial >> 5;
		$info    = $initial & 0x1F;

		if ( 7 === $major ) {
			return $this->simple( $info );
		}

		if ( self::INDEFINITE === $info && $major >= 2 && $major <= 5 ) {
			return match ( $major ) {
				4       => $this->entries( null, $depth ),
				5       => $this->map( null, $depth ),
				default => $this->chunks( $major ),
			};
		}

		$argument = $this->argument( $info );

		switch ( $major ) {
			case 0:
				return $argument;
			case 1:
				return -1 - $argument;
			case 2:
			case 3:
				return $this->bytes( $argument );
			case 4:
				$this->fits( $argument, 1 );
				return $this->entries( $argument, $depth );
			case 5:
				$this->fits( $argument, 2 );
				return $this->map( $argument, $depth );
			default:
				return $this->item( $depth + 1 ); // Tag: keep the tagged item.
		}
	}

	/**
	 * The entries of a list.
	 *
	 * @param int|null $count Number of entries, or null when a break code ends them.
	 * @param int      $depth Nesting depth of the list.
	 * @return list<mixed>
	 *
	 * @throws UnreadableFile When an entry is malformed, truncated or over a cap.
	 */
	private function entries( ?int $count, int $depth ): array {
		$list = array();
		while ( null === $count ? ! $this->at_break() : $count-- > 0 ) {
			$list[] = $this->item( $depth + 1 );
		}

		return $list;
	}

	/**
	 * The entries of a map that have a text key; the first of a duplicate wins.
	 * A break code in place of a value is refused by item(). PHP turns the text
	 * keys "0", "1"... into integers, so a map holding just those, in order, is
	 * given one more key: it must not pass for a list.
	 *
	 * @param int|null $count Number of entries, or null when a break code ends them.
	 * @param int      $depth Nesting depth of the map.
	 * @return array<mixed>
	 *
	 * @throws UnreadableFile When an entry is malformed, truncated or over a cap.
	 */
	private function map( ?int $count, int $depth ): array {
		$map = array();
		while ( null === $count ? ! $this->at_break() : $count-- > 0 ) {
			$text  = 3 === ( Bytes::u8( $this->data, $this->offset ) >> 5 );
			$key   = $this->item( $depth + 1 );
			$value = $this->item( $depth + 1 );
			if ( $text && is_string( $key ) && ! array_key_exists( $key, $map ) ) {
				$map[ $key ] = $value;
			}
		}

		// @phpstan-ignore function.impossibleType (PHPStan does not know that PHP turns the key "0" into an integer)
		if ( array() !== $map && array_is_list( $map ) ) {
			$map[ self::MAP_MARK ] = null;
		}

		return $map;
	}

	/**
	 * The joined chunks of a string of indefinite length: strings of the same
	 * major type, each of definite length.
	 *
	 * @param int $major Major type of the string.
	 *
	 * @throws UnreadableFile When a chunk is malformed, truncated or over the cap.
	 */
	private function chunks( int $major ): string {
		$value = '';
		while ( ! $this->at_break() ) {
			$this->count_item();
			$initial = Bytes::u8( $this->data, $this->offset++ );
			if ( $initial >> 5 !== $major ) {
				throw new UnreadableFile( 'A C2PA CBOR item is malformed.' );
			}
			$value .= $this->bytes( $this->argument( $initial & 0x1F ) ); // An indefinite chunk is refused by argument().
		}

		return $value;
	}

	/**
	 * The next $length bytes.
	 *
	 * @param int $length Number of bytes.
	 *
	 * @throws UnreadableFile When fewer bytes are left.
	 */
	private function bytes( int $length ): string {
		$value         = Bytes::slice( $this->data, $this->offset, $length );
		$this->offset += $length;

		return $value;
	}

	/**
	 * Whether a break code comes next; it is then passed over.
	 *
	 * @throws UnreadableFile When no byte is left.
	 */
	private function at_break(): bool {
		if ( self::BREAK_CODE !== Bytes::u8( $this->data, $this->offset ) ) {
			return false;
		}
		++$this->offset;

		return true;
	}

	/**
	 * Counts one more item or chunk.
	 *
	 * @throws UnreadableFile When the document holds more than MAX_ITEMS.
	 */
	private function count_item(): void {
		if ( ++$this->items > self::MAX_ITEMS ) {
			throw new UnreadableFile( 'A C2PA CBOR item is larger than the analysis limit.' );
		}
	}

	/**
	 * The argument encoded by the additional information $info.
	 *
	 * @param int $info Low five bits of the initial byte.
	 *
	 * @throws UnreadableFile When it is reserved, truncated, or indefinite where that is not allowed.
	 */
	private function argument( int $info ): int {
		if ( $info < 24 ) {
			return $info;
		}

		$size = match ( $info ) {
			24      => 1,
			25      => 2,
			26      => 4,
			27      => 8,
			default => throw new UnreadableFile( 'A C2PA CBOR item is malformed.' ),
		};

		$value = match ( $size ) {
			1       => Bytes::u8( $this->data, $this->offset ),
			2       => Bytes::u16( $this->data, $this->offset ),
			4       => Bytes::u32be( $this->data, $this->offset ),
			default => Bytes::u64be( $this->data, $this->offset ),
		};

		$this->offset += $size;

		return $value;
	}

	/**
	 * A simple value or float: false, true, or null for every other one.
	 *
	 * @param int $info Low five bits of the initial byte.
	 *
	 * @throws UnreadableFile When it is a break code out of place, reserved or truncated.
	 */
	private function simple( int $info ): ?bool {
		$skip = match ( true ) {
			$info < 24  => 0,
			24 === $info => 1,
			25 === $info => 2,
			26 === $info => 4,
			27 === $info => 8,
			default      => throw new UnreadableFile( 'A C2PA CBOR item is malformed.' ),
		};

		Bytes::slice( $this->data, $this->offset, $skip );
		$this->offset += $skip;

		return match ( $info ) {
			20      => false,
			21      => true,
			default => null,
		};
	}

	/**
	 * Refuses a count of items that the bytes left could not hold, each item
	 * taking at least one byte, before anything is allocated for them.
	 *
	 * @param int $count Number of entries.
	 * @param int $size  Items in each entry (1 for an array, 2 for a map).
	 *
	 * @throws UnreadableFile When fewer bytes are left.
	 */
	private function fits( int $count, int $size ): void {
		if ( $count > intdiv( strlen( $this->data ) - $this->offset, $size ) ) {
			throw new UnreadableFile( 'A C2PA CBOR item has a false length.' );
		}
	}
}
