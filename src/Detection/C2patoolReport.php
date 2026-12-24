<?php
/**
 * Reads the signature result out of c2patool's JSON report.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\SignatureCheck;
use AiMediaInspector\Domain\SignatureState;

defined( 'ABSPATH' ) || exit;

/**
 * Judges the Signature state on `validation_results.activeManifest` alone
 * (ADR 0015), never on `validation_state`, which an ingredient alone can make
 * `Invalid`, and never on messages, which are no contract:
 *
 * - `invalid` unless the success codes hold `claimSignature.validated` and
 *   `claimSignature.insideValidity`, or when a failure is not tolerated;
 * - `valid` with `signingCredential.trusted` and no failure at all;
 * - `untrusted` otherwise: valid, with only tolerated failures (an untrusted
 *   credential, CAWG identity codes) or no trusted credential.
 *
 * A non-tolerated failure in `ingredientDeltas` beside an active manifest
 * that validates is an ingredient failure. The report is untrusted input:
 * anything without the expected fields gives null (`not_verified`).
 */
final class C2patoolReport {

	/**
	 * Deepest JSON nesting accepted; a deeper report is refused.
	 */
	public const MAX_DEPTH = 128;

	/**
	 * Most items in a report, counted by JsonItems before json_decode(): a
	 * larger report is refused, since a list takes two bytes in it and about
	 * 200 in PHP, and a map about 376. A report at the cap still peaks at
	 * about 42 MiB; the largest real one measured has 2,027 items (ADR 0015).
	 */
	public const MAX_ITEMS = 65536;

	/**
	 * Status entries per list at most; a longer list makes the report
	 * unusable, since a failure past the limit could change the state.
	 */
	private const MAX_ENTRIES = 256;

	/**
	 * Ingredient deltas at most; more make the report unusable.
	 */
	private const MAX_INGREDIENTS = 256;

	/**
	 * Success codes a valid active manifest must have.
	 */
	private const REQUIRED = array( 'claimSignature.validated', 'claimSignature.insideValidity' );

	/**
	 * The success code of a credential on the trust list.
	 */
	private const TRUSTED = 'signingCredential.trusted';

	/**
	 * The failure of a credential that is not on any trust list.
	 */
	private const UNTRUSTED = 'signingCredential.untrusted';

	/**
	 * What the report says about the signature, or null when it is not a
	 * report with `validation_results.activeManifest`.
	 *
	 * @param string      $json             Standard output of `c2patool <file>`.
	 * @param string|null $verifier_version Name and version of the binary.
	 */
	public static function parse( string $json, ?string $verifier_version = null ): ?SignatureCheck {
		if ( JsonItems::exceed( $json, self::MAX_ITEMS ) ) {
			return null;
		}

		$report = json_decode( $json, true, self::MAX_DEPTH );
		if ( ! is_array( $report ) || ! is_array( $report['validation_results'] ?? null ) ) {
			return null;
		}

		$results = $report['validation_results'];
		$active  = $results['activeManifest'] ?? null;
		if ( ! is_array( $active ) ) {
			return null;
		}

		$success = self::codes( $active, 'success' );
		$failure = self::codes( $active, 'failure' );
		if ( null === $success || null === $failure ) {
			return null;
		}

		$intact = array() === array_diff( self::REQUIRED, $success );
		$broken = array_values( array_filter( $failure, static fn( string $code ): bool => ! self::tolerated( $code ) ) );

		$state = match ( true ) {
			! $intact || array() !== $broken                          => SignatureState::Invalid,
			in_array( self::TRUSTED, $success, true ) && array() === $failure => SignatureState::Valid,
			default                                                   => SignatureState::Untrusted,
		};

		$ingredients = self::ingredient_failures( $results['ingredientDeltas'] ?? null );
		if ( null === $ingredients ) {
			return null;
		}

		$failing = SignatureState::Invalid !== $state && array() !== $ingredients;

		return new SignatureCheck( $state, $failing, array_merge( $failure, $ingredients ), $verifier_version );
	}

	/**
	 * The name and version from `c2patool --version` ("c2patool 0.29.1"),
	 * or null when the output is not one line of a name and a version.
	 *
	 * @param string $output Standard output of `c2patool --version`.
	 */
	public static function version( string $output ): ?string {
		$line = trim( $output );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,32} v?[0-9]+(\.[0-9A-Za-z+-]+){0,4}$/D', $line ) ) {
			return null;
		}

		return $line;
	}

	/**
	 * The non-tolerated failure codes of the ingredient deltas; an empty
	 * list when there are none, null when the deltas are not a list.
	 *
	 * @param mixed $deltas `validation_results.ingredientDeltas`.
	 * @return list<string>|null
	 */
	private static function ingredient_failures( mixed $deltas ): ?array {
		if ( null === $deltas ) {
			return array();
		}

		if ( ! is_array( $deltas ) || ! array_is_list( $deltas ) || count( $deltas ) > self::MAX_INGREDIENTS ) {
			return null;
		}

		$failing = array();
		foreach ( $deltas as $delta ) {
			$codes = is_array( $delta ) && is_array( $delta['validationDeltas'] ?? null ) ? self::codes( $delta['validationDeltas'], 'failure' ) : null;
			if ( null === $codes ) {
				return null;
			}

			foreach ( $codes as $code ) {
				if ( ! self::tolerated( $code ) ) {
					$failing[] = $code;
				}
			}
		}

		return $failing;
	}

	/**
	 * The codes of a status list such as `success` or `failure`: an absent
	 * list is empty. Null when the list is not a list or is longer than
	 * MAX_ENTRIES, or when a `failure` entry has no string `code`: a failure
	 * that cannot be read must not let the manifest pass. A `success` entry
	 * without one is skipped, which can only make the state worse.
	 *
	 * @param array<mixed> $statuses Status lists by kind.
	 * @param string       $kind     Which list.
	 * @return list<string>|null
	 */
	private static function codes( array $statuses, string $kind ): ?array {
		$list = $statuses[ $kind ] ?? array();
		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > self::MAX_ENTRIES ) {
			return null;
		}

		$codes = array();
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['code'] ?? null ) ) {
				$codes[] = $entry['code'];
			} elseif ( 'failure' === $kind ) {
				return null;
			}
		}

		return $codes;
	}

	/**
	 * Whether a failure still lets a manifest count as valid: an untrusted
	 * credential, or a CAWG identity code (identity is not decoded here).
	 *
	 * @param string $code Failure code.
	 */
	private static function tolerated( string $code ): bool {
		return self::UNTRUSTED === $code || str_starts_with( $code, 'cawg.x509.' ) || str_starts_with( $code, 'cawg.identity.' );
	}
}
