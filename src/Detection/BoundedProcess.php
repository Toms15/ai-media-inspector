<?php
/**
 * Runs an external program with a time limit and an output cap.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

defined( 'ABSPATH' ) || exit;

/**
 * Starts a program from an argument array (no shell), with the environment
 * it is given and nothing else, no input, and its errors discarded. It is
 * killed when it outlives its time limit or writes more than its output cap.
 * Only a program that exits with 0 in time gives its standard output.
 */
final class BoundedProcess {

	/**
	 * Bytes read from the program's output at a time.
	 */
	private const CHUNK = 65536;

	/**
	 * Microseconds between two checks of whether the program has exited
	 * after closing its output.
	 */
	private const EXIT_POLL = 5000;

	/**
	 * Runs $command and returns its standard output, or null when it could
	 * not start, ran past $timeout seconds, wrote more than $max_output
	 * bytes, or exited with anything but 0.
	 *
	 * @param string[]              $command    Program path, then its arguments, each passed as is.
	 * @param array<string, string> $env        The whole environment of the program.
	 * @param float                 $timeout    Seconds the program may run.
	 * @param int                   $max_output Bytes of output it may write.
	 *
	 * @phpstan-param list<string> $command
	 */
	public static function run( array $command, array $env, float $timeout, int $max_output ): ?string {
		if ( array() === $command || ! function_exists( 'proc_open' ) ) {
			return null;
		}

		$null  = '\\' === DIRECTORY_SEPARATOR ? 'NUL' : '/dev/null';
		$spec  = array(
			0 => array( 'file', $null, 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'file', $null, 'w' ),
		);
		$pipes = array();

		// The array form runs the program itself, without a shell; nothing is concatenated into a command line.
		$process = @proc_open( $command, $spec, $pipes, null, $env, array( 'bypass_shell' => true ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open, Generic.PHP.ForbiddenFunctions.Found -- The c2patool Signature verifier (ADR 0005, ADR 0015): argument array, cleaned environment, time limit and output cap; a failure to start only leaves the signature not verified.
		if ( ! is_resource( $process ) ) {
			return null;
		}

		$deadline = microtime( true ) + $timeout;
		$output   = self::read( $pipes[1], $deadline, $max_output );
		if ( null === $output ) {
			self::kill( $process, $pipes );

			return null;
		}

		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A process pipe, not a file.
		$code = self::exit_code( $process, $deadline );
		if ( null === $code ) {
			self::kill( $process, array() );

			return null;
		}

		proc_close( $process );

		return 0 === $code ? $output : null;
	}

	/**
	 * Everything the program writes until it closes its output, or null past
	 * the deadline or the cap, or when reading fails.
	 *
	 * @param resource $pipe       The program's standard output.
	 * @param float    $deadline   Time limit, as microtime( true ).
	 * @param int      $max_output Bytes it may write.
	 */
	private static function read( $pipe, float $deadline, int $max_output ): ?string {
		stream_set_blocking( $pipe, false );
		$output = '';

		while ( true ) {
			$left = $deadline - microtime( true );
			if ( $left <= 0 ) {
				return null;
			}

			$read   = array( $pipe );
			$write  = null;
			$except = null;
			$ready  = @stream_select( $read, $write, $except, (int) $left, (int) ( ( $left - floor( $left ) ) * 1000000 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An interrupted select is handled as a failure below.
			if ( false === $ready ) {
				return null;
			}

			if ( 0 === $ready ) {
				continue;
			}

			$chunk = fread( $pipe, self::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- A process pipe, not a file.
			if ( false === $chunk ) {
				return null;
			}

			if ( '' === $chunk ) {
				if ( feof( $pipe ) ) {
					return $output;
				}
				continue;
			}

			$output .= $chunk;
			if ( strlen( $output ) > $max_output ) {
				return null;
			}
		}
	}

	/**
	 * The program's exit code once it has exited, or null when it is still
	 * running at the deadline or was ended by a signal.
	 *
	 * @param resource $process  The program.
	 * @param float    $deadline Time limit, as microtime( true ).
	 */
	private static function exit_code( $process, float $deadline ): ?int {
		while ( true ) {
			$status = proc_get_status( $process );
			if ( ! $status['running'] ) {
				return $status['signaled'] || $status['exitcode'] < 0 ? null : $status['exitcode'];
			}

			if ( microtime( true ) >= $deadline ) {
				return null;
			}

			usleep( self::EXIT_POLL );
		}
	}

	/**
	 * Kills the program and releases it.
	 *
	 * @param resource                   $process The program.
	 * @param array<int, resource|mixed> $pipes   Pipes still open.
	 */
	private static function kill( $process, array $pipes ): void {
		proc_terminate( $process, 9 );
		foreach ( $pipes as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A process pipe, not a file.
			}
		}
		proc_close( $process );
	}
}
