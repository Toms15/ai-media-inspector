<?php
/**
 * Checked binary reads from a string.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Reads integers and slices from bytes already in memory. Every read is
 * checked against the bytes available: a false length or offset throws
 * UnreadableFile instead of reading short.
 */
final class Bytes {

	/**
	 * Exactly $length bytes of $data from $offset.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Start.
	 * @param int    $length Number of bytes.
	 *
	 * @throws UnreadableFile When the range is outside $data.
	 */
	public static function slice( string $data, int $offset, int $length ): string {
		if ( $offset < 0 || $length < 0 || $offset > strlen( $data ) || $length > strlen( $data ) - $offset ) {
			throw new UnreadableFile( 'A length or offset points outside the metadata.' );
		}

		return substr( $data, $offset, $length );
	}

	/**
	 * Unsigned byte.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Position.
	 *
	 * @throws UnreadableFile When the range is outside $data.
	 */
	public static function u8( string $data, int $offset ): int {
		return ord( self::slice( $data, $offset, 1 ) );
	}

	/**
	 * Unsigned 16-bit integer.
	 *
	 * @param string $data       Bytes.
	 * @param int    $offset     Position.
	 * @param bool   $big_endian Byte order.
	 *
	 * @throws UnreadableFile When the range is outside $data.
	 */
	public static function u16( string $data, int $offset, bool $big_endian = true ): int {
		$value = unpack( $big_endian ? 'n' : 'v', self::slice( $data, $offset, 2 ) );

		return (int) ( false === $value ? 0 : $value[1] );
	}

	/**
	 * Unsigned 32-bit integer.
	 *
	 * @param string $data       Bytes.
	 * @param int    $offset     Position.
	 * @param bool   $big_endian Byte order.
	 *
	 * @throws UnreadableFile When the range is outside $data.
	 */
	public static function u32( string $data, int $offset, bool $big_endian = true ): int {
		$value = unpack( $big_endian ? 'N' : 'V', self::slice( $data, $offset, 4 ) );
		$value = (int) ( false === $value ? 0 : $value[1] );

		// Only on 32-bit PHP, where values from 2^31 wrap around.
		if ( $value < 0 ) {
			throw new UnreadableFile( 'A 32-bit length is too large for this PHP build.' );
		}

		return $value;
	}

	/**
	 * Unsigned big-endian 32-bit integer.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Position.
	 *
	 * @throws UnreadableFile When the range is outside $data.
	 */
	public static function u32be( string $data, int $offset ): int {
		return self::u32( $data, $offset );
	}

	/**
	 * Unsigned big-endian 64-bit integer; a value PHP cannot hold is refused.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Position.
	 *
	 * @throws UnreadableFile When the range is outside $data or the value is too large.
	 */
	public static function u64be( string $data, int $offset ): int {
		$high = self::u32( $data, $offset );
		if ( $high > 0x7FFFFFFF ) {
			throw new UnreadableFile( 'A 64-bit length is too large.' );
		}

		return ( $high << 32 ) | self::u32( $data, $offset + 4 );
	}

	/**
	 * The bytes from $offset up to the next NUL (excluded) and the position
	 * after it.
	 *
	 * @param string $data   Bytes.
	 * @param int    $offset Start.
	 * @return array{string, int}
	 *
	 * @throws UnreadableFile When there is no NUL.
	 */
	public static function cstring( string $data, int $offset ): array {
		$end = $offset >= 0 && $offset <= strlen( $data ) ? strpos( $data, "\x00", $offset ) : false;
		if ( false === $end ) {
			throw new UnreadableFile( 'A string in the metadata is not terminated.' );
		}

		return array( substr( $data, $offset, $end - $offset ), $end + 1 );
	}
}
