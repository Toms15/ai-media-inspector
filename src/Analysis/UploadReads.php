<?php
/**
 * Follows the files uploaded in this request to their attachments.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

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
	 * @var array<string, array{read: UploadRead, hash: string}|null>
	 */
	private array $moving = array();

	/**
	 * Open `wp_handle_upload` calls, innermost last.
	 *
	 * @var list<array{path: string, read: UploadRead|null}>
	 */
	private array $handling = array();

	/**
	 * Uploaded files by final path, each with what was read in it, its hash
	 * when its upload ended, the attachments that have it, and the first one
	 * that claimed it: the one it was uploaded for.
	 *
	 * @var array<string, array{read: UploadRead|null, hash: string|null, claimed: array<string, true>, for?: string}>
	 */
	private array $uploaded = array();

	/**
	 * Attachments last pointed to a path.
	 *
	 * @var array<string, string>
	 */
	private array $pointed = array();

	/**
	 * Attachments whose file is being uploaded, and whether their metadata
	 * has been generated: the upload ends when it is saved.
	 *
	 * @var array<string, bool>
	 */
	private array $uploading = array();

	/**
	 * Other attachments on the file being uploaded for an attachment.
	 *
	 * @var array<string, int[]>
	 */
	private array $sharing = array();

	/**
	 * Attachments created in this request.
	 *
	 * @var array<string, true>
	 */
	private array $created = array();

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
		$read = self::close( $this->prefiltering, $path )['read'] ?? null;
		$hash = null === $read ? null : Files::fingerprint( $path )?->hash;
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
		$this->moving[ self::key( $path ) ] = $this->temporary[ self::key( $temporary ) ] ?? null;
		unset( $this->temporary[ self::key( $temporary ) ] );
	}

	/**
	 * First callback of `wp_handle_upload`. The file must be the one that was
	 * to be moved to $path: a move that failed leaves the path to another. A
	 * replacer may copy the temporary file itself, without core's move: the
	 * content then tells which one it is.
	 *
	 * @param string $path Uploaded file.
	 */
	public function handling_starts( string $path ): void {
		$key = self::key( $path );
		if ( array_key_exists( $key, $this->moving ) ) {
			$moved = $this->moving[ $key ];
			$read  = null !== $moved && Files::fingerprint( $path )?->hash === $moved['hash'] ? $moved['read'] : null;
		} else {
			$read = $this->copied( $path );
		}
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
	 * @return string|null The path it had before the other callbacks, when known.
	 */
	public function handling_ends( string $path ): ?string {
		$call = self::close( $this->handling, $path );
		if ( '' === $path ) {
			return null;
		}

		$read = $call['read'] ?? null;

		$this->uploaded[ self::key( $path ) ] = array(
			'read'    => $read,
			'hash'    => null === $read ? null : Files::fingerprint( $path )?->hash,
			'claimed' => array(),
		);

		return $call['path'] ?? null;
	}

	/**
	 * Records that an attachment points to $path. Enable Media Replace sets
	 * the path before it applies `wp_handle_upload`.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $path          Absolute path.
	 */
	public function points( int $attachment_id, string $path ): void {
		$this->pointed[ self::key( $path ) ] = self::attachment( $attachment_id );
	}

	/**
	 * Records an attachment created in this request: its file is a new
	 * upload, never a replacement.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function created( int $attachment_id ): void {
		$this->created[ self::attachment( $attachment_id ) ] = true;
	}

	/**
	 * Whether the attachment was created in this request.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function is_created( int $attachment_id ): bool {
		return isset( $this->created[ self::attachment( $attachment_id ) ] );
	}

	/**
	 * Whether the attachment was pointed to $path in this request.
	 *
	 * @param string $path Absolute path.
	 * @return int|null Its ID on the current site.
	 */
	public function pointed( string $path ): ?int {
		[ $site, $id ] = explode( ':', $this->pointed[ self::key( $path ) ] ?? '0:0' );

		return get_current_blog_id() === (int) $site ? (int) $id : null;
	}

	/**
	 * Whether $path went through the upload filters in this request and the
	 * attachment has not claimed it yet.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $path          Absolute path.
	 */
	public function has( int $attachment_id, string $path ): bool {
		$entry = $this->uploaded[ self::key( $path ) ] ?? null;

		return null !== $entry && ! isset( $entry['claimed'][ self::attachment( $attachment_id ) ] );
	}

	/**
	 * Gives the file at $path to an attachment: until its upload ends, what
	 * changes it is part of the same upload. Every attachment created on the
	 * path gets the same read. The path may have been used again for another
	 * file, so the read is dropped, as anything doubtful is, when the content
	 * is no longer what it was when its upload ended.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $path          Absolute path, which belongs to the attachment (ADR 0011).
	 * @param string $hash          Content hash of the file now.
	 * @return array{read: UploadRead|null, changed: bool} What was read in it at the start of the upload, if kept, and whether the file is, or may be, changed since.
	 */
	public function claim( int $attachment_id, string $path, string $hash ): array {
		$this->uploading( $attachment_id );
		$key  = self::key( $path );
		$read = $this->uploaded[ $key ]['read'] ?? null;
		if ( isset( $this->uploaded[ $key ] ) ) {
			$this->uploaded[ $key ]['claimed'][ self::attachment( $attachment_id ) ] = true;
			$this->uploaded[ $key ]['for'] ??= self::attachment( $attachment_id );
		}

		if ( null === $read || $hash !== $this->uploaded[ $key ]['hash'] ) {
			return array(
				'read'    => null,
				'changed' => null !== $read,
			);
		}

		return array(
			'read'    => $read,
			'changed' => $read->hash !== $hash,
		);
	}

	/**
	 * The other attachment on this site that $path was uploaded for in this
	 * request: the first to claim it.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $path          Absolute path.
	 * @return int|null Its ID, or null when there is none.
	 */
	public function uploaded_for( int $attachment_id, string $path ): ?int {
		$for = $this->uploaded[ self::key( $path ) ]['for'] ?? null;
		if ( null === $for || self::attachment( $attachment_id ) === $for ) {
			return null;
		}

		[ $site, $id ] = explode( ':', $for );

		return get_current_blog_id() === (int) $site ? (int) $id : null;
	}

	/**
	 * Records that an attachment took the file being uploaded for another
	 * one: until that upload ends, what changes the file reaches it too.
	 *
	 * @param int $owner         Attachment the file was uploaded for.
	 * @param int $attachment_id Attachment that took it.
	 */
	public function joins( int $owner, int $attachment_id ): void {
		if ( $this->is_uploading( $owner ) ) {
			$this->sharing[ self::attachment( $owner ) ][] = $attachment_id;
		}
	}

	/**
	 * Records the other attachments on the file that replaced an attachment's
	 * one: they have it too, and follow it until its upload ends.
	 *
	 * @param int    $attachment_id  Attachment whose file was replaced.
	 * @param string $path           Absolute path of the new file.
	 * @param int[]  $attachment_ids The others.
	 */
	public function shares( int $attachment_id, string $path, array $attachment_ids ): void {
		$this->sharing[ self::attachment( $attachment_id ) ] = $attachment_ids;
		foreach ( $attachment_ids as $id ) {
			if ( isset( $this->uploaded[ self::key( $path ) ] ) ) {
				$this->uploaded[ self::key( $path ) ]['claimed'][ self::attachment( $id ) ] = true;
			}
		}
	}

	/**
	 * The other attachments on the file being uploaded for this one.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int[]
	 */
	public function sharing( int $attachment_id ): array {
		return $this->sharing[ self::attachment( $attachment_id ) ] ?? array();
	}

	/**
	 * Records that an attachment's file is being uploaded.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function uploading( int $attachment_id ): void {
		$this->uploading[ self::attachment( $attachment_id ) ] = false;
	}

	/**
	 * Whether the attachment's file is still being uploaded.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function is_uploading( int $attachment_id ): bool {
		return isset( $this->uploading[ self::attachment( $attachment_id ) ] );
	}

	/**
	 * Records that the metadata of an attachment being uploaded is generated:
	 * saving it is the last step.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function metadata_generated( int $attachment_id ): void {
		if ( $this->is_uploading( $attachment_id ) ) {
			$this->uploading[ self::attachment( $attachment_id ) ] = true;
		}
	}

	/**
	 * Whether only saving the generated metadata is left.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function is_last_step( int $attachment_id ): bool {
		return $this->uploading[ self::attachment( $attachment_id ) ] ?? false;
	}

	/**
	 * Ends the upload: a later change in this process is a change of its own.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function ended( int $attachment_id ): void {
		unset( $this->uploading[ self::attachment( $attachment_id ) ], $this->sharing[ self::attachment( $attachment_id ) ] );
	}

	/**
	 * The read of the temporary file whose content $path has, if any.
	 *
	 * @param string $path Uploaded file.
	 */
	private function copied( string $path ): ?UploadRead {
		$hash = array() === $this->temporary ? null : Files::fingerprint( $path )?->hash;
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
	 * @return array{path: string, read: UploadRead|null}|null
	 */
	private static function close( array &$open, string $path ): ?array {
		for ( $i = count( $open ) - 1; $i >= 0; $i-- ) {
			if ( self::key( $path ) === $open[ $i ]['path'] || 1 === count( $open ) ) {
				$call = $open[ $i ];
				$open = array_slice( $open, 0, $i );
				return $call;
			}
		}

		$open = array();

		return null;
	}

	/**
	 * An attachment as a key: IDs repeat across the sites of a network.
	 *
	 * @param int $attachment_id Attachment ID on the current site.
	 */
	private static function attachment( int $attachment_id ): string {
		return get_current_blog_id() . ':' . $attachment_id;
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
