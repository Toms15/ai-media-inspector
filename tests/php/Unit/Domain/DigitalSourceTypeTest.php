<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Domain;

use AiMediaInspector\Domain\DigitalSourceType;
use AiMediaInspector\Domain\Status;
use PHPUnit\Framework\TestCase;

/**
 * Decision 9 in #1, over every value in docs/research/iptc-digital-source-type.md.
 */
final class DigitalSourceTypeTest extends TestCase {

	private const IPTC = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

	/**
	 * Every IPTC and C2PA value, as a canonical URI, with its expected status.
	 *
	 * @return array<string, array{string, ?Status}>
	 */
	public static function vocabulary(): array {
		$iptc = array(
			'digitalCapture'                       => null,
			'computationalCapture'                 => null,
			'negativeFilm'                         => null,
			'positiveFilm'                         => null,
			'print'                                => null,
			'minorHumanEdits'                      => null,
			'humanEdits'                           => null,
			'compositeWithTrainedAlgorithmicMedia' => Status::Edited,
			'algorithmicallyEnhanced'              => null,
			'softwareImage'                        => null,
			'digitalArt'                           => null,
			'digitalCreation'                      => null,
			'dataDrivenMedia'                      => null,
			'trainedAlgorithmicMedia'              => Status::Generated,
			'algorithmicMedia'                     => null,
			'screenCapture'                        => null,
			'virtualRecording'                     => Status::Review,
			'composite'                            => Status::Review,
			'compositeCapture'                     => null,
			'compositeSynthetic'                   => Status::Edited,
		);

		$cases = array();
		foreach ( $iptc as $code => $expected ) {
			$cases[ $code ] = array( self::IPTC . $code, $expected );
		}

		$cases['c2pa trainedAlgorithmicData']            = array( 'http://c2pa.org/digitalsourcetype/trainedAlgorithmicData', Status::Generated );
		$cases['c2pa trainedAlgorithmicData deprecated'] = array( 'c2pa.trainedAlgorithmicData', Status::Generated );
		$cases['c2pa empty']                             = array( 'http://c2pa.org/digitalsourcetype/empty', null );

		return $cases;
	}

	/**
	 * Decision 9 mapping.
	 *
	 * @dataProvider vocabulary
	 *
	 * @param string      $value    Raw value.
	 * @param Status|null $expected Expected status, null for no AI signal.
	 */
	public function test_maps_every_vocabulary_value( string $value, ?Status $expected ): void {
		$this->assertSame( $expected, DigitalSourceType::classify( $value ) );
	}

	/**
	 * Forms of trainedAlgorithmicMedia (and the C2PA equivalent) to accept.
	 *
	 * @return array<string, array{string}>
	 */
	public static function accepted_forms(): array {
		return array(
			'canonical'         => array( self::IPTC . 'trainedAlgorithmicMedia' ),
			'https'             => array( 'https://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia' ),
			'trailing slash'    => array( self::IPTC . 'trainedAlgorithmicMedia/' ),
			'surrounding space' => array( "  \n" . self::IPTC . "trainedAlgorithmicMedia\t" ),
			'upper-case host'   => array( 'HTTP://CV.IPTC.ORG/newscodes/digitalsourcetype/trainedAlgorithmicMedia' ),
			'code case'         => array( self::IPTC . 'trainedalgorithmicmedia' ),
			'qcode'             => array( 'digsrctype:trainedAlgorithmicMedia' ),
			'bare code'         => array( 'trainedAlgorithmicMedia' ),
			'c2pa as https'     => array( 'https://c2pa.org/digitalsourcetype/trainedAlgorithmicData' ),
		);
	}

	/**
	 * Full URIs, short and non-canonical forms all match.
	 *
	 * @dataProvider accepted_forms
	 *
	 * @param string $value Raw value.
	 */
	public function test_accepts_full_short_and_non_canonical_forms( string $value ): void {
		$this->assertSame( Status::Generated, DigitalSourceType::classify( $value ) );
	}

	/**
	 * Values that must not indicate AI.
	 *
	 * @return array<string, array{string}>
	 */
	public static function no_ai_signal(): array {
		return array(
			'empty'              => array( '' ),
			'unknown iptc code'  => array( self::IPTC . 'somethingNew' ),
			'other namespace'    => array( 'http://example.com/digitalsourcetype/trainedAlgorithmicMedia' ),
			'legacy file type'   => array( 'http://cv.iptc.org/newscodes/digitalsourcefiletype/trainedAlgorithmicMedia' ),
			'iptc code for c2pa' => array( 'http://c2pa.org/digitalsourcetype/trainedAlgorithmicMedia' ),
			'c2pa code for iptc' => array( self::IPTC . 'trainedAlgorithmicData' ),
			'code with suffix'   => array( self::IPTC . 'trainedAlgorithmicMedia/extra' ),
			'oversized'          => array( self::IPTC . 'trainedAlgorithmicMedia' . str_repeat( ' ', 600 ) ),
		);
	}

	/**
	 * Unknown, malformed or oversized values give no signal.
	 *
	 * @dataProvider no_ai_signal
	 *
	 * @param string $value Raw value.
	 */
	public function test_anything_else_is_no_ai_signal( string $value ): void {
		$this->assertNull( DigitalSourceType::classify( $value ) );
	}
}
