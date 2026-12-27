<?php
/**
 * PNG container reader.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Detection;

use Imprinta\Domain\AigcLabel;
use Imprinta\Domain\Container;
use Imprinta\Domain\SkippedText;

defined( 'ABSPATH' ) || exit;

/**
 * Walks PNG chunks to IEND. For `tEXt`, `zTXt` and `iTXt` it reads the keyword
 * first, and the body only for the keywords the detector uses: XMP and
 * `Software` in full (CRC checked), a tool's generation parameters only their
 * head and at most 32 compressed ones (more are damage), the `AIGC` label up
 * to 64 KiB, and the free text of `Title`, `Description` and `Comment` up to
 * 64 KiB, to look for an AI mention and to tell NovelAI's settings in `Comment`
 * by their shape (ADR 0016). The XMP properties ImageMagick writes in chunks of
 * their own (PngProperties) are read as free text is. Its raw profiles of XMP, EXIF and IPTC
 * are decoded. `eXIf` and `caBX` (C2PA) are read in full, CRC checked; every
 * other chunk, image data included, is skipped by its length without being
 * read. A chunk skipped for a wrong CRC is noted by its keyword, or its type
 * when it has none. Damage inside a chunk spoils only what it holds and is
 * reported once the walk ends; only a damaged chunk structure stops the walk
 * (ADR 0008).
 */
final class PngReader implements ContainerReader {

	/**
	 * Most chunks walked; large images split IDAT into many chunks.
	 */
	private const MAX_CHUNKS = 100000;

	/**
	 * Largest chunk length the PNG specification allows.
	 */
	private const MAX_CHUNK_LENGTH = 0x7FFFFFFF;

	/**
	 * Largest `Software` text, compressed or decompressed, in bytes.
	 */
	public const MAX_TEXT_LENGTH = 64 * 1024;

	/**
	 * Largest `eXIf` chunk read, in bytes.
	 */
	private const MAX_EXIF_LENGTH = 1024 * 1024;

	/**
	 * Bytes read to find a keyword: at most 79 characters and its NUL.
	 */
	public const KEYWORD_PROBE = 80;

	/**
	 * Bytes of generation parameters inflated to recognise them: never the
	 * whole prompt.
	 */
	private const PARAMETERS_HEAD = 64;

	/**
	 * Raw bytes read from a generation-parameters chunk, enough to inflate
	 * PARAMETERS_HEAD bytes.
	 */
	private const PARAMETERS_PROBE = 1024;

	/**
	 * Most compressed generation-parameters chunks inflated in one file: a
	 * chunk of a few hundred bytes can inflate to about 260 KB before
	 * PARAMETERS_HEAD is checked, and a file can hold tens of thousands.
	 */
	private const MAX_COMPRESSED_PARAMETERS = 32;

	private const XMP_KEYWORD = SkippedText::XMP_CHUNK;

	private const XMP_PROFILE = SkippedText::XMP_PROFILE;

	private const EXIF_PROFILE = 'Raw profile type exif';

	/**
	 * The general keyword NovelAI writes its settings under, as JSON.
	 */
	private const COMMENT_KEYWORD = 'Comment';

	/**
	 * The AIGC label's own keyword (GB 45438-2025, research §1).
	 */
	private const AIGC_KEYWORD = 'AIGC';

	/**
	 * Keywords of free text, in lower case since some tools write them so,
	 * and the field name kept for each.
	 */
	private const FREE_TEXT = array(
		'title'       => 'Title',
		'description' => 'Description',
		'comment'     => 'Comment',
	);

	/**
	 * Bytes of a chunk read at a time.
	 */
	private const PIECE = 1024 * 1024;

	/**
	 * Raw bytes read from a free-text, property or `AIGC` chunk: enough to inflate the text cap
	 * from data that barely compresses.
	 */
	private const FREE_TEXT_PROBE = 2 * GenerationParameters::MAX_TEXT_LENGTH + self::KEYWORD_PROBE;

	/**
	 * Keywords of the ImageMagick raw profiles read, matched exactly, and the
	 * most bytes each may hold once decoded. An IPTC one has no cap of its own
	 * but those of IptcParser, so only the file's total bounds it.
	 */
	private const RAW_PROFILES = array(
		self::XMP_PROFILE       => XmpParser::MAX_XMP_LENGTH,
		self::EXIF_PROFILE      => self::MAX_EXIF_LENGTH,
		'Raw profile type iptc' => MetadataPayloads::MAX_TOTAL_LENGTH,
		'Raw profile type 8bim' => MetadataPayloads::MAX_TOTAL_LENGTH,
	);

