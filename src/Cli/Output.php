<?php
/**
 * Where a WP-CLI command writes.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Cli;

defined( 'ABSPATH' ) || exit;

/**
 * The terminal as the commands see it. WpCliOutput writes through WP-CLI;
 * the integration tests record instead, so they call the command class
 * directly without a WP-CLI process.
 */
interface Output {

	/**
	 * A plain line.
	 *
	 * @param string $text Text.
	 */
	public function line( string $text ): void;

	/**
	 * A success line.
	 *
	 * @param string $text Text.
	 */
	public function success( string $text ): void;

	/**
	 * A warning line.
	 *
	 * @param string $text Text.
	 */
	public function warning( string $text ): void;

	/**
	 * An error line. It does not end the command: halt() does.
	 *
	 * @param string $text Text.
	 */
	public function error( string $text ): void;

	/**
	 * A table.
	 *
	 * @param list<array<string, string|int>> $rows   Rows keyed by field.
	 * @param string[]                        $fields Columns, in order.
	 *
	 * @phpstan-param list<string> $fields
	 */
	public function table( array $rows, array $fields ): void;

	/**
	 * Starts a progress bar.
	 *
	 * @param string $label Label.
	 * @param int    $total Steps expected.
	 */
	public function progress_start( string $label, int $total ): void;

	/**
	 * Advances the progress bar.
	 *
	 * @param int $steps Steps done since the last tick.
	 */
	public function progress_tick( int $steps ): void;

	/**
	 * Ends the progress bar.
	 */
	public function progress_finish(): void;

	/**
	 * Called after every batch of a run: under WP-CLI one process analyses
	 * the whole library, so the in-memory caches are emptied here before
	 * they exhaust the memory limit (ADR 0013).
	 */
	public function between_batches(): void;

	/**
	 * Ends the command with a non-zero exit code.
	 *
	 * @param int $code Exit code.
	 */
	public function halt( int $code ): void;
}
