<?php
/**
 * Builds the detectors with their WordPress-side configuration.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Analysis;

use AiMediaInspector\Detection\AiMentions;
use AiMediaInspector\Detection\C2patoolVerifier;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Detection\SignatureVerifier;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that reads WordPress configuration for the detectors, so
 * `src/Detection` stays free of WordPress.
 */
final class DetectorFactory {

	/**
	 * Name of the constant that points to the `c2patool` binary.
	 */
	public const C2PATOOL_CONSTANT = 'AIMI_C2PATOOL_PATH';

	/**
	 * The verifiers built in this request, by binary path: one per request,
	 * so its version is read once.
	 *
	 * @var array<string, SignatureVerifier>
	 */
	private static array $verifiers = array();

	/**
	 * The known generators, with the filtered list of names.
	 */
	public static function known_generators(): KnownGenerators {
		/**
		 * Filters the AI generator names looked for in software and creator-tool
		 * fields (EXIF Software, XMP CreatorTool, IPTC Originating Program, PNG
		 * Software). A name matches as a whole word, ignoring case. A match alone
		 * gives "review", never "generated". The names are also looked for in
		 * the IPTC AI System Used field, to count the AI tool. Returning
		 * anything but an array keeps the built-in list.
		 *
		 * @param string[] $names Generator names.
		 */
		return KnownGenerators::from_filter_result( apply_filters( 'aimi_known_generators', KnownGenerators::DEFAULTS ) );
	}

	/**
	 * The PHP detector, with the filtered lists of names and phrases.
	 */
	public static function php_detector(): PhpDetector {
		/**
		 * Filters the AI tool names looked for in free text: descriptions,
		 * titles, credits, instructions and comments. Free text gives no
		 * context, so add only names that are not ordinary words. A name
		 * matches as a whole word, ignoring case, and gives "review", never
		 * "generated". A name found is also counted under that AI tool in
		 * Media > AI analysis. Returning anything but an array keeps the
		 * built-in list.
		 *
		 * @param string[] $names Tool names.
		 */
		$mention_names = apply_filters( 'aimi_ai_mention_names', AiMentions::NAMES );

		/**
		 * Filters the phrases, such as "AI generated", looked for in the same
		 * free text. A phrase right after a negation in English or Italian is
		 * ignored, and a phrase names no AI tool; otherwise it works as the
		 * names do.
		 *
		 * @param string[] $phrases Phrases.
		 */
		$mention_phrases = apply_filters( 'aimi_ai_mention_phrases', AiMentions::phrases() );

		return new PhpDetector( self::known_generators(), VERSION, AiMentions::from_filter_results( $mention_names, $mention_phrases ) );
	}

	/**
	 * The `c2patool` Signature verifier, only when `AIMI_C2PATOOL_PATH`
	 * names an executable file by an absolute path and processes can be
	 * started; otherwise null, and every signature stays `not_verified`.
	 * Built once per request and binary, so `--version` runs once.
	 */
	public static function signature_verifier(): ?SignatureVerifier {
		$path = self::c2patool_path();
		if ( null === $path || ! function_exists( 'proc_open' ) ) {
			return null;
		}

		return self::$verifiers[ $path ] ??= new C2patoolVerifier( $path, self::c2patool_settings() );
	}

	/**
	 * The configured `c2patool` path when it names an executable file by an
	 * absolute path, else null.
	 */
	public static function c2patool_path(): ?string {
		$path = defined( self::C2PATOOL_CONSTANT ) ? constant( self::C2PATOOL_CONSTANT ) : null;

		return is_string( $path ) && C2patoolVerifier::is_executable_binary( $path ) ? $path : null;
	}

	/**
	 * The plugin's own `c2patool` settings file (no network hosts, no remote
	 * manifest fetch, no OCSP fetch, no identity decoding), alone in its
	 * directory so no trust list is loaded beside it (ADR 0005).
	 */
	public static function c2patool_settings(): string {
		return dirname( PLUGIN_FILE ) . '/config/c2patool/settings.json';
	}
}
