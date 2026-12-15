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
	 * A manifest is present but `c2patool` did not validate it.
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
	 * Checked and invalid: C2PA does not win and the status is `review`.
	 */
	case Invalid = 'invalid';
}
