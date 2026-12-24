<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\C2patoolReport;
use AiMediaInspector\Detection\C2patoolVerifier;
use AiMediaInspector\Domain\SignatureState;
use PHPUnit\Framework\TestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test scaffolding outside WordPress: temporary files and a fake executable.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Starts the fake executable once, untimed.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Sets variables the verifier must not pass on.

/**
 * The c2patool Signature verifier against a fake executable (ADR 0015): the
 * state is judged on the active manifest alone, any failure leaves it
 * unverified, and the binary gets separate arguments, the plugin's settings
 * file and a cleaned environment.
 */
final class C2patoolVerifierTest extends TestCase {

	/**
	 * Directory of the fake binary and its files, shared by the class: the
	 * binary is written and started once before any timed call, and each test
	 * sets what it prints.
	 *
	 * @var string
	 */
	private static string $shared = '';

	/**
	 * Directory of the fake binary, for the current test.
	 *
	 * @var string
	 */
	private string $dir;

	public static function setUpBeforeClass(): void {
		self::$shared = sys_get_temp_dir() . '/aimi-c2patool-' . bin2hex( random_bytes( 6 ) );
		mkdir( self::$shared );
		$binary = self::$shared . '/c2patool';
		file_put_contents( $binary, "#!/bin/sh\nif [ \"\$1\" = \"--version\" ]; then cat \"" . self::$shared . "/version\"; exit 0; fi\n. \"" . self::$shared . "/body.sh\"\n" );
		chmod( $binary, 0755 );

		// macOS checks a new executable the first time it starts, which under load outlasts the verifier's time limit: pay for it here, untimed.
		file_put_contents( self::$shared . '/version', "warm-up\n" );
		$pipes   = array();
		$process = proc_open( array( $binary, '--version' ), array( 1 => array( 'file', '/dev/null', 'w' ) ), $pipes );
		self::assertIsResource( $process );
		self::assertSame( 0, proc_close( $process ), 'The fake c2patool starts.' );
	}

