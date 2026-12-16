<?php
/**
 * Lock with expiry against two Library scans at once.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Storage;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * One options row, `<token>|<expiry>`, written only with atomic statements
 * (`INSERT IGNORE`, and `UPDATE`/`DELETE` that match the value read), so
 * two requests can never both hold it. Whoever drives a scan (a browser tab,
 * WP-CLI) holds it under its own token and refreshes it with every batch; a
 * holder that disappears (a closed page) loses it when it expires (ADR 0013).
 * The row bypasses the options API and its caches on purpose.
 */
final class ScanLock {

	public const OPTION = 'aimi_scan_lock';

	/**
	 * Builds the lock.
	 *
	 * @param Closure $clock Current Unix time.
	 *
	 * @phpstan-param Closure(): int $clock
	 */
	public function __construct( private readonly Closure $clock ) {}

	/**
	 * Takes the lock for $token, or refreshes it when $token already holds
	 * it. Fails while another token holds it and it has not expired.
	 *
	 * @param string $token Holder token.
	 * @param int    $ttl   Seconds until it expires.
	 */
	public function acquire( string $token, int $ttl ): bool {
		global $wpdb;

		$value = $token . '|' . ( ( $this->clock )() + max( 1, $ttl ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic insert; a cached read would defeat the lock.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::OPTION, $value ) );
		if ( 1 === $inserted ) {
			return true;
		}

		$current = $this->row();
		if ( null === $current ) {
			return false;
		}

		$holder = $this->holder( $current );
		if ( null !== $holder && $holder['token'] !== $token && $holder['expires'] > ( $this->clock )() ) {
			return false;
		}

		if ( $current === $value ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the value just read.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION, $current ) );

		return 1 === $updated;
	}

	/**
	 * Releases the lock if $token holds it.
	 *
	 * @param string $token Holder token.
	 */
	public function release( string $token ): void {
		global $wpdb;

		$current = $this->row();
		if ( null === $current || ( $this->holder( $current )['token'] ?? null ) !== $token ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes only the value just read.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, $current ) );
	}

	/**
	 * Releases the lock whoever holds it: a cancelled scan needs no holder.
	 */
	public function clear(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row bypasses the options API.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
	}

	/**
	 * Whether a token other than $token holds the lock and it has not expired.
	 *
	 * @param string|null $token Token of the caller, if it has one.
	 */
	public function held_by_other( ?string $token ): bool {
		$current = $this->row();
		$holder  = null === $current ? null : $this->holder( $current );

		return null !== $holder && $holder['token'] !== $token && $holder['expires'] > ( $this->clock )();
	}

	/**
	 * The stored value, read past every cache, or null when there is none.
	 */
	private function row(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cached read would defeat the lock.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Token and expiry of a stored value, or null when it is malformed
	 * (then anyone may take it over).
	 *
	 * @param string $value Stored value.
	 * @return array{token: string, expires: int}|null
	 */
	private function holder( string $value ): ?array {
		$parts = explode( '|', $value );
		if ( 2 !== count( $parts ) || '' === $parts[0] || ! ctype_digit( $parts[1] ) ) {
			return null;
		}

		return array(
			'token'   => $parts[0],
			'expires' => (int) $parts[1],
		);
	}
}
