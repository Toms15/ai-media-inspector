<?php
/**
 * Raw metadata collected from a file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\AigcLabel;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\SkippedText;

defined( 'ABSPATH' ) || exit;

/**
 * What the container readers lifted out of one file, before it is parsed:
 * XMP packets, TIFF (EXIF) blocks, IPTC IIM blocks, PNG text values, C2PA
 * manifest stores. Filled
 * by one reader during one Analysis; the total size is capped. Generation
 * parameters are kept as the keyword only: their text never leaves the reader.
 */
final class MetadataPayloads {

	/**
	 * Largest total of payload bytes kept from one file.
	 */
	public const MAX_TOTAL_LENGTH = 8 * 1024 * 1024;

	/**
	 * Most payloads kept from one file.
	 */
	public const MAX_PAYLOADS = 256;

	/**
	 * Most free texts read from one file's PNG text chunks, property chunks
	 * included, and JPEG comments.
	 */
	public const MAX_FREE_TEXTS = 32;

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
	 * Whether a PNG `Comment` holds NovelAI's generation settings; it counts
	 * only beside a `Software` of `NovelAI`. The text itself is not kept.
	 *
	 * @var bool
	 */
	public bool $novelai_comment = false;

	/**
	 * What the AIGC labels in PNG text chunks say. Their text is not kept.
	 *
	 * @var list<AigcLabel>
	 */
	public array $aigc_labels = array();

	/**
	 * PNG AIGC labels read, or tried, so far.
	 *
	 * @var int
	 */
	private int $aigc_read = 0;

	/**
	 * Free text found in PNG text chunks and JPEG comments, each at most
	 * AiMentions::MAX_TEXT_LENGTH bytes: container, field name, text. Held
	 * only while the file is analysed.
	 *
	 * @var list<array{Container, string, string}>
	 */
	public array $free_text = array();

	/**
	 * XMP properties found in PNG text chunks of their own (PngProperties):
	 * keyword, and text of at most 64 KiB. Held only while the file is
	 * analysed.
	 *
	 * @var list<array{string, string}>
	 */
	public array $png_properties = array();

	/**
	 * Free-text fields and PNG property chunks that could not be read and were skipped.
	 *
	 * @var list<SkippedText>
	 */
	public array $skipped_text = array();

	/**
	 * Free texts read, or tried, so far.
	 *
	 * @var int
	 */
	private int $texts = 0;

	/**
	 * C2PA manifest stores (JUMBF), one per store found.
	 *
	 * @var list<string>
	 */
	public array $c2pa = array();

	/**
	 * Whether a C2PA manifest store was identified, even one that could not
	 * be lifted out (damaged, over a cap).
	 *
	 * @var bool
	 */
	public bool $c2pa_found = false;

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
	 * Whether one more free text may be read; past MAX_FREE_TEXTS it is
	 * noted as skipped instead. Free text has a cap of its own, so it can
	 * never use up the one of the other metadata and turn a readable file
	 * into an error (ADR 0016).
	 *
	 * @param Container $container Where the text is.
	 * @param string    $field     Name of its field.
	 */
	public function admit_text( Container $container, string $field ): bool {
		if ( $this->texts >= self::MAX_FREE_TEXTS ) {
			$this->skipped_text[] = new SkippedText( $container, $field );
			return false;
		}

		++$this->texts;

		return true;
	}

	/**
	 * Whether one more PNG AIGC label may be read; past
	 * AigcParser::MAX_LABELS the rest are ignored.
	 */
	public function admit_aigc_label(): bool {
		return ++$this->aigc_read <= AigcParser::MAX_LABELS;
	}

	/**
	 * Counts $payload against the caps. A refused one is not counted, so later
	 * ones that fit are still kept.
	 *
	 * @param string $payload Payload about to be kept.
	 *
	 * @throws UnreadableFile When a cap is exceeded.
	 */
	public function admit( string $payload ): string {
		$this->check_room( strlen( $payload ) );

		$this->length += strlen( $payload );
		++$this->count;

		return $payload;
	}

	/**
	 * Refuses a payload of $length bytes as admit() would, but before it is
	 * read, so one over the caps is never read only to be thrown away.
	 * Nothing is counted.
	 *
	 * @param int $length Length of the payload about to be read.
	 *
	 * @throws UnreadableFile When a cap would be exceeded.
	 */
	public function check_room( int $length ): void {
		if ( $length > self::MAX_TOTAL_LENGTH - $this->length || $this->count >= self::MAX_PAYLOADS ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}
	}
}