	/**
	 * What the compressed raw profiles may inflate to.
	 *
	 * @var InflateBudget
	 */
	private InflateBudget $profile_budget;

	/**
	 * What the compressed XMP and `Software` texts may inflate to: apart from
	 * the raw profiles, so neither takes the place of the other.
	 *
	 * @var InflateBudget
	 */
	private InflateBudget $text_budget;

	/**
	 * Compressed generation-parameters chunks met so far.
	 *
	 * @var int
	 */
	private int $compressed_parameters = 0;

	/**
	 * IPTC raw profiles, decoded; their image resources are counted together.
	 *
	 * @var list<string>
	 */
	private array $iptc = array();

	/**
	 * Whether a C2PA store was refused: any other is then not the only one.
	 *
	 * @var bool
	 */
	private bool $store_refused = false;

	/**
	 * Message of the first damage met, whether or not it stopped the walk. Not
	 * the exception: its trace can hold the text being decoded.
	 *
	 * @var string|null
	 */
	private ?string $damage = null;

	/**
	 * {@inheritDoc}
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
	 */
	public function read( BoundedReader $file, MetadataPayloads $payloads ): void {
		$this->compressed_parameters = 0;
		$this->profile_budget        = new InflateBudget();
		$this->text_budget           = new InflateBudget();
		$this->iptc                  = array();
		$this->store_refused         = false;
		$this->damage                = null;

		try {
			$this->walk( $file, $payloads );
		} catch ( UnreadableFile $e ) {
			$this->damage ??= $e->getMessage();
		}

		if ( $this->store_refused ) {
			$payloads->c2pa = array(); // Several stores: none counts (C2PA §14.5.2.1), even if only one was kept.
		}

		try {
			$iptc           = IptcParser::profile_blocks( $this->iptc );
			$payloads->iptc = $iptc['blocks'];
			$this->damage ??= $iptc['damage']?->getMessage();
		} catch ( UnreadableFile $e ) {
			$this->damage ??= $e->getMessage();
		}
		$this->iptc = array();

		if ( null !== $this->damage ) {
			throw new UnreadableFile( $this->damage ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- One of this plugin's own messages; escaped where it is shown.
		}
	}

	/**
	 * Walks the chunks to IEND. Damage inside a chunk does not stop it.
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the chunk structure is corrupt or there are too many chunks.
	 */
	private function walk( BoundedReader $file, MetadataPayloads $payloads ): void {
		$offset = 8;

		for ( $i = 0; $i < self::MAX_CHUNKS; $i++ ) {
			$header = $file->read( $offset, 8 );
			$length = Bytes::u32be( $header, 0 );
			$type   = substr( $header, 4, 4 );

			if ( $length > self::MAX_CHUNK_LENGTH || $length > $file->size() - $offset - 12 ) {
				throw new UnreadableFile( 'A PNG chunk has a false length.' );
			}

			if ( 'IEND' === $type ) {
				return;
			}

			try {
				$this->chunk( $file, $offset, $type, $length, $payloads );
			} catch ( UnreadableFile $e ) {
				$this->damage ??= $e->getMessage();
				unset( $e ); // Its trace can hold the damaged text: free it before the next chunk is read.
			}

			$offset += 12 + $length;
		}

		throw new UnreadableFile( 'The PNG file has too many chunks.' );
	}

	/**
	 * Files one chunk, if its type holds metadata.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $offset   Chunk start.
	 * @param string           $type     Chunk type.
	 * @param int              $length   Chunk data length, already checked against the file.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the chunk is corrupt or over a cap.
	 */
	private function chunk( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads ): void {
		if ( 'eXIf' === $type ) {
			$data = $this->checked_body( $file, $offset, $type, $length, self::MAX_EXIF_LENGTH );
			if ( null !== $data ) {
				$payloads->exif[] = $payloads->admit( $data );
			} else {
				$payloads->skipped_text[] = new SkippedText( Container::Exif, $type );
			}
		} elseif ( 'caBX' === $type ) {
			$payloads->c2pa_found = true;
			try {
				$data = $this->checked_body( $file, $offset, $type, $length, JumbfStore::MAX_STORE_LENGTH );
				if ( null !== $data ) {
					$payloads->c2pa[] = $payloads->admit( $data );
				}
			} catch ( UnreadableFile $e ) {
				$this->store_refused = true;
				throw $e;
			}
		} elseif ( in_array( $type, array( 'tEXt', 'zTXt', 'iTXt' ), true ) ) {
			$this->text( $file, $offset, $type, $length, $payloads );
		}
	}

	/**
	 * Files one text chunk, reading its body only when its keyword is used.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $offset   Chunk start.
	 * @param string           $type     Chunk type.
	 * @param int              $length   Chunk data length.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the chunk is corrupt or over a cap.
	 */
	private function text( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads ): void {
		$probe = $file->read( $offset + 8, min( self::KEYWORD_PROBE, $length ) );
		$nul   = strpos( $probe, "\x00" );
		if ( false === $nul ) {
			return; // No keyword terminator: not a valid text chunk, skip it.
		}

		$keyword = substr( $probe, 0, $nul );

		if ( GenerationParameters::is_keyword( $keyword ) ) {
			$this->parameters( $file, $offset, $type, $length, $payloads, $keyword );
			return;
		}

		if ( self::AIGC_KEYWORD === $keyword ) {
			if ( $payloads->admit_aigc_label() ) {
				$this->aigc_label( $file, $offset, $type, $length, $payloads );
			}
			return;
		}

		$field = self::FREE_TEXT[ strtolower( $keyword ) ] ?? null;
		if ( null !== $field ) {
			if ( $payloads->admit_text( Container::PngText, $field ) ) {
				$this->free_text( $file, $offset, $type, $length, $payloads, $field, self::COMMENT_KEYWORD === $keyword );
			}
			return;
		}

		$property = PngProperties::field( $keyword );
		if ( null !== $property ) {
			if ( $payloads->admit_text( Container::PngProperty, $property ) ) {
				$this->property( $file, $offset, $type, $length, $payloads, $keyword, $property );
			}
			return;
		}

		if ( isset( self::RAW_PROFILES[ $keyword ] ) ) {
			$this->raw_profile( $file, $offset, $type, $length, $payloads, $keyword );
			return;
		}

		$max = match ( $keyword ) {
			self::XMP_KEYWORD => XmpParser::MAX_XMP_LENGTH,
			'Software'        => self::MAX_TEXT_LENGTH,
			default           => null,
		};
		if ( null === $max ) {
			return;
		}

		$data = $this->checked_body( $file, $offset, $type, $length, $max + self::KEYWORD_PROBE );
		if ( null === $data ) {
			$payloads->skipped_text[] = new SkippedText( self::XMP_KEYWORD === $keyword ? Container::Xmp : Container::PngText, $keyword );
			return;
		}

		[ $text, $compressed ] = self::text_body( $type, $data );
		$text                  = $this->whole( $text, $compressed, $max );

		if ( self::XMP_KEYWORD === $keyword ) {
			$payloads->xmp[] = $payloads->admit( $text );
		} else {
			$payloads->png_software[] = $payloads->admit( $text );
		}
	}

	/**
	 * Files one chunk of a tool's generation parameters, from its head only
	 * and with no CRC check: the body is never read in full. One whose stream
	 * stops within that head is damaged, but what was read still counts.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $offset   Chunk start.
	 * @param string           $type     Chunk type.
	 * @param int              $length   Chunk data length.
	 * @param MetadataPayloads $payloads Where to put it.
	 * @param string           $keyword  Its keyword, one of GenerationParameters.
	 *
	 * @throws UnreadableFile When the chunk is corrupt or truncated, or is one compressed chunk too many.
	 */
	private function parameters( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads, string $keyword ): void {
		$probe                 = min( $length, strlen( $keyword ) + self::PARAMETERS_PROBE );
		[ $text, $compressed ] = self::text_body( $type, $file->read( $offset + 8, $probe ) );
		$truncated             = false;
		if ( $compressed ) {
			if ( ++$this->compressed_parameters > self::MAX_COMPRESSED_PARAMETERS ) {
				throw new UnreadableFile( 'The PNG has more compressed generation parameters than the analysis limit.' );
			}
			[ $text, $cut, $ended ] = Inflater::inflate( $text, self::PARAMETERS_HEAD );
			$truncated              = $probe === $length && ! $cut && ! $ended;
		}

		if ( GenerationParameters::recognise( $keyword, substr( $text, 0, self::PARAMETERS_HEAD ) ) ) {
			$payloads->generation_parameters[] = $keyword;
		}
		if ( $truncated ) {
			throw new UnreadableFile( 'Compressed metadata is truncated.' );
		}
	}

	/**
	 * Files one ImageMagick raw profile as the container it holds. Only the
	 * bytes decoded from a sound one count towards the payload caps, so a
	 * damaged one never takes the place of other metadata; what the compressed
	 * ones inflate to has caps of its own.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $offset   Chunk start.
	 * @param string           $type     Chunk type.
	 * @param int              $length   Chunk data length.
	 * @param MetadataPayloads $payloads Where to put it.
	 * @param string           $keyword  One of RAW_PROFILES.
	 *
	 * @throws UnreadableFile When the profile is damaged or over a cap.
	 */
	private function raw_profile( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads, string $keyword ): void {
		$max  = self::RAW_PROFILES[ $keyword ];
		$data = $this->checked_body( $file, $offset, $type, $length, RawProfile::max_text( $max ) + self::KEYWORD_PROBE );
		if ( null === $data ) {
			$container = match ( $keyword ) {
				self::XMP_PROFILE  => Container::Xmp,
				self::EXIF_PROFILE => Container::Exif,
				default            => Container::Iptc,
			};
			$payloads->skipped_text[] = new SkippedText( $container, $keyword );
			return;
		}

		[ $text, $compressed ] = self::text_body( $type, $data );
		unset( $data );
		if ( $compressed ) {
			$this->profile_budget->admit();
		}

		$profile = RawProfile::from_head( $compressed ? Inflater::inflate( $text, RawProfile::MAX_HEADER )[0] : $text );
		if ( $profile->length > $max ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}
		if ( $compressed ) {
			// One byte over is enough for RawProfile to refuse it.
			[ $text ] = $this->profile_budget->inflate( $text, $profile->text_limit() + 1 );
		}

		$data = $payloads->admit( $profile->decode( $text ) );
		match ( $keyword ) {
			self::XMP_PROFILE  => $payloads->xmp[]  = $data,
			self::EXIF_PROFILE => $payloads->exif[] = $data,
			default            => $this->iptc[]     = $data,
		};
	}

	/**
	 * Files what an `AIGC` chunk says. The keyword is the label's own, so a
	 * damaged chunk is an unreadable label, never an error; a blank one is none.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $offset   Chunk start.
	 * @param string           $type     Chunk type.
	 * @param int              $length   Chunk data length.
	 * @param MetadataPayloads $payloads Where to put it.
	 *
	 * @throws UnreadableFile When the file cannot be read.
	 */
	private function aigc_label( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads ): void {
		[ $text, $cut, $truncated ] = $this->capped_text( $file, $offset, $type, $length );

		$label = null === $text || $truncated ? AigcLabel::Uncertain : AigcParser::png( $text, $cut );
		if ( null !== $label ) {
			$payloads->aigc_labels[] = $label;
		}
	}

	/**
	 * Files one free-text chunk, read up to GenerationParameters::MAX_TEXT_LENGTH:
	 * over the cap it is read up to it, and when it is damaged (bad CRC,
	 * corrupt or truncated zlib, a missing header field) it is skipped and
	 * noted, never an error. A `Comment` holding NovelAI's settings, which a
	 * person did not type, is only flagged.
	 *
	 * @param BoundedReader    $file       File.
	 * @param int              $offset     Chunk start.
	 * @param string           $type       Chunk type.
	 * @param int              $length     Chunk data length.
	 * @param MetadataPayloads $payloads   Where to put it.
	 * @param string           $field      Field name to keep.
	 * @param bool             $is_comment Whether it may hold NovelAI's settings.
	 *
	 * @throws UnreadableFile When the file cannot be read.
	 */
	private function free_text( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads, string $field, bool $is_comment ): void {
		[ $text, $cut, $truncated ] = $this->capped_text( $file, $offset, $type, $length );

		if ( null !== $text && $is_comment && GenerationParameters::novelai( $text, $cut ) ) {
			$payloads->novelai_comment = true;
		} elseif ( null === $text || $truncated ) {
			$payloads->skipped_text[] = new SkippedText( Container::PngText, $field );
		} else {
			$payloads->free_text[] = array( Container::PngText, $field, $text );
		}
	}

	/**
	 * Files one XMP property in a chunk of its own, read as free text is: up
	 * to the cap, and skipped and noted when it is damaged, never an error.
	 *
	 * @param BoundedReader    $file     File.
	 * @param int              $offset   Chunk start.
	 * @param string           $type     Chunk type.
	 * @param int              $length   Chunk data length.
	 * @param MetadataPayloads $payloads Where to put it.
	 * @param string           $keyword  One of PngProperties.
	 * @param string           $field    Name of the property, kept when it is skipped.
	 *
	 * @throws UnreadableFile When the file cannot be read.
	 */
	private function property( BoundedReader $file, int $offset, string $type, int $length, MetadataPayloads $payloads, string $keyword, string $field ): void {
		[ $text, , $truncated ] = $this->capped_text( $file, $offset, $type, $length );

		if ( null === $text || $truncated ) {
			$payloads->skipped_text[] = new SkippedText( Container::PngProperty, $field );
		} else {
			$payloads->png_properties[] = array( $keyword, $text );
		}
	}

	/**
	 * A chunk's text up to GenerationParameters::MAX_TEXT_LENGTH, null when it
	 * is damaged; whether it is only the start of the value; and whether that
	 * is because its zlib stream stops before its end.
	 *
	 * @param BoundedReader $file   File.
	 * @param int           $offset Chunk start.
	 * @param string        $type   Chunk type.
	 * @param int           $length Chunk data length.
	 * @return array{string|null, bool, bool}
	 *
	 * @throws UnreadableFile When the file cannot be read.
	 */
	private function capped_text( BoundedReader $file, int $offset, string $type, int $length ): array {
		$whole = $length <= self::FREE_TEXT_PROBE;
		$data  = $whole ? $this->checked_body( $file, $offset, $type, $length, self::FREE_TEXT_PROBE ) : $file->read( $offset + 8, self::FREE_TEXT_PROBE );
		$max   = GenerationParameters::MAX_TEXT_LENGTH;
		$ended = true;
		$cut   = false;
		$text  = null;

		try {
			if ( null !== $data ) {
				[ $body, $compressed ] = self::text_body( $type, $data );
				if ( $compressed ) {
					[ $text, $cut, $ended ] = Inflater::inflate( $body, $max );
				} else {
					$cut  = ! $whole || strlen( $body ) > $max;
					$text = substr( $body, 0, $max );
				}
			}
		} catch ( UnreadableFile ) {
			$text = null;
		}

		return array( $text, $cut || ! $ended, $whole && ! $cut && ! $ended );
	}

	/**
	 * The chunk data, or null when its CRC is wrong (a damaged ancillary
	 * chunk is skipped, as decoders do, and the caller says so). Over $max it is
	 * refused. It is read in pieces: $max may be over the longest single read,
	 * as the hex of a raw profile takes twice its data.
	 *
	 * @param BoundedReader $file   File.
	 * @param int           $offset Chunk start.
	 * @param string        $type   Chunk type.
	 * @param int           $length Chunk data length.
	 * @param int           $max    Largest length accepted.
	 *
	 * @throws UnreadableFile When the chunk is over $max or cannot be read.
	 */
	private function checked_body( BoundedReader $file, int $offset, string $type, int $length, int $max ): ?string {
		// With its CRC, and before the first piece: a chunk that cannot be read whole must not use up what the file has left.
		if ( $length > $max || $length + 4 > $file->remaining() ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}

		$context = hash_init( 'crc32b' );
		hash_update( $context, $type );

		$data = '';
		for ( $done = 0; $done < $length; $done += self::PIECE ) {
			$piece = $file->read( $offset + 8 + $done, min( self::PIECE, $length - $done ) );
			hash_update( $context, $piece );
			$data .= $piece;
		}

		return hash_final( $context, true ) === $file->read( $offset + 8 + $length, 4 ) ? $data : null;
	}

	/**
	 * The text after the keyword and the header fields of its chunk type,
	 * and whether it is zlib data.
	 *
	 * @param string $type Chunk type.
	 * @param string $data Chunk data (or its start).
	 * @return array{string, bool}
	 *
	 * @throws UnreadableFile When a header field is missing.
	 */
	public static function text_body( string $type, string $data ): array {
		[ , $position ] = Bytes::cstring( $data, 0 );
		$compressed     = false;

		if ( 'zTXt' === $type ) {
			$compressed = true;
			++$position; // Compression method.
		} elseif ( 'iTXt' === $type ) {
			$compressed     = 1 === Bytes::u8( $data, $position );
			[ , $position ] = Bytes::cstring( $data, $position + 2 ); // Language tag.
			[ , $position ] = Bytes::cstring( $data, $position ); // Translated keyword.
		}

		return array( Bytes::slice( $data, $position, strlen( $data ) - $position ), $compressed );
	}

	/**
	 * The whole text, inflated if needed. Over $max, or a compressed stream
	 * that stops before its end, is refused.
	 *
	 * @param string $text       Raw text.
	 * @param bool   $compressed Whether it is zlib data.
	 * @param int    $max        Cap in bytes.
	 *
	 * @throws UnreadableFile When the text is over the cap, truncated or corrupt.
	 */
	private function whole( string $text, bool $compressed, int $max ): string {
		if ( ! $compressed ) {
			if ( strlen( $text ) > $max ) {
				throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
			}
			return $text;
		}

		$this->text_budget->admit();
		[ $text, $cut ] = $this->text_budget->inflate( $text, $max );
		if ( $cut ) {
			throw new UnreadableFile( 'Compressed metadata is larger than the decompression limit.' );
		}

		return $text;
	}
}
