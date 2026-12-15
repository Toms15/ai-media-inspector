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
 * number with a fraction.
 *
 * C2PA requires deterministic encoding, so indefinite lengths are refused.
 * Non-shortest integers are accepted (C2PA allows them for hash ranges).
 * Every length is checked against the bytes left, and nesting depth and the
 * number of items are capped.
 */
final class Cbor {

	/**
	 * Deepest nesting of arrays, maps and tags.
	 */
	public const MAX_DEPTH = 16;

	/**
	 * Most items decoded from one document.
	 */
	public const MAX_ITEMS = 65536;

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
		if ( $depth > self::MAX_DEPTH || ++$this->items > self::MAX_ITEMS ) {
			throw new UnreadableFile( 'A C2PA CBOR item is larger than the analysis limit.' );
		}

		$initial = Bytes::u8( $this->data, $this->offset++ );
		$major   = $initial >> 5;
		$info    = $initial & 0x1F;

		if ( 7 === $major ) {
			return $this->simple( $info );
		}

		$argument = $this->argument( $info );

		switch ( $major ) {
			case 0:
				return $argument;
			case 1:
				return -1 - $argument;
			case 2:
			case 3:
				$value         = Bytes::slice( $this->data, $this->offset, $argument );
				$this->offset += $argument;
				return $value;
			case 4:
				$this->fits( $argument, 1 );
				$list = array();
				for ( $i = 0; $i < $argument; $i++ ) {
					$list[] = $this->item( $depth + 1 );
				}
				return $list;
			case 5:
				$this->fits( $argument, 2 );
				$map = array();
				for ( $i = 0; $i < $argument; $i++ ) {
					$text  = 3 === ( Bytes::u8( $this->data, $this->offset ) >> 5 );
					$key   = $this->item( $depth + 1 );
					$value = $this->item( $depth + 1 );
					// Only text keys are used by C2PA; the first of a duplicate wins.
					if ( $text && is_string( $key ) && ! array_key_exists( $key, $map ) ) {
						$map[ $key ] = $value;
					}
				}
				return $map;
			default:
				return $this->item( $depth + 1 ); // Tag: keep the tagged item.
		}
	}

	/**
	 * The argument encoded by the additional information $info.
	 *
	 * @param int $info Low five bits of the initial byte.
	 *
	 * @throws UnreadableFile When it is reserved, indefinite or truncated.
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
			default => throw new UnreadableFile( 'A C2PA CBOR item has an indefinite or reserved length.' ),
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
	 * @throws UnreadableFile When it is a break code, reserved or truncated.
	 */
	private function simple( int $info ): ?bool {
		$skip = match ( true ) {
			$info < 24  => 0,
			24 === $info => 1,
			25 === $info => 2,
			26 === $info => 4,
			27 === $info => 8,
			default      => throw new UnreadableFile( 'A C2PA CBOR item has an indefinite or reserved length.' ),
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
