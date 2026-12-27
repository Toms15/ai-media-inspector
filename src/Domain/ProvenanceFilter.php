<?php
/**
 * Provenance filter vocabulary.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What images can be counted and filtered by beside their status: the four
 * Provenance combinations, then two entries that are not combinations
 * (ADR 0017). Each says which metadata is there, never that it declares AI.
 */
enum ProvenanceFilter: string {

	case IptcAndC2pa = 'iptc_c2pa';
	case IptcOnly    = 'iptc';
	case C2paOnly    = 'c2pa';

	/**
	 * The file was fully read and carries neither standard. An image never
	 * analysed, or whose Analysis cannot tell, is not one: not read in full, or
	 * with a Digital Source Type, or an XMP packet, skipped as unreadable.
	 */
	case Neither = 'neither';

	/**
	 * A subset of the two combinations with C2PA: only a Remote manifest
	 * reference, no manifest embedded.
	 */
	case C2paOnline = 'c2pa_online';

	/**
	 * Earlier-rules analyses, which are in no combination.
	 */
	case EarlierRules = 'earlier_rules';

	/**
	 * The four Provenance combinations: no image is in two of them.
	 */
	public const COMBINATIONS = array( self::IptcAndC2pa, self::IptcOnly, self::C2paOnly, self::Neither );
}
