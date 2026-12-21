<?php
/**
 * The search for AI mentions in one file.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SkippedText;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the AI mentions of one file while its containers are parsed. Each
 * free text is searched as soon as it is read and then let go: only the
 * matches stay, so memory does not grow with the text. One cap covers all
 * the free text of the file, whatever containers it comes from; a field
 * past it, or that cannot be read, is noted as skipped (ADR 0016).
 */
final class MentionSearch {

	/**
	 * Most bytes of free text searched in one file, counted as stored in it.
	 */
	public const MAX_TOTAL_LENGTH = 2 * 1024 * 1024;

	/**
	 * Most AI mentions kept from one file: enough for a person to look, and
	 * a hostile file cannot fill the technical details with them.
	 */
	public const MAX_MENTIONS = 16;

	/**
	 * The Signals found, by container, field and entry.
	 *
	 * @var array<string, Signal>
	 */
	private array $signals = array();

	/**
	 * The fields skipped, by container and field.
	 *
	 * @var array<string, SkippedText>
	 */
	private array $skipped = array();

	/**
	 * Builds the search for one file.
	 *
	 * @param AiMentions $mentions Names and phrases looked for.
	 * @param int        $budget   Bytes of free text still to be searched.
	 */
	public function __construct(
		private readonly AiMentions $mentions,
		private int $budget = self::MAX_TOTAL_LENGTH,
	) {}

	/**
	 * Searches a text if it fits the file's cap, else notes its field.
	 *
	 * @param Container $container Where the text is.
	 * @param string    $field     Name of its field.
	 * @param string    $text      Text as stored (untrusted).
	 */
	public function read( Container $container, string $field, string $text ): void {
		if ( $this->admit( $container, $field, strlen( $text ) ) ) {
			$this->search( $container, $field, $text );
		}
	}

	/**
	 * Whether a text of $length bytes still fits the file's cap; when it does
	 * not, its field is noted as skipped. For text that needs decoding: ask
	 * first, then decode and search().
	 *
	 * @param Container $container Where the text is.
	 * @param string    $field     Name of its field.
	 * @param int       $length    Bytes as stored in the file.
	 */
	public function admit( Container $container, string $field, int $length ): bool {
		if ( $length > $this->budget ) {
			$this->skip( $container, $field );
			return false;
		}

		$this->budget -= $length;

		return true;
	}

	/**
	 * Keeps a Signal for each name or phrase an admitted text mentions, once
	 * per field, at most MAX_MENTIONS.
	 *
	 * @param Container $container Where the text is.
	 * @param string    $field     Name of its field.
	 * @param string    $text      Decoded text.
	 */
	public function search( Container $container, string $field, string $text ): void {
		if ( count( $this->signals ) >= self::MAX_MENTIONS ) {
			return;
		}

		foreach ( $this->mentions->find( $text ) as $mention ) {
			if ( count( $this->signals ) < self::MAX_MENTIONS ) {
				$this->signals[ $container->value . "\x00" . $field . "\x00" . $mention ] ??= new Signal( SignalKind::AiMention, $mention, $container, Confidence::Low, field: $field );
			}
		}
	}

	/**
	 * Notes a field that was not read, once.
	 *
	 * @param Container $container Where the field is.
	 * @param string    $field     Name of the field.
	 */
	public function skip( Container $container, string $field ): void {
		$this->skipped[ $container->value . "\x00" . $field ] ??= new SkippedText( $container, $field );
	}

	/**
	 * The Signals found.
	 *
	 * @return list<Signal>
	 */
	public function signals(): array {
		return array_values( $this->signals );
	}

	/**
	 * The fields skipped, each once.
	 *
	 * @return list<SkippedText>
	 */
	public function skipped(): array {
		return array_values( $this->skipped );
	}
}
