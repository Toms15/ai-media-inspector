<?php
/**
 * Watermarks declared in a C2PA manifest.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Detection;

use Imprinta\Domain\BoundedText;

defined( 'ABSPATH' ) || exit;

/**
 * Tells from the actions and soft bindings of one C2PA manifest which
 * watermarks it declares (docs/research/c2pa-declared-watermark.md).
 *
 * An action can say that an invisible watermark was inserted, and a soft
 * binding names an algorithm without saying whether it is a watermark or a
 * fingerprint: only the C2PA list of algorithms does. So a listed watermark
 * counts on its own, a listed fingerprint never does, and an algorithm not
 * listed here gives its name only to an inserted watermark that no other
 * soft binding can describe. The pixels are never read.
 */
final class DeclaredWatermarks {

	/**
	 * Longest algorithm name kept, in bytes; the longest listed one has 42.
	 */
	public const MAX_NAME_LENGTH = 100;

	/**
	 * Actions whose watermark a soft binding of the manifest describes: the
	 * deprecated one of C2PA 2.0 and its replacement of 2.3.
	 */
	private const BOUND_ACTIONS = array( 'c2pa.watermarked', 'c2pa.watermarked.bound' );

	/**
	 * Action that inserts a watermark no soft binding describes (C2PA 2.3).
	 */
	private const UNBOUND_ACTION = 'c2pa.watermarked.unbound';

	/**
	 * Algorithms for images of type `watermark` in the C2PA soft binding
	 * algorithm list (https://sbal.c2pa.org, 2026-12-14), by the Coalition for
	 * Content Provenance and Authenticity (CC BY 4.0, see
	 * licenses/C2PA-soft-binding-algorithm-list.txt).
	 */
	private const WATERMARKS = array(
		'ai.contentlens.image.basewmk',
		'ai.contentlens.image.customwmk',
		'ai.contentlens.image.ensemblewmk',
		'ai.label4.watermark.walrus',
		'ai.steg.api',
		'ai.trufo.pawprint.watermark',
		'ai.verda.watermark.image.1',
		'ai.wazza.videoseal.1',
		'app.overlai.watermark.1',
		'castLabs.watermark.1',
		'com.adobe.trustmark.C',
		'com.adobe.trustmark.F',
		'com.adobe.trustmark.P',
		'com.adobe.trustmark.Q',
		'com.aiwatermark.pixelseal.1',
		'com.digimarc.validate.1',
		'com.dreamartfields.signature.2',
		'com.etchv.watermark.1',
		'com.imatag.lamark.v1',
		'com.markany.watermark.1',
		'com.mentaport.watermark.1',
		'com.microsoft.invismark.1',
		'com.museblossom.contentsdefence.1',
		'com.nagra.nexguard.watermark.1',
		'com.originalpictures.pixelseal.1',
		'com.originalpictures.videoseal-image.1',
		'com.quatvision.quatmark.1',
		'com.widar.watermark.1',
		'es.lumatrace',
		'eu.sasha.softbinding.v1',
		'io.blockfact.audio.watermark.32',
		'io.blockfact.image.watermark.32',
		'io.diker.sigi.v1',
		'me.reconize.videoseal.1',
		'no.incremental.jeevo.videoseal-1.0',
	);

	/**
	 * Algorithms of type `fingerprint` in the same list, for any medium.
	 */
	private const FINGERPRINTS = array(
		'ai.trufo.pawprint.fingerprint',
		'com.adobe.icn.dense',
		'com.art-koffee.phash.1',
		'com.digicaps.fingerprint.1',
		'com.encypher.text.fingerprint.1',
		'com.evixar.efp.type3.1',
		'com.joinmonolith.sha256',
		'com.originalpictures.audfprint.1',
		'com.originalpictures.chromaprint.1',
		'com.originalpictures.dinov2-lsh256.1',
		'com.originalpictures.dinov2.1',
		'com.originalpictures.pdq.1',
		'com.originalpictures.tmk-pdqf.1',
		'com.originalpictures.vpdq.1',
		'com.ottxp.koltheia.photonote.1',
		'com.writerslogic.text-fingerprint.1',
		'com.writerslogic.text-minhash.1',
		'com.writerslogic.text-structure.1',
		'io.iscc.v0',
		'tech.lumid.fingerprint.v1',
	);

	/**
	 * Whether an action inserted a watermark that a soft binding describes.
	 *
	 * @var bool
	 */
	private bool $bound = false;

	/**
	 * Whether an action inserted a watermark without a soft binding.
	 *
	 * @var bool
	 */
	private bool $unbound = false;

	/**
	 * Listed watermark algorithms of the soft bindings, as keys.
	 *
	 * @var array<string, true>
	 */
	private array $listed = array();

	/**
	 * Algorithms of the soft bindings that are not in the list, as keys, not
	 * cut yet; '' for one that is not known or cannot be shown.
	 *
	 * @var array<array-key, true>
	 */
	private array $unlisted = array();

	/**
	 * Notes an action of the manifest.
	 *
	 * @param mixed $name Decoded `action` value (untrusted).
	 */
	public function action( mixed $name ): void {
		$this->bound   = $this->bound || in_array( $name, self::BOUND_ACTIONS, true );
		$this->unbound = $this->unbound || self::UNBOUND_ACTION === $name;
	}

	/**
	 * Notes a soft binding of the manifest. A name that is not printable
	 * ASCII without spaces is not kept: it could be any text.
	 *
	 * @param mixed $algorithm Decoded `alg` value (untrusted).
	 */
	public function soft_binding( mixed $algorithm ): void {
		if ( ! is_string( $algorithm ) ) {
			$this->unread_soft_binding();
			return;
		}

		if ( in_array( $algorithm, self::FINGERPRINTS, true ) ) {
			return;
		}

		if ( in_array( $algorithm, self::WATERMARKS, true ) ) {
			$this->listed[ $algorithm ] = true;
			return;
		}

		$is_name = 1 === preg_match( '/^[\x21-\x7E]+$/D', $algorithm );

		$this->unlisted[ $is_name ? $algorithm : '' ] = true;
	}

	/**
	 * Notes a soft binding whose algorithm is not known: damaged, without a
	 * text `alg`, or not read. It could be the one that describes the
	 * watermark, so no unlisted algorithm is named beside it.
	 */
	public function unread_soft_binding(): void {
		$this->unlisted[''] = true;
	}

	/**
	 * The algorithm of each declared watermark, each once; '' for one whose
	 * algorithm the manifest does not name, or not without doubt.
	 *
	 * @return list<string>
	 */
	public function algorithms(): array {
		$names = array_keys( $this->listed );

		if ( $this->bound && array() === $names ) {
			$names[] = 1 === count( $this->unlisted ) ? BoundedText::cut( (string) array_key_first( $this->unlisted ), self::MAX_NAME_LENGTH ) : '';
		}
		if ( $this->unbound && ! in_array( '', $names, true ) ) {
			$names[] = '';
		}

		return $names;
	}
}
