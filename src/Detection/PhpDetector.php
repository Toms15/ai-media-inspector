<?php
/**
 * PHP detector.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\AigcLabel;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\SkippedText;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The default Detector, in pure PHP: sniffs the format, walks its metadata
 * containers through a BoundedReader, parses XMP, EXIF, IPTC, PNG text and
 * C2PA manifest stores, and draws the status with StatusDerivation. The C2PA
 * signature is never checked here: a manifest is always `not_verified`, and
 * its presence alone changes no status. Without an embedded store, an XMP
 * `dcterms:provenance` URI is kept as a Remote manifest reference, as
 * information only: never fetched, never a Signal (ADR 0010).
 *
 * Damage is handled per container (ADR 0008): what was read from intact
 * containers is kept. When it holds an AI Signal the status is derived as
 * usual and the error records a partial read; otherwise the status is
 * `error`, never `no_marker`.
 */
final class PhpDetector implements Detector {

	/**
	 * Prefix of the error message of a result drawn from a partial read.
	 */
	public const PARTIAL_READ = 'Partial read: ';

	/**
	 * The Rules version this detector follows: the one of the fixture corpus
	 * in `tests/corpus` it passes (ADR 0014). A change to the detection rules
	 * changes the corpus and bumps both.
	 */
	public const RULES_VERSION = '1.1';

	/**
	 * The IPTC AI fields that, filled in, say AI was used and give `review`.
	 * The prompt writer's name and the system's version alone carry no such
	 * claim: they are information only (ADR 0016).
	 */
	private const IPTC_AI_CLAIMS = array( 'AISystemUsed', 'AIPromptInformation' );

	/**
	 * Builds the detector.
	 *
	 * @param KnownGenerators $generators Generator names that give `review`.
	 * @param string          $version    Detector version recorded in each result.
	 * @param AiMentions      $mentions   Names and phrases that give `review` in free text.
	 */
	public function __construct(
		private readonly KnownGenerators $generators,
		private readonly string $version,
		private readonly AiMentions $mentions = new AiMentions(),
	) {}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $file_path Absolute path of the file to read.
	 */
	public function detect( string $file_path ): DetectionResult {
		try {
			$file = BoundedReader::open( $file_path );
			if ( 0 === $file->size() ) {
				return $this->result( Status::Error, error: 'The file is empty.' );
			}

			$format = FormatSniffer::sniff( $file );

			if ( null === $format ) {
				return $this->result( Status::Unsupported );
			}

			$payloads = new MetadataPayloads();
			$damage   = null;
			try {
				self::reader( $format )->read( $file, $payloads );
			} catch ( UnreadableFile $e ) {
				// Keep what the reader collected before the damage.
				$damage = $e->getMessage();
			}

			return $this->interpret( $payloads, $damage );
		} catch ( UnreadableFile $e ) {
			return $this->result( Status::Error, error: $e->getMessage() );
		} catch ( Throwable ) {
			return $this->result( Status::Error, error: 'The file could not be analysed.' );
		}
	}

	/**
	 * The container reader for a format.
	 *
	 * @param ImageFormat $format Sniffed format.
	 */
	private static function reader( ImageFormat $format ): ContainerReader {
		return match ( $format ) {
			ImageFormat::Jpeg                    => new JpegReader(),
			ImageFormat::Png                     => new PngReader(),
			ImageFormat::Webp                    => new WebpReader(),
			ImageFormat::Avif, ImageFormat::Heif => new IsoBmffReader(),
		};
	}

