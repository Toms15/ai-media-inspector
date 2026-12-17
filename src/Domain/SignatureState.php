<?php
/**
 * Signature state vocabulary.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a C2PA manifest's signature was checked, and how it fared
 * (decision 11 in #1).
 */
enum SignatureState: string {

	/**
	 * The file carries no C2PA manifest.
	 */
	case Unsigned = 'unsigned';

	/**
	 * A manifest is present but no Signature verifier validated it, as
	 * always for a Remote manifest reference.
	 */
	case NotVerified = 'not_verified';

	/**
	 * Valid, from an issuer on the trust list.
	 */
	case Valid = 'valid';

	/**
	 * Valid, from an issuer that could not be verified. Not the same as
	 * invalid: C2PA still wins.
	 */
	case Untrusted = 'untrusted';

	/**
	 * The active manifest was checked and is invalid: C2PA Signals decide
	 * nothing, and the status is `review` unless a source outside C2PA gives
	 * `generated` or `edited` (ADR 0007).
	 */
	case Invalid = 'invalid';
}
