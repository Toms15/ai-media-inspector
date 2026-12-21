<?php
/**
 * Marker writing on an attachment.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Metadata;

use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Analysis\DetectorFactory;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\IptcOrigin;
use AiMediaInspector\Domain\WriteMode;
use AiMediaInspector\Domain\WriteRecord;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a Digital Source Type to an attachment on a person's request (ADR
 * 0018): by default on a Marked copy made from the Original file, or, when
 * the site turned it on, on the attachment's own files as one transaction.
 * Every refusal leaves every file as it was. Afterwards the marked
 * attachment is analysed again and gets a Write record.
 */
final class MarkerWriting {

	/**
	 * Suffix of a Marked copy's file name, before the extension.
	 */
	public const COPY_SUFFIX = '-ai';

	/**
	 * Builds the service.
	 *
	 * @param Analyzer           $analyzer   Analyses the marked attachment again.
	 * @param AnalysisRepository $repository Detected status and Write records.
	 * @param SettingsStore      $settings   Whether to write to the attachment's own files.
	 * @param IptcXmpWriter      $writer     Writes one file.
	 */
	public function __construct(
		private readonly Analyzer $analyzer,
		private readonly AnalysisRepository $repository,
		private readonly SettingsStore $settings,
		private readonly IptcXmpWriter $writer = new IptcXmpWriter(),
	) {}

	/**
	 * The site's mode.
	 */
	public function mode(): WriteMode {
		return $this->settings->get()->iptc_update_original ? WriteMode::Original : WriteMode::Copy;
	}

