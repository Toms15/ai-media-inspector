<?php
/**
 * PNG container reader.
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
 * Walks PNG chunks to IEND. For `tEXt`, `zTXt` and `iTXt` it reads the keyword
 * first, and the body only for the keywords the detector uses: XMP and
 * `Software` in full (CRC checked), a tool's generation parameters only their
 * head and at most 32 compressed ones (more are damage), the `AIGC` label up
 * to 64 KiB, and the free text of `Title`, `Description` and `Comment` up to
 * 64 KiB, to look for an AI mention and to tell NovelAI's settings in `Comment`
 * by their shape (ADR 0016). ImageMagick's raw profiles of XMP, EXIF and IPTC
 * are decoded, each damaged on its own. `eXIf` and `caBX` (C2PA) are read in full, CRC
 * checked; every other chunk, image data included, is skipped by its length
 * without being read.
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
	private const KEYWORD_PROBE = 80;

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

	private const XMP_KEYWORD = 'XML:com.adobe.xmp';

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
	 * Raw bytes read from a free-text or `AIGC` chunk: enough to inflate the text cap
	 * from data that barely compresses.
	 */
	private const FREE_TEXT_PROBE = 2 * GenerationParameters::MAX_TEXT_LENGTH + self::KEYWORD_PROBE;

	/**
	 * Keywords of the ImageMagick raw profiles read, matched exactly, and the
	 * most bytes each may hold once decoded. An IPTC one has no cap of its own
	 * but those of IptcParser, so only the file's total bounds it.
	 */
	private const RAW_PROFILES = array(
		'Raw profile type xmp'  => XmpParser::MAX_XMP_LENGTH,
		'Raw profile type exif' => self::MAX_EXIF_LENGTH,
		'Raw profile type iptc' => MetadataPayloads::MAX_TOTAL_LENGTH,
		'Raw profile type 8bim' => MetadataPayloads::MAX_TOTAL_LENGTH,
	);

	/**
	 * Most compressed raw profiles inflated in one file, sound or not: a
	 * chunk of a few hundred bytes can inflate to about 260 KB before its
	 * header is checked.
	 */
	private const MAX_COMPRESSED_PROFILES = 256;

	/**
	 * Most text inflated from the raw profiles of one file, in bytes: about
	 * twice what the sound ones can take, since damaged ones do not count
	 * towards the caps of MetadataPayloads.
	 */
	private const MAX_PROFILE_TEXT = 32 * 1024 * 1024;

	/**
	 * Most bytes one byte of deflate data can inflate to.
	 */
	private const MAX_DEFLATE_RATIO = 1032;

	/**
	 * Compressed raw profiles met so far.
	 *
	 * @var int
	 */
	private int $compressed_profiles = 0;

	/**
	 * Bytes of raw profile text that may still be inflated.
	 *
	 * @var int
	 */
	private int $profile_text_left = self::MAX_PROFILE_TEXT;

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
		$this->compressed_profiles   = 0;
		$this->profile_text_left     = self::MAX_PROFILE_TEXT;
		$this->iptc                  = array();
		$this->damage                = null;

		try {
			$this->walk( $file, $payloads );
		} catch ( UnreadableFile $e ) {
			$this->damage ??= $e->getMessage();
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
	 * Walks the chunks to IEND.
	 *
	 * @param BoundedReader    $file     File to walk.
	 * @param MetadataPayloads $payloads Where to put what is found.
	 *
	 * @throws UnreadableFile When the structure is corrupt or over a cap.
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

			if ( 'eXIf' === $type ) {
				$data = $this->checked_body( $file, $offset, $type, $length, self::MAX_EXIF_LENGTH );
				if ( null !== $data ) {
					$payloads->exif[] = $payloads->admit( $data );
				}
			} elseif ( 'caBX' === $type ) {
				$payloads->c2pa_found = true;
				$data                 = $this->checked_body( $file, $offset, $type, $length, JumbfStore::MAX_STORE_LENGTH );
				if ( null !== $data ) {
					$payloads->c2pa[] = $payloads->admit( $data );
				}
			} elseif ( in_array( $type, array( 'tEXt', 'zTXt', 'iTXt' ), true ) ) {
				$this->text( $file, $offset, $type, $length, $payloads );
			}

			$offset += 12 + $length;
		}

		throw new UnreadableFile( 'The PNG file has too many chunks.' );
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
			// Only the head, and no CRC: the body is never read in full.
			[ $text, $compressed ] = self::text_body( $type, $file->read( $offset + 8, min( $length, $nul + self::PARAMETERS_PROBE ) ) );
			if ( $compressed && ++$this->compressed_parameters > self::MAX_COMPRESSED_PARAMETERS ) {
				// Not inflated: damage, reported once the walk ends.
				$this->damage ??= 'The PNG has more compressed generation parameters than the analysis limit.';
				return;
			}
			$head = $compressed ? Inflater::inflate( $text, self::PARAMETERS_HEAD )[0] : substr( $text, 0, self::PARAMETERS_HEAD );
			if ( GenerationParameters::recognise( $keyword, $head ) ) {
				$payloads->generation_parameters[] = $keyword;
			}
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

		if ( isset( self::RAW_PROFILES[ $keyword ] ) ) {
			try {
				$this->raw_profile( $file, $offset, $type, $length, $payloads, $keyword );
			} catch ( UnreadableFile $e ) {
				$this->damage ??= $e->getMessage(); // Only this profile is lost: the walk goes on.
			}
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
			return;
		}

		[ $text, $compressed ] = self::text_body( $type, $data );
		$text                  = self::whole( $text, $compressed, $max );

		if ( self::XMP_KEYWORD === $keyword ) {
			$payloads->xmp[] = $payloads->admit( $text );
		} else {
			$payloads->png_software[] = $payloads->admit( $text );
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
			return;
		}

		[ $text, $compressed ] = self::text_body( $type, $data );
		unset( $data );
		if ( $compressed && ++$this->compressed_profiles > self::MAX_COMPRESSED_PROFILES ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}

		$profile = RawProfile::from_head( $compressed ? Inflater::inflate( $text, RawProfile::MAX_HEADER )[0] : $text );
		if ( $profile->length > $max ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}
		if ( $compressed ) {
			$text = $this->profile_text( $text, $profile->text_limit() );
		}

		$data = $payloads->admit( $profile->decode( $text ) );
		match ( $keyword ) {
			'Raw profile type xmp'  => $payloads->xmp[]  = $data,
			'Raw profile type exif' => $payloads->exif[] = $data,
			default                 => $this->iptc[]     = $data,
		};
	}

	/**
	 * The text of a compressed raw profile, counted against MAX_PROFILE_TEXT.
	 * Past $limit it is cut one byte over, enough for RawProfile to refuse it.
	 * How far a corrupt stream got is not known, so it counts as the most its
	 * bytes could have inflated to.
	 *
	 * @param string $data  zlib stream (untrusted).
	 * @param int    $limit Longest text the profile can have.
	 *
	 * @throws UnreadableFile When the stream is corrupt or truncated, or the text is past the cap.
	 */
	private function profile_text( string $data, int $limit ): string {
		$max                      = min( $limit + 1, $this->profile_text_left );
		$left                     = $this->profile_text_left;
		$this->profile_text_left -= min( $max, self::MAX_DEFLATE_RATIO * strlen( $data ) );

		[ $text, $cut, $ended ]  = Inflater::inflate( $data, $max );
		$this->profile_text_left = $left - strlen( $text );

		if ( $cut && $max <= $limit ) {
			throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
		}
		if ( ! $cut && ! $ended ) {
			throw new UnreadableFile( 'Compressed metadata is truncated.' );
		}

		return $text;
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
	 * chunk is ignored, as decoders do). Over $max it is refused. It is read in
	 * pieces: $max may be over the longest single read, as the hex of a raw
	 * profile takes twice its data.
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
	private static function text_body( string $type, string $data ): array {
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
	private static function whole( string $text, bool $compressed, int $max ): string {
		if ( ! $compressed ) {
			if ( strlen( $text ) > $max ) {
				throw new UnreadableFile( 'The metadata is larger than the analysis limit.' );
			}
			return $text;
		}

		[ $text, $cut, $ended ] = Inflater::inflate( $text, $max );

		if ( $cut ) {
			throw new UnreadableFile( 'Compressed metadata is larger than the decompression limit.' );
		}

		if ( ! $ended ) {
			throw new UnreadableFile( 'Compressed metadata is truncated.' );
		}

		return $text;
	}
}
