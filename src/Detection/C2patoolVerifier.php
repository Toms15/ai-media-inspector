<?php
/**
 * The c2patool Signature verifier.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\SignatureCheck;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a C2PA signature with the official `c2patool` binary (ADR 0005,
 * ADR 0015). Every call is `c2patool <file> --settings <plugin settings>`:
 * an argument array, a cleaned environment, the plugin's own settings file
 * (no network hosts, no remote manifest fetch, no OCSP fetch, no identity
 * decoding), a time limit and an output cap. `--info`, `--tree` and
 * `--certs` are never used: they ignore `--settings`. Only the exit code
 * (zero or not) and the JSON fields are relied on, never messages. Any
 * failure gives null, so the Signature state stays `not_verified`.
 */
final class C2patoolVerifier implements SignatureVerifier {

	/**
	 * Seconds a check may run.
	 */
	public const TIMEOUT = 10.0;

	/**
	 * Bytes of JSON a check may write, like the metadata cap (ADR 0008).
	 */
	public const MAX_OUTPUT = 8 * 1024 * 1024;

	/**
	 * Seconds `--version` may run at most: it does no work, so a binary that
	 * hangs there never costs a file twice the check's time limit.
	 */
	public const VERSION_TIMEOUT = 2.0;

	/**
	 * Bytes `--version` may write.
	 */
	private const MAX_VERSION_OUTPUT = 1024;

	/**
	 * The only environment the binary gets: no `C2PATOOL_*` (settings and
	 * trust lists, possibly URLs) and no `RUST_LOG`.
	 */
	private const ENV = array(
		'PATH'   => '/usr/bin:/bin',
		'LC_ALL' => 'C',
	);

	/**
	 * The binary's name and version, once read; false when it could not be.
	 *
	 * @var string|false|null
	 */
	private string|false|null $version = null;

	/**
	 * Builds the verifier.
	 *
	 * @param string $binary     Absolute path of the executable `c2patool`.
	 * @param string $settings   Absolute path of the plugin's settings file, in a directory of its own (a trust list beside it would be loaded).
	 * @param float  $timeout    Seconds a check may run.
	 * @param int    $max_output Bytes of output a check may write.
	 */
	public function __construct(
		private readonly string $binary,
		private readonly string $settings,
		private readonly float $timeout = self::TIMEOUT,
		private readonly int $max_output = self::MAX_OUTPUT,
	) {}

	/**
	 * Whether $path names an executable file by an absolute path: the only
	 * kind of binary the verifier runs.
	 *
	 * @param string $path Configured path.
	 */
	public static function is_executable_binary( string $path ): bool {
		return self::is_absolute( $path ) && is_file( $path ) && is_executable( $path );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $file_path Absolute path of the file to check.
	 */
	public function verify( string $file_path ): ?SignatureCheck {
		try {
			// c2patool silently falls back to its defaults (network on) when the settings file is missing.
			if ( ! self::is_executable_binary( $this->binary ) || ! self::is_absolute( $this->settings ) || ! is_file( $this->settings ) ) {
				return null;
			}

			// An absolute path never starts with "-", so it is never read as an option.
			if ( ! self::is_absolute( $file_path ) || ! is_file( $file_path ) ) {
				return null;
			}

			$version = $this->version();
			if ( null === $version ) {
				return null;
			}

			$json = BoundedProcess::run( array( $this->binary, $file_path, '--settings', $this->settings ), self::ENV, $this->timeout, $this->max_output );

			return null === $json ? null : C2patoolReport::parse( $json, $version );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The binary's name and version (`c2patool --version`), read once.
	 */
	public function version(): ?string {
		if ( null === $this->version ) {
			$output        = BoundedProcess::run( array( $this->binary, '--version' ), self::ENV, min( $this->timeout, self::VERSION_TIMEOUT ), self::MAX_VERSION_OUTPUT );
			$this->version = ( null === $output ? null : C2patoolReport::version( $output ) ) ?? false;
		}

		return false === $this->version ? null : $this->version;
	}

	/**
	 * Whether $path is absolute: "/..." or a Windows drive path.
	 *
	 * @param string $path Path.
	 */
	private static function is_absolute( string $path ): bool {
		return str_starts_with( $path, '/' ) || 1 === preg_match( '#^[A-Za-z]:[\\\\/]#', $path );
	}
}
