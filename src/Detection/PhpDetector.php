<?php
/**
 * PHP detector.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The default Detector, in pure PHP: sniffs the format, walks its metadata
 * containers through a BoundedReader, parses XMP, EXIF, IPTC and PNG text,
 * and draws the status with StatusDerivation. C2PA is not read here yet, so
 * the result always reports no manifest.
 */
final class PhpDetector implements Detector {

	/**
	 * Builds the detector.
	 *
	 * @param KnownGenerators $generators Generator names that give `review`.
	 * @param string          $version    Detector version recorded in each result.
	 */
	public function __construct(
		private readonly KnownGenerators $generators,
		private readonly string $version,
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
			self::reader( $format )->read( $file, $payloads );

			return $this->interpret( $payloads );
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
	 * Parses the payloads into Signals, tool and creation date, and draws the
	 * status from the Signals.
	 *
	 * @param MetadataPayloads $payloads What the reader found.
	 *
	 * @throws UnreadableFile When a payload is corrupt.
	 */
	private function interpret( MetadataPayloads $payloads ): DetectionResult {
		$signals  = array();
		$software = array();
		$dates    = array();

		foreach ( $payloads->xmp as $xmp ) {
			$facts = XmpParser::parse( $xmp );
			if ( null !== $facts->extended_guid && isset( $payloads->extended_xmp[ $facts->extended_guid ] ) ) {
				$facts = self::merge( $facts, XmpParser::parse( $payloads->extended_xmp[ $facts->extended_guid ] ) );
			}

			foreach ( $facts->digital_source_types as $value ) {
				$signals[] = new Signal( SignalKind::DigitalSourceType, $value, Container::Xmp, Confidence::High );
			}
			foreach ( $facts->software as $value ) {
				$software[] = array( $value, Container::Xmp );
			}
			$dates[] = $facts->create_date;
		}

		foreach ( $payloads->generation_parameters as $keyword ) {
			$signals[] = new Signal( SignalKind::GenerationParameters, $keyword, Container::PngText, Confidence::Medium );
		}

		foreach ( $payloads->exif as $tiff ) {
			$exif = ExifParser::parse( $tiff );
			if ( null !== $exif['software'] ) {
				$software[] = array( $exif['software'], Container::Exif );
			}
			$dates[] = $exif['date_time_original'];
		}

		foreach ( $payloads->iptc as $iim ) {
			foreach ( IptcParser::programs( $iim ) as $program ) {
				$software[] = array( $program, Container::Iptc );
			}
		}

		foreach ( $payloads->png_software as $value ) {
			$software[] = array( trim( $value ), Container::PngText );
		}

		$signals  = array_merge( $signals, $this->generator_signals( $software ) );
		$verdict  = StatusDerivation::derive( $signals, SignatureState::Unsigned );
		$tool     = $software[0][0] ?? null;
		$creation = self::first_date( $dates );

		return $this->result( $verdict->status, $signals, '' === $tool ? null : $tool, $creation );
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
	 * A main XMP packet completed by its Extended XMP.
	 *
	 * @param XmpFacts $main     Main packet.
	 * @param XmpFacts $extended Extension.
	 */
	private static function merge( XmpFacts $main, XmpFacts $extended ): XmpFacts {
		return new XmpFacts(
			array_merge( $main->digital_source_types, $extended->digital_source_types ),
			array_merge( $main->software, $extended->software ),
			$main->create_date ?? $extended->create_date,
			$main->extended_guid,
		);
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
	 * A result with no C2PA manifest.
	 *
	 * @param Status                 $status        Detected status.
	 * @param Signal[]               $signals       Signals found.
	 * @param string|null            $tool          Tool that made the file.
	 * @param DateTimeImmutable|null $creation_date Creation date.
	 * @param string|null            $error         Why the Analysis failed.
	 */
	private function result( Status $status, array $signals = array(), ?string $tool = null, ?DateTimeImmutable $creation_date = null, ?string $error = null ): DetectionResult {
		return new DetectionResult( $status, $signals, $tool, $creation_date, false, SignatureState::Unsigned, $this->version, $error );
	}
}