	/**
	 * Parses each payload on its own into Signals, tool and creation date,
	 * and draws the status from the Signals of the intact ones.
	 *
	 * @param MetadataPayloads $payloads What the reader found.
	 * @param string|null      $damage   What stopped the reader, if anything did.
	 */
	private function interpret( MetadataPayloads $payloads, ?string $damage ): DetectionResult {
		$signals  = array();
		$software = array();
		$dates    = array();
		$remote   = array();
		$ai       = array();
		$systems  = array();
		$labels   = array();
		$marks    = array();
		$search   = new MentionSearch( $this->mentions );
		$readable = true;

		$parse = static function ( callable $step ) use ( &$damage ): void {
			try {
				$step();
			} catch ( UnreadableFile $e ) {
				$damage ??= $e->getMessage();
			}
		};

		foreach ( $payloads->skipped_text as $text ) {
			$search->skip( $text->container, $text->field );
		}
		foreach ( $payloads->free_text as [ $container, $field, $text ] ) {
			$search->read( $container, $field, $text );
		}
		$payloads->free_text = array(); // Searched: no text is held longer than needed.

		$properties = PngProperties::facts(
			array_values(
				array_filter(
					$payloads->png_properties,
					static fn( array $chunk ): bool => $search->admit( Container::PngProperty, (string) PngProperties::field( $chunk[0] ), strlen( $chunk[1] ) )
				)
			)
		);
		foreach ( $properties->free_text as [ $field, $text ] ) {
			$search->search( Container::PngProperty, $field, $text );
		}
		$payloads->png_properties = array(); // One of them can hold the prompt.

		if ( $payloads->c2pa_found ) {
			$readable = false;
			$parse(
				function () use ( $payloads, &$signals, &$software, &$marks, &$readable ): void {
					if ( 1 !== count( $payloads->c2pa ) ) {
						// None lifted out means the reader reported why; several means none counts (C2PA §14.5.2.1).
						if ( $payloads->c2pa ) {
							throw new UnreadableFile( 'The file has more than one C2PA manifest store.' );
						}
						return;
					}

					$facts    = C2paParser::parse( $payloads->c2pa[0] );
					$signals  = $facts->signals;
					$readable = $facts->readable;
					$marks    = $facts->watermarks;
					if ( null !== $facts->generator ) {
						$software[] = array( $facts->generator, Container::C2pa );
					}
					foreach ( $facts->agents as $agent ) {
						$software[] = array( $agent, Container::C2pa );
					}
				}
			);
		}

		foreach ( $payloads->xmp as $xmp ) {
			$parse(
				function () use ( $xmp, $payloads, $parse, $search, &$signals, &$software, &$dates, &$remote, &$ai, &$systems, &$labels ): void {
					$facts = array( XmpParser::parse( $xmp ) );
					$guid  = $facts[0]->extended_guid;
					if ( null !== $guid && isset( $payloads->extended_xmp[ $guid ] ) ) {
						$parse(
							function () use ( $payloads, $guid, &$facts ): void {
								$facts[] = XmpParser::parse( $payloads->extended_xmp[ $guid ] );
							}
						);
					}

					foreach ( $facts as $fact ) {
						foreach ( $fact->digital_source_types as $value ) {
							$signals[] = new Signal( SignalKind::DigitalSourceType, $value, Container::Xmp, Confidence::High );
						}
						foreach ( $fact->software as $value ) {
							$software[] = array( $value, Container::Xmp );
						}
						$dates[] = $fact->create_date;
						array_push( $remote, ...$fact->provenance );
						array_push( $ai, ...$fact->iptc_ai_fields );
						array_push( $systems, ...$fact->ai_systems );
						foreach ( $fact->aigc_labels as $label ) {
							$labels[] = array( $label, Container::Xmp );
						}
						foreach ( $fact->free_text as [ $field, $text ] ) {
							$search->read( Container::Xmp, $field, $text );
						}
					}
				}
			);
		}

		foreach ( array_unique( $properties->digital_source_types ) as $value ) {
			$signals[] = new Signal( SignalKind::DigitalSourceType, $value, Container::PngProperty, Confidence::Medium );
		}

		array_push( $signals, ...self::iptc_ai_signals( $ai, Container::Xmp ), ...self::iptc_ai_signals( $properties->iptc_ai_fields, Container::PngProperty ) );
		array_push( $systems, ...$properties->ai_systems );

		foreach ( $payloads->aigc_labels as $label ) {
			$labels[] = array( $label, Container::PngText );
		}

		foreach ( $payloads->generation_parameters as $keyword ) {
			$signals[] = new Signal( SignalKind::GenerationParameters, $keyword, Container::PngText, Confidence::Medium );
		}

		foreach ( $payloads->exif as $tiff ) {
			$parse(
				function () use ( $tiff, $search, &$signals, &$software, &$dates, &$labels ): void {
					$exif = ExifParser::parse( $tiff, $search );
					if ( null !== $exif['software'] ) {
						$software[] = array( $exif['software'], Container::Exif );
					}
					$dates[] = $exif['date_time_original'];
					foreach ( $exif['generation_parameters'] as $field ) {
						$signals[] = new Signal( SignalKind::GenerationParameters, $field, Container::Exif, Confidence::Medium );
					}
					if ( null !== $exif['aigc_label'] ) {
						$labels[] = array( $exif['aigc_label'], Container::Exif );
					}
				}
			);
		}

		$parse(
			function () use ( $payloads, $search, &$software ): void {
				$iptc = IptcParser::parse( $payloads->iptc );
				foreach ( $iptc['programs'] as $program ) {
					$software[] = array( $program, Container::Iptc );
				}
				foreach ( $iptc['free_text'] as [ $field, $text ] ) {
					$search->read( Container::Iptc, $field, $text );
				}
				if ( null !== $iptc['damage'] ) {
					throw $iptc['damage'];
				}
			}
		);

		foreach ( $payloads->png_software as $value ) {
			$software[] = array( Latin1Fallback::decode_start( trim( $value ), KnownGenerators::MAX_FIELD_LENGTH ), Container::PngText );
		}

		foreach ( $properties->software as $value ) {
			$software[] = array( $value, Container::PngProperty );
		}

		// NovelAI writes general keywords: its Comment counts only beside its Software.
		if ( $payloads->novelai_comment && in_array( array( 'NovelAI', Container::PngText ), $software, true ) ) {
			$signals[] = new Signal( SignalKind::GenerationParameters, 'Comment', Container::PngText, Confidence::Medium );
		}

		$signals = array_merge( $signals, self::aigc_signals( $labels ), $this->generator_signals( $software ), $search->signals() );
		// Last, so that information only never takes the place of another Signal where the list is cut (AnalysisCodec::MAX_SIGNALS).
		foreach ( $marks as $algorithm ) {
			$signals[] = new Signal( SignalKind::DeclaredWatermark, $algorithm, Container::C2pa, Confidence::Low );
		}
		$skipped  = $search->skipped();
		$ai_tools = $this->ai_tools( array_column( $software, 0 ), $systems, $search->signals() );
		$verdict  = StatusDerivation::derive( $signals, SignatureState::Unsigned );
		$tool     = self::first_filled( array_column( $software, 0 ) );
		$creation = self::first_date( $dates );

		$uri  = $payloads->c2pa_found ? null : self::remote_reference( $remote );
		$c2pa = match ( true ) {
			$payloads->c2pa_found => C2paPresence::Embedded,
			null !== $uri         => C2paPresence::RemoteReference,
			default               => C2paPresence::None,
		};

		if ( null === $damage ) {
			return $this->result( $verdict->status, $signals, $tool, $creation, null, $c2pa, $readable, $uri, $skipped, $ai_tools );
		}

		// Damage: an AI Signal from an intact container still stands; without one
		// the file cannot be called read, so never no_marker.
		$status = Status::NoMarker === $verdict->status ? Status::Error : $verdict->status;
		$error  = Status::Error === $status ? $damage : self::PARTIAL_READ . $damage;

		return $this->result( $status, $signals, $tool, $creation, $error, $c2pa, $readable, $uri, $skipped, $ai_tools );
	}

