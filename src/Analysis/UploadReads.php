<?php
/**
 * Follows the files uploaded in this request to their attachments.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Storage\AnalysisCodec;

defined( 'ABSPATH' ) || exit;

/**
 * Hands what was read in an upload's temporary file to the right attachment,
 * which does not exist yet (ADR 0004). Lives in memory, for one request.
 *
 * Every step is keyed by the file's own path, never by "the last upload":
 * the temporary file (`*_prefilter`), where it is moved to
 * (`pre_move_uploaded_file`), and the path the `wp_handle_upload` callbacks
 * leave. A callback may change the path, so each filter is bracketed by a
 * first and a last callback. An upload that fails midway never reaches the
 * next step, and whatever cannot be told for certain is dropped: the file is
 * then read on `add_attachment`, as without this class.
 *
 * A path that went through `wp_handle_upload` and now belongs to an
 * attachment that already existed is the sign of a replacement (ADR 0011).
 */
final class UploadReads {

	/**
	 * Open `*_prefilter` calls, innermost last.
	 *
	 * @var list<array{path: string, read: UploadRead|null}>
	 */
	private array $prefiltering = array();

	/**
	 * Reads by temporary file, with the hash of the file once filtered.
	 *
	 * @var array<string, array{read: UploadRead, hash: string}>
	 */
	private array $temporary = array();

	/**
	 * Reads by the path the temporary file is about to be moved to.
	 *
	 * @var array<string, UploadRead|null>
	 */
	private array $moving = array();

	/**
	 * Open `wp_handle_upload` calls, innermost last.
	 *
	 * @var list<array{path: string, read: UploadRead|null}>
	 */
	private array $handling = array();

	/**
	 * Uploaded files no attachment has claimed yet, by final path.
	 *
	 * @var array<string, UploadRead|null>
	 */
	private array $uploaded = array();

	/**
	 * Attachments whose file was uploaded in this request.
	 *
	 * @var array<int, true>
	 */
	private array $attachments = array();

	/**
	 * First callback of a `*_prefilter`: $read is what $path holds.
	 *
	 * @param string          $path Temporary file.
	 * @param UploadRead|null $read What was read, or null when there is nothing to keep.
	 */
	public function prefilter_starts( string $path, ?UploadRead $read ): void {
		unset( $this->temporary[ self::key( $path ) ] );
		$this->prefiltering[] = array(
			'path' => self::key( $path ),
			'read' => $read,
		);
	}

	/**
	 * Last callback of a `*_prefilter`: $path is the temporary file now, which
	 * a callback may have rewritten or swapped for another.
	 *
	 * @param string $path Temporary file.
	 */
	public function prefilter_ends( string $path ): void {
		$read = self::close( $this->prefiltering, $path );
		$hash = null === $read ? null : self::hash( $path );
		if ( null !== $read && null !== $hash ) {
			$this->temporary[ self::key( $path ) ] = array(
				'read' => $read,
				'hash' => $hash,
			);
		}
	}

	/**
	 * Core is about to move the temporary file into the uploads directory.
	 *
	 * @param string $temporary Temporary file.
	 * @param string $path      Where it goes.
	 */
	public function moves( string $temporary, string $path ): void {
		$this->moving[ self::key( $path ) ] = $this->temporary[ self::key( $temporary ) ]['read'] ?? null;
		unset( $this->temporary[ self::key( $temporary ) ] );
	}

	/**
	 * First callback of `wp_handle_upload`. A replacer may copy the temporary
	 * file itself, without core's move: the content then tells which one it is.
	 *
	 * @param string $path Uploaded file.
	 */
	public function handling_starts( string $path ): void {
		$key  = self::key( $path );
		$read = array_key_exists( $key, $this->moving ) ? $this->moving[ $key ] : $this->copied( $path );
		unset( $this->moving[ $key ] );
		$this->handling[] = array(
			'path' => $key,
			'read' => $read,
		);
	}

	/**
	 * Last callback of `wp_handle_upload`: $path is the file now.
	 *
	 * @param string $path Uploaded file, or '' when a callback refused it.
	 */
	public function handling_ends( string $path ): void {
		$read = self::close( $this->handling, $path );
		if ( '' !== $path ) {
			$this->uploaded[ self::key( $path ) ] = $read;
		}
	}

	/**
	 * Whether $path went through the upload filters in this request and no
	 * attachment has claimed it yet.
	 *
	 * @param string $path Absolute path.
	 */
	public function has( string $path ): bool {
		return array_key_exists( self::key( $path ), $this->uploaded );
	}

	/**
	 * Gives the file at $path to an attachment, and forgets it: what changes
	 * it from now on in this request is part of the same upload.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $path          Absolute path.
	 * @return UploadRead|null What was read in it at the start of the upload, if kept.
	 */
	public function claim( int $attachment_id, string $path ): ?UploadRead {
		$read = $this->uploaded[ self::key( $path ) ] ?? null;
		unset( $this->uploaded[ self::key( $path ) ] );
		$this->uploading( $attachment_id );

		return $read;
	}

	/**
	 * Records that this request is (still) uploading an attachment's file.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function uploading( int $attachment_id ): void {
		$this->attachments[ $attachment_id ] = true;
	}

	/**
	 * Whether the attachment's file is being uploaded in this request.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function is_uploading( int $attachment_id ): bool {
		return isset( $this->attachments[ $attachment_id ] );
	}

	/**
	 * The read of the temporary file whose content $path has, if any.
	 *
	 * @param string $path Uploaded file.
	 */
	private function copied( string $path ): ?UploadRead {
		$hash = array() === $this->temporary ? null : self::hash( $path );
		foreach ( $this->temporary as $key => $entry ) {
			if ( $hash === $entry['hash'] ) {
				unset( $this->temporary[ $key ] );
				return $entry['read'];
			}
		}

		return null;
	}

	/**
	 * Closes the filter call that ends with $path: the innermost one opened
	 * with that path, or the only one open when a callback changed the path.
	 * Calls left open above it died in an exception. With several open and
	 * none matching, there is no telling: all are dropped.
	 *
	 * @param list<array{path: string, read: UploadRead|null}> $open Open calls.
	 * @param string                                           $path File at the end of the call.
	 */
	private static function close( array &$open, string $path ): ?UploadRead {
		for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
			if ( self::key( $path ) === $open[ $i ]['path'] || 1 === count( $open ) ) {
				$read = $open[ $i ]['read'];
				$open = array_slice( $open, 0, $i );
				return $read;
			}
		}

		$open = array();

		return null;
	}

	/**
	 * Content hash of a local file, or null when it cannot be read.
	 *
	 * @param string $path Absolute path.
	 */
	private static function hash( string $path ): ?string {
		$hash = ! wp_is_stream( $path ) && is_file( $path ) && is_readable( $path ) ? hash_file( AnalysisCodec::HASH_ALGORITHM, $path ) : false;

		return false === $hash ? null : $hash;
	}

	/**
	 * A path as a key: plugins normalize separators differently on Windows.
	 *
	 * @param string $path Path.
	 */
	private static function key( string $path ): string {
		return wp_normalize_path( $path );
	}
}
