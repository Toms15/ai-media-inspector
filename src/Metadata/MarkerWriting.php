<?php
/**
 * Marker writing on an attachment.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Metadata;

use Imprinta\Analysis\Analyzer;
use Imprinta\Analysis\DetectorFactory;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\IptcOrigin;
use Imprinta\Domain\WriteMode;
use Imprinta\Domain\WriteRecord;
use Imprinta\Storage\AnalysisData;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\SettingsStore;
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
 * attachment is analysed again, gets a Write record, and other plugins are
 * told.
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
		return $this->settings->get()->write_in_place ? WriteMode::Original : WriteMode::Copy;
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
			// A fresh read: the plugin's own writing is no Rewritten file.
			// Whole seconds, as stored: the action and the record say the same time.
			$made_at = new DateTimeImmutable( gmdate( DATE_ATOM ), new DateTimeZone( 'UTC' ) );
			$record  = new WriteRecord( $origin, $mode, get_current_user_id(), $made_at, $ai_system, $names_system );
			$this->analyzer->analyse( $outcome->attachment_id, fresh: true, written: $record );
			AnalysisData::announce_writing( $attachment_id, $outcome->attachment_id, $record );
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

		$metadata = wp_get_attachment_metadata( $source_id, true );
		$recorded = self::recorded( $source_id, is_array( $metadata ) ? $metadata : array() );
		$temp     = $this->writer->prepare( $original, $uploads['path'], $origin, $ai_system, $recorded[ $original ] ?? null );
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
		$recorded = self::recorded( $copy_id, $metadata );
		$prepared = array();
		$skipped  = array();
		foreach ( self::files( $copy_id, $metadata, false ) as $path ) {
			try {
				$file = $this->writer->prepare( $path, dirname( $path ), $origin, $ai_system, $recorded[ $path ] ?? null );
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
	 * The attachment's own files, as one transaction (ADR 0018): every file
	 * is prepared before any is replaced, and one file that cannot be
	 * written, a size in another format included, refuses them all, naming
	 * that file.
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
		$metadata = is_array( $metadata ) ? $metadata : array();
		$recorded = self::recorded( $attachment_id, $metadata );
		$paths    = array_values( array_unique( array_merge( array( $original ), self::files( $attachment_id, $metadata, true ) ) ) );

		$prepared = array();
		$refusal  = null;
		foreach ( $paths as $path ) {
			try {
				$file = $this->writer->prepare( $path, dirname( $path ), $origin, $ai_system, $recorded[ $path ] ?? null );
			} catch ( WriteRefused $refused ) {
				$refusal = new WriteRefused( $refused->reason, $refused->format, $refused->existing, wp_basename( $path ) );
				break;
			}
			if ( null !== $file ) {
				$prepared[ $path ] = $file;
			}
		}
		if ( null !== $refusal ) {
			foreach ( $prepared as $file ) {
				wp_delete_file( $file );
			}
			throw $refusal; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		if ( array() === $prepared ) {
			return new WriteOutcome( $attachment_id, WriteMode::Original, false );
		}
		( new FileSwap() )->commit( $prepared );

		return new WriteOutcome( $attachment_id, WriteMode::Original, true );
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
	 * The width and height WordPress recorded for the attached file and for
	 * every size, by path. It records none for an Original file that was
	 * scaled.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param array<string, mixed> $metadata      Its metadata.
	 * @return array<string, array{int, int}>
	 */
	private static function recorded( int $attachment_id, array $metadata ): array {
		$attached = (string) get_attached_file( $attachment_id, true );
		$base     = trailingslashit( dirname( $attached ) );
		$files    = array( $attached => $metadata );
		foreach ( (array) ( $metadata['sizes'] ?? array() ) as $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) && is_string( $size['file'] ) ) {
				$files[ $base . wp_basename( $size['file'] ) ] = $size;
			}
		}

		$recorded = array();
		foreach ( $files as $path => $size ) {
			if ( is_numeric( $size['width'] ?? null ) && is_numeric( $size['height'] ?? null ) ) {
				$recorded[ $path ] = array( (int) $size['width'], (int) $size['height'] );
			}
		}

		return $recorded;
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
