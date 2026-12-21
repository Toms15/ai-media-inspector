<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignatureCheck;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\SkippedText;
use PHPUnit\Framework\TestCase;

/**
 * The PHP detector against the shared fixture corpus (ADR 0014): every image
 * in tests/corpus must give the Detection result in its JSON, on the Rules
 * version the corpus carries; with an assumed Signature state, once that
 * check is applied (ADR 0015). See tests/corpus/README.md for the format.
 */
final class CorpusTest extends TestCase {

	private const CORPUS = __DIR__ . '/../../../corpus';

	/**
	 * Each case: the path of its JSON.
	 *
	 * @return array<string, array{string}>
	 */
	public static function cases(): array {
		$cases = array();
		$files = glob( self::CORPUS . '/*/*.json' );
		foreach ( false === $files ? array() : $files as $json ) {
			$cases[ basename( dirname( $json ) ) . '/' . basename( $json, '.json' ) ] = array( $json );
		}

		return $cases;
	}

	/**
	 * The detector gives exactly the expected result, on the corpus's Rules version.
	 *
	 * @dataProvider cases
	 *
	 * @param string $json Path of the case's JSON.
	 */
	public function test_the_detector_passes_the_corpus( string $json ): void {
		$case = json_decode( (string) file_get_contents( $json ), true, 8, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
		$this->assertIsArray( $case );
		$result = ( new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '0.0.0' ) )->detect( dirname( $json ) . '/' . $case['file'] );

		$assume = $case['assume'] ?? null;
		if ( is_array( $assume ) ) {
			$result = $result->verified( new SignatureCheck( SignatureState::from( (string) $assume['signature_state'] ), true === $assume['ingredient_failure'] ) );
		}

		$description = (string) $case['description'];
		unset( $case['file'], $case['description'], $case['assume'] );
		$case += array(
			'skipped_text' => array(),
			'ai_tools'     => array(),
		);
		$this->assertSame( self::canonical( $case ), self::canonical( self::actual( $result ) ), $description );
		$this->assertSame( trim( (string) file_get_contents( self::CORPUS . '/RULES_VERSION' ) ), $result->rules_version ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
	}

	/**
	 * A Detection result in the corpus JSON format.
	 *
	 * @param DetectionResult $result Result.
	 * @return array<string, mixed>
	 */
	private static function actual( DetectionResult $result ): array {
		$error = null;
		if ( null !== $result->error ) {
			$error = str_starts_with( $result->error, PhpDetector::PARTIAL_READ ) ? 'partial_read' : 'failed';
		}

		return array(
			'status'             => $result->status->value,
			'signals'            => array_map(
				static fn( Signal $s ): array => array(
					'kind'       => $s->kind->value,
					'value'      => $s->value,
					'container'  => $s->container->value,
					'confidence' => $s->confidence->value,
					'scope'      => $s->scope->value,
				) + ( null === $s->field ? array() : array( 'field' => $s->field ) ),
				$result->signals
			),
			'tool'               => $result->tool,
			'ai_tools'           => $result->ai_tools,
			'creation_date'      => $result->creation_date?->format( DATE_ATOM ),
			'c2pa'               => array(
				'presence'            => $result->c2pa_presence->value,
				'readable'            => $result->c2pa_readable,
				'remote_manifest_uri' => $result->remote_manifest_uri,
			),
			'signature_state'    => $result->signature_state->value,
			'ingredient_failure' => $result->ingredient_failure,
			'error'              => $error,
			'skipped_text'       => array_map(
				static fn( SkippedText $t ): array => array(
					'container' => $t->container->value,
					'field'     => $t->field,
				),
				$result->skipped_text
			),
		);
	}

	/**
	 * $value with its keys sorted at every level, and its Signals sorted:
	 * neither order is part of the rules.
	 *
	 * @param mixed $value Result in the corpus format, or a part of it.
	 */
	private static function canonical( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$value = array_map( array( self::class, 'canonical' ), $value );
		if ( array_is_list( $value ) ) {
			usort( $value, static fn( $a, $b ): int => (string) json_encode( $a ) <=> (string) json_encode( $b ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Sort key only, no WordPress.
		} else {
			ksort( $value );
		}

		return $value;
	}
}