	/**
	 * Writes the marker on the attachment or on a Marked copy of it.
	 *
	 * @param int         $attachment_id Image attachment.
	 * @param IptcOrigin  $origin        Digital Source Type to add.
	 * @param string|null $ai_system     AI system name to add, or null.
	 * @param bool        $names_system  Whether the marked attachment's Label names the AI system.
	 *
	 * @throws WriteRefused When nothing is written; every file is as it was.
	 */
	public function write( int $attachment_id, IptcOrigin $origin, ?string $ai_system, bool $names_system ): WriteOutcome {
		if ( ! IptcOrigin::offered_for( $this->repository->detected_status( $attachment_id ) ) ) {
			throw new WriteRefused( Refusal::AlreadyMarked ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$original = (string) wp_get_original_image_path( $attachment_id, true );
		if ( '' === $original ) {
			$original = (string) get_attached_file( $attachment_id, true );
		}
		if ( '' === $original || ! is_file( $original ) ) {
			throw new WriteRefused( Refusal::Io ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
		self::refuse_c2pa( $original );

		$mode    = $this->mode();
		$outcome = WriteMode::Copy === $mode
			? $this->copy( $attachment_id, $original, $origin, $ai_system )
			: $this->in_place( $attachment_id, $original, $origin, $ai_system );

		if ( $outcome->written ) {
			$this->analyzer->analyse( $outcome->attachment_id );
			$this->repository->save_write_record(
				$outcome->attachment_id,
				new WriteRecord( $origin, $mode, get_current_user_id(), new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $ai_system, $names_system )
			);
		}

		return $outcome;
	}

	/**
	 * A Marked copy: the Original file marked into a new file, a new
	 * attachment with the source's texts and parent, then its sizes.
	 *
	 * @param int         $source_id Source attachment.
	 * @param string      $original  Its Original file.
	 * @param IptcOrigin  $origin    Digital Source Type.
	 * @param string|null $ai_system AI system name.
	 *
	 * @throws WriteRefused When no copy is made.
	 */
	private function copy( int $source_id, string $original, IptcOrigin $origin, ?string $ai_system ): WriteOutcome {
		$post    = get_post( $source_id );
		$uploads = wp_upload_dir();
		if ( ! $post instanceof WP_Post || ! empty( $uploads['error'] ) || ! wp_mkdir_p( $uploads['path'] ) ) {
			throw new WriteRefused( Refusal::Io ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$temp = $this->writer->prepare( $original, $uploads['path'], $origin, $ai_system );
		if ( null === $temp ) {
			return new WriteOutcome( $source_id, WriteMode::Copy, false );
		}

		$name   = pathinfo( $original, PATHINFO_FILENAME ) . self::COPY_SUFFIX . '.' . pathinfo( $original, PATHINFO_EXTENSION );
		$target = trailingslashit( $uploads['path'] ) . wp_unique_filename( $uploads['path'], $name );
		( new FileSwap() )->commit( array( $target => $temp ) );

		$copy_id = wp_insert_attachment(
			array(
				'post_mime_type' => (string) get_post_mime_type( $source_id ),
				'post_title'     => $post->post_title,
				'post_content'   => $post->post_content,
				'post_excerpt'   => $post->post_excerpt,
				'post_status'    => 'inherit',
				'post_author'    => get_current_user_id(),
			),
			$target,
			$post->post_parent,
			true
		);
		if ( is_wp_error( $copy_id ) || 0 === $copy_id ) {
			wp_delete_file( $target );
			throw new WriteRefused( Refusal::Io ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		$alt = get_post_meta( $source_id, '_wp_attachment_image_alt', true );
		if ( is_string( $alt ) && '' !== $alt ) {
			update_post_meta( $copy_id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		}

		$metadata = self::generate( $copy_id, $target );
		if ( null === $metadata ) {
			wp_delete_attachment( $copy_id, true );
			throw new WriteRefused( Refusal::Io ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		// The Original file of the copy is marked; its sizes are made from it
		// and keep the marker only if the image editor keeps XMP.
		$prepared = array();
		$skipped  = array();
		foreach ( self::files( $copy_id, $metadata, false ) as $path ) {
			try {
				$file = $this->writer->prepare( $path, dirname( $path ), $origin, $ai_system );
			} catch ( WriteRefused $refusal ) {
				$skipped[ wp_basename( $path ) ] = $refusal;
				continue;
			}
			if ( null !== $file ) {
				$prepared[ $path ] = $file;
			}
		}
		try {
			( new FileSwap() )->commit( $prepared );
		} catch ( WriteRefused $refusal ) {
			foreach ( array_keys( $prepared ) as $path ) {
				$skipped[ wp_basename( $path ) ] = $refusal;
			}
		}

		return new WriteOutcome( $copy_id, WriteMode::Copy, true, $skipped );
	}

	/**
	 * The attachment's own files, as one transaction: every file is
	 * prepared before any is replaced. A size in a format that cannot be
	 * written is left as it is and reported.
	 *
	 * @param int         $attachment_id Attachment.
	 * @param string      $original      Its Original file.
	 * @param IptcOrigin  $origin        Digital Source Type.
	 * @param string|null $ai_system     AI system name.
	 *
	 * @throws WriteRefused When nothing is written; every file is as it was.
	 */
	private function in_place( int $attachment_id, string $original, IptcOrigin $origin, ?string $ai_system ): WriteOutcome {
		$metadata = wp_get_attachment_metadata( $attachment_id, true );
		$paths    = array_values( array_unique( array_merge( array( $original ), self::files( $attachment_id, is_array( $metadata ) ? $metadata : array(), true ) ) ) );
		$main     = array( $original, (string) get_attached_file( $attachment_id, true ) );

		$prepared = array();
		$skipped  = array();
		$refusal  = null;
		foreach ( $paths as $path ) {
			try {
				$file = $this->writer->prepare( $path, dirname( $path ), $origin, $ai_system );
			} catch ( WriteRefused $refused ) {
				$file = $refused;
			}
			if ( $file instanceof WriteRefused && ( Refusal::UnsupportedFormat !== $file->reason || in_array( $path, $main, true ) ) ) {
				$refusal = $file;
				break;
			}
			if ( $file instanceof WriteRefused ) {
				$skipped[ wp_basename( $path ) ] = $file;
			} elseif ( null !== $file ) {
				$prepared[ $path ] = $file;
			}
		}
		if ( null !== $refusal ) {
			foreach ( $prepared as $file ) {
				wp_delete_file( $file );
			}
			throw new WriteRefused( $refusal->reason, $refusal->format, $refusal->existing ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		if ( array() === $prepared ) {
			return new WriteOutcome( $attachment_id, WriteMode::Original, false, $skipped );
		}
		( new FileSwap() )->commit( $prepared );

		return new WriteOutcome( $attachment_id, WriteMode::Original, true, $skipped );
	}

	/**
	 * Refuses a file with an embedded C2PA manifest store or a Remote
	 * manifest reference, as the Detector finds them.
	 *
	 * @param string $path Original file.
	 *
	 * @throws WriteRefused When the file has C2PA.
	 */
	private static function refuse_c2pa( string $path ): void {
		try {
			$presence = DetectorFactory::php_detector()->detect( $path )->c2pa_presence;
		} catch ( Throwable ) {
			return; // The writer reads the file again and refuses what it cannot walk.
		}
		if ( C2paPresence::None !== $presence ) {
			throw new WriteRefused( Refusal::C2pa ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}
	}

	/**
	 * The attachment's files from its metadata, in its directory: the
	 * attached file (`-scaled`) and every size, with the Original file too
	 * when $with_original.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param array<string, mixed> $metadata      Its metadata.
	 * @param bool                 $with_original Whether to list the Original file.
	 * @return list<string>
	 */
	private static function files( int $attachment_id, array $metadata, bool $with_original ): array {
		$attached = (string) get_attached_file( $attachment_id, true );
		$original = (string) wp_get_original_image_path( $attachment_id, true );
		$base     = trailingslashit( dirname( $attached ) );
		$paths    = array( $attached );
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) ) {
				$paths[] = $base . wp_basename( $size['file'] );
			}
		}

		$paths = array_filter(
			array_unique( $paths ),
			static fn( string $path ): bool => '' !== $path && is_file( $path ) && ( $with_original || $path !== $original )
		);

		return array_values( $paths );
	}

	/**
	 * Generates the copy's metadata and sizes. PHP's Exif reader warns on an
	 * APP1 segment that holds XMP when there is no Exif; that one warning is
	 * silenced while core reads the copy, every other one passes on.
	 *
	 * @param int    $copy_id Copy attachment.
	 * @param string $file    Its file.
	 * @return array<string, mixed>|null
	 */
	private static function generate( int $copy_id, string $file ): ?array {
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$previous = null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Silences only the known Exif warning about an XMP APP1 segment.
		$previous = set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ) use ( &$previous ): bool {
				if ( str_contains( $message, 'Incorrect APP1 Exif Identifier Code' ) ) {
					return true;
				}

				return is_callable( $previous ) && (bool) $previous( $severity, $message, $file, $line );
			}
		);
		try {
			$metadata = wp_generate_attachment_metadata( $copy_id, $file );
		} finally {
			restore_error_handler();
		}
		if ( ! is_array( $metadata ) ) {
			return null;
		}
		wp_update_attachment_metadata( $copy_id, $metadata );

		return $metadata;
	}
}