	/**
	 * The first `dcterms:provenance` value that is a valid Remote manifest
	 * reference, or null; any other value is ignored as if absent. Called only
	 * without an embedded store, which always wins (C2PA §14.5.2.1).
	 *
	 * @param string[] $values Raw values, in document order.
	 */
	private static function remote_reference( array $values ): ?string {
		foreach ( $values as $value ) {
			if ( DetectionResult::is_remote_manifest_uri( $value ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * A Signal for each distinct IPTC AI field filled in, with its name only.
	 *
	 * @param string[]  $fields    Local names of the fields.
	 * @param Container $container Where they are.
	 * @return list<Signal>
	 */
	private static function iptc_ai_signals( array $fields, Container $container ): array {
		$signals = array();
		foreach ( array_unique( $fields ) as $field ) {
			$kind      = in_array( $field, self::IPTC_AI_CLAIMS, true ) ? SignalKind::IptcAiField : SignalKind::IptcAiInformation;
			$signals[] = new Signal( $kind, $field, $container, Confidence::Low );
		}

		return $signals;
	}

	/**
	 * A Signal for each distinct thing the AIGC labels of a container say.
	 *
	 * @param list<array{AigcLabel, Container}> $labels Labels with their container.
	 * @return list<Signal>
	 */
	private static function aigc_signals( array $labels ): array {
		$signals = array();
		foreach ( $labels as [ $label, $container ] ) {
			$signals[ $container->value . ' ' . $label->value ] ??= new Signal( SignalKind::AigcLabel, $label->value, $container, $label->confidence() );
		}

		return array_values( $signals );
	}

	/**
	 * A Signal for each distinct software value naming a known generator.
	 *
	 * @param list<array{string, Container}> $software Values with their container.
	 * @return list<Signal>
	 */
	private function generator_signals( array $software ): array {
		$signals = array();
		$seen    = array();

		foreach ( $software as [ $value, $container ] ) {
			$key = $container->value . "\x00" . $value;
			if ( isset( $seen[ $key ] ) || ! $this->generators->matches( $value ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$signals[]    = new Signal( SignalKind::KnownGenerator, $value, $container, Confidence::Low );
		}

		return $signals;
	}

	/**
	 * The AI tools the file names, each once: the known generators in fields
	 * that state the software or the AI system used, and the tool names among
	 * the AI mentions. A software value names one tool, the most specific; AI
	 * System Used may list several. Only names of the lists, never the fields'
	 * text.
	 *
	 * @param string[] $software Software values.
	 * @param string[] $systems  AI System Used values.
	 * @param Signal[] $mentions AI mentions.
	 * @return list<string>
	 */
	private function ai_tools( array $software, array $systems, array $mentions ): array {
		$names = array();
		foreach ( array_unique( $software ) as $value ) {
			$names[] = $this->generators->most_specific( $value );
		}
		$names = array_values( array_filter( $names, 'is_string' ) );
		foreach ( array_unique( $systems ) as $system ) {
			array_push( $names, ...$this->generators->find( $system ) );
		}
		foreach ( $mentions as $mention ) {
			if ( $this->mentions->is_name( $mention->value ) ) {
				$names[] = $mention->value;
			}
		}

		return AiTools::named( $names );
	}

	/**
	 * The first value that is not blank, or null: a blank one never hides a
	 * later one.
	 *
	 * @param string[] $values Software values, in the order of their containers.
	 */
	private static function first_filled( array $values ): ?string {
		foreach ( $values as $value ) {
			if ( '' !== trim( $value ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * The first date that parses: EXIF "YYYY:MM:DD HH:MM:SS" or an XMP ISO
	 * 8601 date. Anything else is ignored rather than guessed.
	 *
	 * @param array<int, string|null> $dates Raw dates, in order of preference.
	 */
	private static function first_date( array $dates ): ?DateTimeImmutable {
		$utc = new DateTimeZone( 'UTC' );

		foreach ( $dates as $date ) {
			if ( null === $date ) {
				continue;
			}

			if ( preg_match( '/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}$/', $date ) ) {
				$parsed = DateTimeImmutable::createFromFormat( '!Y:m:d H:i:s', $date, $utc );
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:\d{2})?)?$/', $date ) ) {
				$parsed = self::iso_date( $date, $utc );
			} else {
				continue;
			}

			if ( false !== $parsed && false === self::has_overflow() ) {
				return $parsed;
			}
		}

		return null;
	}

	/**
	 * An already validated ISO 8601 date.
	 *
	 * @param string       $date ISO 8601 date matched by first_date().
	 * @param DateTimeZone $utc  Zone for dates without an offset.
	 * @return DateTimeImmutable|false
	 */
	private static function iso_date( string $date, DateTimeZone $utc ): DateTimeImmutable|false {
		try {
			return new DateTimeImmutable( $date, $utc );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the last date parse rolled an out-of-range field over (month
	 * 13, day 32...), which makes the date false.
	 */
	private static function has_overflow(): bool {
		$errors = DateTimeImmutable::getLastErrors();

		return false !== $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 );
	}

	/**
	 * A result; C2PA provenance, when there is some, is never verified here.
	 *
	 * @param Status                 $status        Detected status.
	 * @param Signal[]               $signals       Signals found.
	 * @param string|null            $tool          Tool that made the file.
	 * @param DateTimeImmutable|null $creation_date Creation date.
	 * @param string|null            $error         Why the Analysis failed.
	 * @param C2paPresence           $c2pa          Embedded store, Remote manifest reference, or none.
	 * @param bool                   $readable      Whether an embedded store could be read.
	 * @param string|null            $uri           The Remote manifest reference, with C2paPresence::RemoteReference.
	 * @param SkippedText[]          $skipped       Free-text fields that could not be read.
	 * @param string[]               $ai_tools      AI tools named in the file.
	 */
	private function result( Status $status, array $signals = array(), ?string $tool = null, ?DateTimeImmutable $creation_date = null, ?string $error = null, C2paPresence $c2pa = C2paPresence::None, bool $readable = true, ?string $uri = null, array $skipped = array(), array $ai_tools = array() ): DetectionResult {
		$signature = C2paPresence::None === $c2pa ? SignatureState::Unsigned : SignatureState::NotVerified;

		return new DetectionResult( $status, $signals, $tool, $creation_date, $c2pa, $signature, $this->version, $error, $readable, $uri, self::RULES_VERSION, skipped_text: $skipped, ai_tools: $ai_tools );
	}
}
