<?php
/**
 * Bounded file reader.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use SplFileObject;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Reads an image file by offset and length, never as a whole. Every range is
 * checked against the file size, one read is capped, and so is the total read
 * from one file.
 */
final class BoundedReader {

	/**
	 * Longest single read, in bytes.
	 */
	public const MAX_READ_LENGTH = 4 * 1024 * 1024;

	/**
	 * Default budget for everything read from one file, in bytes.
	 */
	public const MAX_TOTAL_READ = 12 * 1024 * 1024;

	/**
	 * Bytes read so far.
	 *
	 * @var int
	 */
	private int $total = 0;

	/**
	 * Builds a reader over an open file.
	 *
	 * @param SplFileObject $file   Open file.
	 * @param int           $size   File size in bytes.
	 * @param int           $budget Total bytes this reader may read.
	 */
	private function __construct(
		private readonly SplFileObject $file,
		private readonly int $size,
		private readonly int $budget,
	) {}

	/**
	 * Opens a file for reading.
	 *
	 * @param string $path   Absolute path.
	 * @param int    $budget Total bytes the reader may read.
	 *
	 * @throws UnreadableFile When the file is missing or cannot be opened.
	 */
	public static function open( string $path, int $budget = self::MAX_TOTAL_READ ): self {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new UnreadableFile( 'The file is missing or not readable.' );
		}

		try {
			$file = new SplFileObject( $path, 'rb' );
			$size = $file->fstat()['size'];
		} catch ( Throwable ) {
			throw new UnreadableFile( 'The file could not be opened.' );
		}

		return new self( $file, $size, $budget );
	}

	/**
	 * File size in bytes.
	 */
	public function size(): int {
		return $this->size;
	}

	/**
	 * Bytes that may still be read from the file.
	 */
	public function remaining(): int {
		return $this->budget - $this->total;
	}

	/**
	 * Exactly $length bytes from $offset.
	 *
	 * @param int $offset Start, from the beginning of the file.
	 * @param int $length Number of bytes.
	 *
	 * @throws UnreadableFile When the range is outside the file or over a cap.
	 */
	public function read( int $offset, int $length ): string {
		if ( $offset < 0 || $length < 0 || $offset > $this->size || $length > $this->size - $offset ) {
			throw new UnreadableFile( 'A length or offset points outside the file.' );
		}

		if ( $length > self::MAX_READ_LENGTH || $length > $this->budget - $this->total ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}

		if ( 0 === $length ) {
			return '';
		}

		$this->total += $length;

		if ( 0 !== $this->file->fseek( $offset ) ) {
			throw new UnreadableFile( 'The file could not be read.' );
		}

		$bytes = $this->file->fread( $length );
		if ( false === $bytes || strlen( $bytes ) !== $length ) {
			throw new UnreadableFile( 'The file could not be read.' );
		}

		return $bytes;
	}
}