	public static function tearDownAfterClass(): void {
		foreach ( (array) glob( self::$shared . '/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( self::$shared );
	}

	protected function setUp(): void {
		$this->dir = self::$shared;
		file_put_contents( $this->dir . '/image.jpg', 'bytes' );
		file_put_contents( $this->dir . '/settings.json', '{}' );
	}

	protected function tearDown(): void {
		putenv( 'RUST_LOG' );
		putenv( 'C2PATOOL_TRUST_ANCHORS' );
	}

	/**
	 * Reports c2patool may print, with the state, ingredient failure and
	 * failure codes they must give.
	 *
	 * @return array<string, array{array<string, mixed>, SignatureState, bool, list<string>}>
	 */
	public static function reports(): array {
		$signed = array(
			array( 'code' => 'claimSignature.validated' ),
			array( 'code' => 'claimSignature.insideValidity' ),
		);

		return array(
			'valid'                   => array( self::report( array_merge( $signed, array( array( 'code' => 'signingCredential.trusted' ) ) ), array(), 'Trusted' ), SignatureState::Valid, false, array() ),
			'untrusted'               => array( self::report( $signed, array( 'signingCredential.untrusted' ), 'Valid' ), SignatureState::Untrusted, false, array( 'signingCredential.untrusted' ) ),
			'invalid'                 => array( self::report( $signed, array( 'assertion.dataHash.mismatch' ), 'Invalid' ), SignatureState::Invalid, false, array( 'assertion.dataHash.mismatch' ) ),
			'ingredient-only failure' => array( self::report( $signed, array( 'signingCredential.untrusted' ), 'Invalid', array( 'claimSignature.mismatch' ) ), SignatureState::Untrusted, true, array( 'signingCredential.untrusted', 'claimSignature.mismatch' ) ),
		);
	}

	/**
	 * The state comes from `activeManifest`, never from `validation_state`.
	 *
	 * @dataProvider reports
	 *
	 * @param array<string, mixed> $report     Report printed by the fake.
	 * @param SignatureState       $state      Expected Signature state.
	 * @param bool                 $ingredient Expected ingredient failure.
	 * @param string[]             $failures   Expected failure codes.
	 */
	public function test_the_state_is_judged_on_the_active_manifest( array $report, SignatureState $state, bool $ingredient, array $failures ): void {
		file_put_contents( $this->dir . '/report.json', (string) json_encode( $report ) );
		$check = $this->verifier( 'cat "' . $this->dir . '/report.json"' )->verify( $this->dir . '/image.jpg' );

		$this->assertNotNull( $check );
		$this->assertSame( $state, $check->state );
		$this->assertSame( $ingredient, $check->ingredient_failure );
		$this->assertSame( $failures, $check->failures );
		$this->assertSame( 'c2patool 0.29.1', $check->verifier_version );
	}

	/**
	 * Fake bodies that must leave the signature not verified.
	 *
	 * @return array<string, array{0: string, 1?: string, 2?: float}>
	 */
	public static function failures(): array {
		$report = (string) json_encode( self::report( array(), array(), 'Valid' ) );

		return array(
			'timeout'                => array( 'echo $$ > "$(dirname "$0")/pid"; exec sleep 30', 'c2patool 0.29.1', 1.0 ),
			'oversized output'       => array( 'head -c 5000 /dev/zero' ),
			'malformed JSON'         => array( "echo '{\"validation_results\":'" ),
			'no expected fields'     => array( "echo '{\"validation_state\":\"Trusted\"}'" ),
			'non-zero exit'          => array( "echo '" . $report . "'; exit 1" ),
			'version not recognised' => array( "echo '" . $report . "'", 'not a version' ),
		);
	}

	/**
	 * Timeout, cap, bad output or a non-zero exit give null (not_verified).
	 *
	 * @dataProvider failures
	 *
	 * @param string $body    Shell body of the fake's check.
	 * @param string $version What the fake prints for --version.
	 * @param float  $timeout Seconds the fake may run.
	 */
	public function test_any_failure_leaves_the_signature_not_verified( string $body, string $version = 'c2patool 0.29.1', float $timeout = 2.0 ): void {
		@unlink( $this->dir . '/pid' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Absent unless a previous case wrote it.

		$this->assertNull( $this->verifier( $body, $version, timeout: $timeout )->verify( $this->dir . '/image.jpg' ) );

		// A binary still running at the time limit is killed, not left behind.
		if ( is_file( $this->dir . '/pid' ) ) {
			$this->assertFalse( self::alive( (int) file_get_contents( $this->dir . '/pid' ) ), 'The hanging binary was killed.' );
		}
	}

	public function test_a_report_past_its_limits_or_with_an_unreadable_failure_is_unusable(): void {
		$signed = array(
			'success' => array( array( 'code' => 'claimSignature.validated' ), array( 'code' => 'claimSignature.insideValidity' ) ),
			'failure' => array(),
		);
		$report = static fn( array $active, array $deltas = array() ): string => (string) json_encode(
			array(
				'validation_results' => array(
					'activeManifest'   => $active,
					'ingredientDeltas' => $deltas,
				),
			)
		);
		$delta  = array( 'validationDeltas' => array( 'failure' => array() ) );

		$this->assertNotNull( C2patoolReport::parse( $report( $signed, array( $delta ) ) ) );
		$this->assertNull( C2patoolReport::parse( $report( array_merge( $signed, array( 'failure' => array_fill( 0, 257, array( 'code' => 'signingCredential.untrusted' ) ) ) ) ) ), 'Too many failures.' );
		$this->assertNull( C2patoolReport::parse( $report( array_merge( $signed, array( 'failure' => array( array( 'explanation' => 'no code' ) ) ) ) ) ), 'A failure without a code.' );
		$this->assertNull( C2patoolReport::parse( $report( $signed, array_fill( 0, 257, $delta ) ) ), 'Too many ingredients.' );
	}

	/**
	 * Reports around the item cap (#184): the JSON, and the state it gives,
	 * or null when it is refused.
	 *
	 * @return array<string, array{string, SignatureState|null}>
	 */
	public static function sizes(): array {
		// 7 items around the list, and one per number in it.
		$padded = static fn( int $items ): string => '{"validation_results":{"activeManifest":{"success":[],"failure":[]}},"manifests":[' . implode( ',', array_fill( 0, $items - 7, '0' ) ) . ']}';

		$signed            = array( array( 'code' => 'claimSignature.validated' ), array( 'code' => 'claimSignature.insideValidity' ) );
		$real              = self::report( $signed, array( 'signingCredential.untrusted' ), 'Valid' );
		$manifest          = array(
			'claim_generator_info' => array( array( 'name' => 'Example [generator], {test}' ) ),
			'format'               => 'image/jpeg',
			'thumbnail'            => array(
				'format'     => 'image/jpeg',
				'identifier' => 'self#jumbf=/c2pa/urn:c2pa:active/c2pa.assertions/c2pa.thumbnail.claim',
			),
			'ingredients'          => array( array( 'relationship' => 'parentOf' ) ),
			'assertions'           => array(
				array(
					'label' => 'c2pa.actions.v2',
					'data'  => array( 'actions' => array( array( 'action' => 'c2pa.created' ), array( 'action' => 'c2pa.resized' ) ) ),
				),
			),
			'signature_info'       => array( 'alg' => 'Es256' ),
		);
		$real['manifests'] = array_fill_keys( array( 'urn:c2pa:active', 'urn:c2pa:one', 'urn:c2pa:two' ), $manifest );

		return array(
			'at the item cap'        => array( $padded( 262144 ), SignatureState::Invalid ),
			'one item over'          => array( $padded( 262145 ), null ),
			'shaped like a real one' => array( (string) json_encode( $real, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), SignatureState::Untrusted ),
		);
	}

	/**
	 * A report over the item cap is refused before it is decoded.
	 *
	 * @dataProvider sizes
	 *
	 * @param string              $json  Report.
	 * @param SignatureState|null $state Expected state, or null for an unusable report.
	 */
	public function test_a_report_is_read_up_to_the_item_cap( string $json, ?SignatureState $state ): void {
		$this->assertSame( $state, C2patoolReport::parse( $json )?->state );
	}

	/**
	 * Whether a process still exists.
	 *
	 * @param int $pid Process ID.
	 */
	private static function alive( int $pid ): bool {
		if ( function_exists( 'posix_kill' ) ) {
			return posix_kill( $pid, 0 );
		}

		return is_dir( '/proc/' . $pid );
	}

	public function test_a_missing_binary_settings_or_relative_path_is_never_run(): void {
		$image = $this->dir . '/image.jpg';

		$this->assertNull( ( new C2patoolVerifier( $this->dir . '/missing', $this->dir . '/settings.json' ) )->verify( $image ) );
		$this->assertNull( $this->verifier( 'exit 0', settings: $this->dir . '/missing.json' )->verify( $image ) );
		$this->assertNull( $this->verifier( 'exit 0' )->verify( 'image.jpg' ) );
		$this->assertFalse( C2patoolVerifier::is_executable_binary( $this->dir . '/settings.json' ) );
	}

	public function test_the_binary_gets_separate_arguments_the_settings_file_and_a_clean_environment(): void {
		putenv( 'RUST_LOG=debug' );
		putenv( 'C2PATOOL_TRUST_ANCHORS=https://example.com/anchors.pem' );
		file_put_contents( $this->dir . '/report.json', (string) json_encode( self::report( array(), array(), 'Invalid' ) ) );
		$image = $this->dir . '/name with "quotes" $(id).jpg';
		file_put_contents( $image, 'bytes' );

		$body = 'for a in "$@"; do printf "%s\n" "$a"; done > "' . $this->dir . '/args"; env > "' . $this->dir . '/env"; cat "' . $this->dir . '/report.json"';
		$this->assertNotNull( $this->verifier( $body )->verify( $image ) );

		$this->assertSame( array( $image, '--settings', $this->dir . '/settings.json' ), file( $this->dir . '/args', FILE_IGNORE_NEW_LINES ) );
		$env = (string) file_get_contents( $this->dir . '/env' );
		$this->assertStringNotContainsString( 'RUST_LOG', $env );
		$this->assertStringNotContainsString( 'C2PATOOL_', $env );
	}

	/**
	 * A verifier running a fake c2patool: `--version` prints $version, any
	 * other call runs $body. A small output cap keeps the test fast; only the
	 * timeout case runs into its (short) time limit.
	 *
	 * @param string      $body     Shell body of a check.
	 * @param string      $version  What `--version` prints.
	 * @param string|null $settings Settings file; the test's own by default.
	 * @param float       $timeout  Seconds a call may run.
	 */
	private function verifier( string $body, string $version = 'c2patool 0.29.1', ?string $settings = null, float $timeout = 2.0 ): C2patoolVerifier {
		file_put_contents( $this->dir . '/version', $version . "\n" );
		file_put_contents( $this->dir . '/body.sh', $body . "\n" );

		return new C2patoolVerifier( $this->dir . '/c2patool', $settings ?? $this->dir . '/settings.json', $timeout, 1024 );
	}

	/**
	 * A c2patool report.
	 *
	 * @param list<array{code: string}> $success     Active manifest success codes.
	 * @param string[]                  $failure     Active manifest failure codes.
	 * @param string                    $state       `validation_state`, which must not decide.
	 * @param string[]                  $ingredients Failure codes of one ingredient delta.
	 * @return array<string, mixed>
	 */
	private static function report( array $success, array $failure, string $state, array $ingredients = array() ): array {
		$codes   = static fn( array $names ): array => array_map( static fn( string $code ): array => array( 'code' => $code ), $names );
		$results = array(
			'activeManifest' => array(
				'success'       => $success,
				'informational' => array( array( 'code' => 'signingCredential.ocsp.skipped' ) ),
				'failure'       => $codes( $failure ),
			),
			'specVersion'    => '2.3.0',
		);

		if ( array() !== $ingredients ) {
			$results['ingredientDeltas'] = array(
				array(
					'ingredientAssertionURI' => 'self#jumbf=c2pa/urn:c2pa:active/c2pa.assertions/c2pa.ingredient.v3',
					'validationDeltas'       => array(
						'success'       => array(),
						'informational' => array(),
						'failure'       => $codes( $ingredients ),
					),
				),
			);
		}

		return array(
			'active_manifest'    => 'urn:c2pa:active',
			'manifests'          => array(),
			'validation_results' => $results,
			'validation_state'   => $state,
		);
	}
}
