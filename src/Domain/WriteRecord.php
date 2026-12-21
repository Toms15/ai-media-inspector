<?php
/**
 * The Write record of an attachment.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Domain;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Who did a Marker writing, when, which value and in which mode (GLOSSARY.md),
 * with the AI system name written and whether the Label names it. Shown only
 * in the admin; the name reaches the frontend only through the Label text.
 */
final class WriteRecord {

	/**
	 * Longest AI system name, in bytes: the budget of the site's Label texts.
	 */
	public const MAX_AI_SYSTEM_BYTES = Settings::MAX_TEXT_BYTES;

	/**
	 * The AI system name, trimmed and cut to its budget; null when none.
	 *
	 * @var string|null
	 */
	public readonly ?string $ai_system;

	/**
	 * Whether the Label names the AI system: only with a name.
	 *
	 * @var bool
	 */
	public readonly bool $names_system;

	/**
	 * Builds a record.
	 *
	 * @param IptcOrigin        $origin       Digital Source Type written or already present.
	 * @param WriteMode         $mode         Where it was written.
	 * @param int               $user_id      Who asked.
	 * @param DateTimeImmutable $at           When, in UTC.
	 * @param string|null       $ai_system    AI system name in the file, or null.
	 * @param bool              $names_system Whether the Label names the AI system.
	 */
	public function __construct(
		public readonly IptcOrigin $origin,
		public readonly WriteMode $mode,
		public readonly int $user_id,
		public readonly DateTimeImmutable $at,
		?string $ai_system = null,
		bool $names_system = false,
	) {
		$name               = null === $ai_system ? '' : trim( BoundedText::cut( $ai_system, self::MAX_AI_SYSTEM_BYTES ) );
		$this->ai_system    = '' === $name ? null : $name;
		$this->names_system = $names_system && null !== $this->ai_system;
	}

	/**
	 * The record as stored.
	 *
	 * @return array{origin: string, mode: string, by: int, at: string, ai_system: string, names_system: bool}
	 */
	public function to_array(): array {
		return array(
			'origin'       => $this->origin->value,
			'mode'         => $this->mode->value,
			'by'           => $this->user_id,
			'at'           => $this->at->format( DATE_ATOM ),
			'ai_system'    => $this->ai_system ?? '',
			'names_system' => $this->names_system,
		);
	}

	/**
	 * A stored record, or null when it is missing or malformed.
	 *
	 * @param mixed $stored Decoded stored value.
	 */
	public static function from_array( mixed $stored ): ?self {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$origin = IptcOrigin::tryFrom( is_string( $stored['origin'] ?? null ) ? $stored['origin'] : '' );
		$mode   = WriteMode::tryFrom( is_string( $stored['mode'] ?? null ) ? $stored['mode'] : '' );
		$at     = is_string( $stored['at'] ?? null ) ? DateTimeImmutable::createFromFormat( DATE_ATOM, $stored['at'] ) : false;
		$by     = $stored['by'] ?? null;
		if ( null === $origin || null === $mode || false === $at || ! is_int( $by ) ) {
			return null;
		}

		return new self(
			$origin,
			$mode,
			$by,
			$at->setTimezone( new DateTimeZone( 'UTC' ) ),
			is_string( $stored['ai_system'] ?? null ) ? $stored['ai_system'] : null,
			true === ( $stored['names_system'] ?? null ),
		);
	}
}
