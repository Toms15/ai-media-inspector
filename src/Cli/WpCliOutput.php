<?php
/**
 * Output through WP-CLI.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Cli;

use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Writes through WP-CLI. Built only when WP-CLI runs the plugin
 * (`Plugin::init()` checks `WP_CLI`), so nothing else loads WP-CLI code.
 */
final class WpCliOutput implements Output {

	/**
	 * The progress bar under way, if any: a `cli\progress\Bar`, or WP-CLI's
	 * no-op stand-in when output is quiet. php-cli-tools has no stubs here.
	 *
	 * @var object|null
	 */
	private ?object $bar = null;

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function line( string $text ): void {
		WP_CLI::line( $text );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function success( string $text ): void {
		WP_CLI::success( $text );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function warning( string $text ): void {
		WP_CLI::warning( $text );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function error( string $text ): void {
		WP_CLI::error( $text, false );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param list<array<string, string|int>> $rows   Rows keyed by field.
	 * @param string[]                        $fields Columns, in order.
	 *
	 * @phpstan-param list<string> $fields
	 */
	public function table( array $rows, array $fields ): void {
		Utils\format_items( 'table', $rows, $fields );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $label Label.
	 * @param int    $total Steps expected.
	 */
	public function progress_start( string $label, int $total ): void {
		$this->bar = Utils\make_progress_bar( $label, max( 1, $total ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $steps Steps done since the last tick.
	 */
	public function progress_tick( int $steps ): void {
		$tick = array( $this->bar, 'tick' );
		if ( $steps > 0 && is_callable( $tick ) ) {
			$tick( $steps );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function progress_finish(): void {
		$finish    = array( $this->bar, 'finish' );
		$this->bar = null;
		if ( is_callable( $finish ) ) {
			$finish();
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * Empties the object cache and `$wpdb`'s query log, as WP-CLI's own long
	 * commands do. The lock and the job store read past the cache, so the
	 * scan loses nothing.
	 */
	public function between_batches(): void {
		Utils\wp_clear_object_cache();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $code Exit code.
	 */
	public function halt( int $code ): void {
		WP_CLI::halt( $code );
	}
}
