<?php
/**
 * A WP-CLI output that records, for integration tests.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Cli\Output;

/**
 * Records what a WP-CLI command writes, so tests call the command class
 * directly, without a WP-CLI process.
 */
final class RecordingOutput implements Output {

	/**
	 * Lines written, each prefixed with its kind (`line:`, `error:`…).
	 *
	 * @var list<string>
	 */
	public array $lines = array();

	/**
	 * Table rows written.
	 *
	 * @var list<array<string, string|int>>
	 */
	public array $rows = array();

	/**
	 * Progress steps ticked.
	 *
	 * @var int
	 */
	public int $ticks = 0;

	/**
	 * Times between_batches() was called.
	 *
	 * @var int
	 */
	public int $batches = 0;

	/**
	 * Called after every batch, to act between two batches.
	 *
	 * @var \Closure|null
	 */
	public ?\Closure $on_batch = null;

	/**
	 * Exit code passed to halt(), or null when the command did not halt.
	 *
	 * @var int|null
	 */
	public ?int $code = null;

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function line( string $text ): void {
		$this->lines[] = 'line: ' . $text;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function success( string $text ): void {
		$this->lines[] = 'success: ' . $text;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function warning( string $text ): void {
		$this->lines[] = 'warning: ' . $text;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $text Text.
	 */
	public function error( string $text ): void {
		$this->lines[] = 'error: ' . $text;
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
		$this->rows = array_merge( $this->rows, $rows );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $label Label.
	 * @param int    $total Steps expected.
	 */
	public function progress_start( string $label, int $total ): void {
		$this->lines[] = 'progress: ' . $label;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $steps Steps done.
	 */
	public function progress_tick( int $steps ): void {
		$this->ticks += $steps;
	}

	/**
	 * {@inheritDoc}
	 */
	public function progress_finish(): void {}

	/**
	 * {@inheritDoc}
	 */
	public function between_batches(): void {
		++$this->batches;
		if ( null !== $this->on_batch ) {
			( $this->on_batch )();
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $code Exit code.
	 */
	public function halt( int $code ): void {
		$this->code = $code;
	}

	/**
	 * Everything written, one line each.
	 */
	public function text(): string {
		return implode( "\n", $this->lines );
	}
}
