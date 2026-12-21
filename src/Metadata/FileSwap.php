<?php
/**
 * Puts prepared files in place, all or none.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * The commit of Marker writing (ADR 0018): every new file is complete
 * before any is moved, then each is renamed over its target, keeping the
 * old one under a hidden name until all are in place. A failure, or a fatal
 * error of PHP meanwhile, puts every old file back; afterwards the old ones
 * are deleted. Nothing stays behind: no permanent backup, no orphan.
 */
final class FileSwap {

	// phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename -- Renames within one directory are atomic; WP_Filesystem may ask for credentials.
	// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- Our own temporary and old files; the unit suite has no WordPress.

	/**
	 * Replaced targets and their old files while a commit runs.
	 *
	 * @var array<string, string|null>
	 */
	private array $moved = array();

	/**
	 * New files not yet in place.
	 *
	 * @var array<string, string>
	 */
	private array $pending = array();

	/**
	 * Renames each new file over its target, all or none.
	 *
	 * @param array<string, string> $files Target path => new file in the same directory.
	 *
	 * @throws WriteRefused When a rename fails; every target is then as it was and every new file is gone.
	 */
	public function commit( array $files ): void {
		$this->pending = $files;
		$this->moved   = array();
		register_shutdown_function( array( $this, 'rollback' ) );

		try {
			foreach ( $files as $target => $file ) {
				$old = null;
				if ( file_exists( $target ) ) {
					$old = dirname( $target ) . '/.' . basename( $target ) . '.aimi-old-' . bin2hex( random_bytes( 4 ) );
					if ( ! rename( $target, $old ) ) {
						throw new WriteRefused( Refusal::Io );
					}
				}
				$this->moved[ $target ] = $old;
				if ( ! is_file( $file ) || ! rename( $file, $target ) ) {
					throw new WriteRefused( Refusal::Io );
				}
				unset( $this->pending[ $target ] );
			}
		} catch ( WriteRefused $error ) {
			$this->rollback();
			throw $error; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed.
		}

		foreach ( $this->moved as $old ) {
			if ( null !== $old && is_file( $old ) ) {
				unlink( $old );
			}
		}
		$this->moved = array();
	}

	/**
	 * Puts every old file back and deletes every new one not in place. Does
	 * nothing once a commit has ended; public for the shutdown handler.
	 */
	public function rollback(): void {
		foreach ( $this->moved as $target => $old ) {
			if ( null === $old ) {
				if ( is_file( $target ) ) {
					unlink( $target );
				}
				continue;
			}
			if ( is_file( $old ) ) {
				rename( $old, $target );
			}
		}
		foreach ( $this->pending as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->moved   = array();
		$this->pending = array();
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions.rename_rename
	// phpcs:enable WordPress.WP.AlternativeFunctions.unlink_unlink
}
