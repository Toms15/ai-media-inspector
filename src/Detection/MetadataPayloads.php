<?php
/**
 * Raw metadata collected from a file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * What the container readers lifted out of one file, before it is parsed:
 * XMP packets, TIFF (EXIF) blocks, IPTC IIM blocks, PNG text values. Filled
 * by one reader during one Analysis; the total size is capped. Generation
 * parameters are kept as the keyword only: their text never leaves the reader.
 */
final class MetadataPayloads {

	/**
	 * Largest total of payload bytes kept from one file.
	 */
	public const MAX_TOTAL_LENGTH = 16 * 1024 * 1024;

	/**
	 * Most payloads kept from one file.
	 */
	public const MAX_PAYLOADS = 256;

	/**
	 * XMP packets.
	 *
	 * @var list<string>
	 */
	public array $xmp = array();

	/**
	 * Reassembled JPEG Extended XMP, by GUID.
	 *
	 * @var array<string, string>
	 */
	public array $extended_xmp = array();

	/**
	 * TIFF blocks holding EXIF.
	 *
	 * @var list<string>
	 */
	public array $exif = array();

	/**
	 * IPTC IIM blocks.
	 *
	 * @var list<string>
	 */
	public array $iptc = array();

	/**
	 * PNG `Software` text values.
	 *
	 * @var list<string>
	 */
	public array $png_software = array();

	/**
	 * Keywords of PNG text chunks holding generation parameters.
	 *
	 * @var list<string>
	 */
	public array $generation_parameters = array();

	/**
	 * Bytes kept so far.
	 *
	 * @var int
	 */
	private int $length = 0;

	/**
	 * Payloads kept so far.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Counts $payload against the caps.
	 *
	 * @param string $payload Payload about to be kept.
	 *
	 * @throws UnreadableFile When a cap is exceeded.
	 */
	public function admit( string $payload ): string {
		$this->length += strlen( $payload );
		++$this->count;

		if ( $this->length > self::MAX_TOTAL_LENGTH || $this->count > self::MAX_PAYLOADS ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}

		return $payload;
	}
}
