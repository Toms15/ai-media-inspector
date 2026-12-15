<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\C2paParser;
use AiMediaInspector\Detection\JumbfStore;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\DetectionResult;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use AiMediaInspector\Tests\Fixtures\C2paFixtures as C;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;
use PHPUnit\Framework\TestCase;

/**
 * The PHP detector on C2PA manifest stores built in code: every embedding,
 * active manifest and ingredients, and hostile stores.
 */
final class C2paDetectionTest extends TestCase {

	private const GENERATED = F::DST_URI . 'trainedAlgorithmicMedia';
	private const EDITED    = F::DST_URI . 'compositeWithTrainedAlgorithmicMedia';
	private const CAPTURE   = F::DST_URI . 'digitalCapture';
	private const REMOTE    = 'https://cai-manifests.example.com/manifests/urn-c2pa-0b6d-adobe';

	protected function tearDown(): void {
		F::remove_files();
	}

	private static function detect( string $bytes ): DetectionResult {
		return ( new PhpDetector( new KnownGenerators( KnownGenerators::DEFAULTS ), '1.2.3' ) )->detect( F::file( $bytes ) );
	}

	/**
	 * Signals of one kind, as "scope value" strings.
	 *
	 * @param DetectionResult $result Result.
	 * @param SignalKind      $kind   Kind.
	 * @return list<string>
	 */
	private static function signals( DetectionResult $result, SignalKind $kind = SignalKind::DigitalSourceType ): array {
		$found = array_filter( $result->signals, static fn( Signal $s ): bool => $kind === $s->kind );

		return array_values( array_map( static fn( Signal $s ): string => $s->scope->value . ' ' . $s->value, $found ) );
	}

	/**
	 * Each case: a file embedding a store whose active manifest says generated.
	 *
	 * @return array<string, array{string}>
	 */
	public static function embeddings(): array {
		$store = C::store_with( self::GENERATED );

		return array(
			'jpeg app11, several segments' => array( F::jpeg( F::jpeg_xmp( F::xmp( null ) ), ...C::jpeg_segments( $store ) ) ),
			'png caBX'                     => array( F::png( F::chunk( 'caBX', $store ) ) ),
			'webp C2PA chunk'              => array( F::webp( F::riff_chunk( 'C2PA', $store ) ) ),
			'heic uuid box'                => array( F::heif( 'heic', array() ) . C::bmff_box( $store ) ),
			'avif uuid box, update wins'   => array( F::heif( 'avif', array() ) . C::bmff_box( C::store_with( self::CAPTURE ), 'original' ) . C::bmff_box( $store, 'update' ) ),
		);
	}

	/**
	 * Generated via C2PA, read from every container that embeds a store; the
	 * signature is never verified by the PHP detector.
	 *
	 * @dataProvider embeddings
	 *
	 * @param string $bytes File content.
	 */
	public function test_reads_the_active_manifest_in_every_embedding( string $bytes ): void {
		$result = self::detect( $bytes );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( array( 'active ' . self::GENERATED ), self::signals( $result ) );
		$this->assertSame( Container::C2pa, $result->signals[0]->container );
		$this->assertSame( Confidence::High, $result->signals[0]->confidence );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
		$this->assertTrue( $result->c2pa_readable );
		$this->assertSame( SignatureState::NotVerified, $result->signature_state );
		$this->assertNull( $result->error );
	}

	public function test_edited_via_a_template_and_the_claim_generator_is_the_tool(): void {
		$actions = C::actions(
			null,
			'c2pa.edited',
			array(
				array(
					'action'            => '*',
					'digitalSourceType' => self::EDITED,
				),
			)
		);
		$claim   = array(
			'claim_generator_info' => array(
				'name'    => 'Photo Editor',
				'version' => '2.0',
			),
		);
		$result  = self::detect( F::png( F::chunk( 'caBX', C::store( C::manifest( 'urn:c2pa:a', array( $actions ), $claim ) ) ) ) );

		$this->assertSame( Status::Edited, $result->status );
		$this->assertSame( 'Photo Editor 2.0', $result->tool );
	}

	public function test_a_camera_signed_manifest_without_ai_is_no_marker_with_c2pa_embedded(): void {
		$claim  = array( 'claim_generator' => 'Camera Firmware 1.4' );
		$store  = C::store( C::manifest( 'urn:c2pa:cam', array( C::actions( self::CAPTURE ) ), $claim ) );
		$result = self::detect( F::jpeg( ...C::jpeg_segments( $store, 60 ) ) );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
		$this->assertSame( SignatureState::NotVerified, $result->signature_state );
		$this->assertSame( array( 'active ' . self::CAPTURE ), self::signals( $result ) );
		$this->assertSame( 'Camera Firmware 1.4', $result->tool );
	}

	/**
	 * Each case: store, expected status, confidence, expected Signals.
	 *
	 * @return array<string, array{string, Status, Confidence, list<string>}>
	 */
	public static function ingredients(): array {
		$parent    = C::manifest( 'urn:c2pa:parent', array( C::actions( self::GENERATED ) ) );
		$opened    = static fn( string ...$more ): array => array_merge( array( C::actions( null, 'c2pa.opened' ) ), $more );
		$capture   = C::manifest( 'urn:c2pa:capture', array( C::actions( self::CAPTURE ) ) );
		$middle    = C::manifest( 'urn:c2pa:middle', $opened( C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) );
		$loop_a    = C::manifest( 'urn:c2pa:loop', $opened( C::ingredient( 'parentOf', 'urn:c2pa:active' ) ) );
		$generated = 'parent_of ' . self::GENERATED;

		return array(
			'parentOf manifest'           => array( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) ) ), Status::Generated, Confidence::Medium, array( $generated ) ),
			'parentOf of a parentOf'      => array( C::store( $parent, $middle, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', 'urn:c2pa:middle' ) ) ) ), Status::Generated, Confidence::Medium, array( $generated ) ),
			'update manifest'             => array( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ), array(), 'c2um' ) ), Status::Generated, Confidence::Medium, array( $generated ) ),
			'componentOf manifest'        => array( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::actions( self::CAPTURE ), C::ingredient( 'componentOf', 'urn:c2pa:parent', null, 'c2pa.ingredient.v3__1' ) ) ) ), Status::Edited, Confidence::Medium, array( 'active ' . self::CAPTURE, 'component_of ' . self::GENERATED ) ),
			'inputTo manifest'            => array( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'inputTo', 'urn:c2pa:parent' ) ) ) ), Status::Review, Confidence::Low, array( 'ingredient ' . self::GENERATED ) ),
			'manifest no one points to'   => array( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened() ) ), Status::Review, Confidence::Low, array( 'ingredient ' . self::GENERATED ) ),
			'v3 ingredient own DST'       => array( C::store( C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', null, C::C2PA_DST . 'trainedAlgorithmicData' ) ) ) ), Status::Generated, Confidence::Medium, array( 'parent_of ' . C::C2PA_DST . 'trainedAlgorithmicData' ) ),
			'v1 ingredient, json'         => array( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened( C::superbox( 'json', 'c2pa.ingredient', C::box( 'json', '{"relationship":"parentOf","c2pa_manifest":{"url":"self#jumbf=c2pa/urn:c2pa:parent"}}' ) ) ) ) ), Status::Generated, Confidence::Medium, array( $generated ) ),
			'active wins over ingredient' => array( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::actions( self::EDITED ), C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) ) ), Status::Edited, Confidence::High, array( 'active ' . self::EDITED, $generated ) ),
			'reference loop'              => array( C::store( $capture, $loop_a, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', 'urn:c2pa:loop' ) ) ) ), Status::NoMarker, Confidence::Low, array( 'ingredient ' . self::CAPTURE ) ),
		);
	}

	/**
	 * Decision 10: the active manifest is told from its ingredients, and an
	 * ingredient's relationship sets what its AI Signal gives.
	 *
	 * @dataProvider ingredients
	 *
	 * @param string     $store      Manifest store.
	 * @param Status     $status     Expected status.
	 * @param Confidence $confidence Expected confidence of the deciding rule.
	 * @param string[]   $signals    Expected Digital Source Type Signals.
	 */
	public function test_ingredients_follow_their_relationship( string $store, Status $status, Confidence $confidence, array $signals ): void {
		$result = self::detect( F::png( F::chunk( 'caBX', $store ) ) );

		$this->assertSame( $status, $result->status );
		$this->assertEqualsCanonicalizing( $signals, self::signals( $result ) );
		$this->assertNull( $result->error );
		if ( Status::NoMarker !== $status ) {
			$this->assertSame( $confidence, StatusDerivation::derive( $result->signals, $result->signature_state )->confidence );
		}
	}

	public function test_a_brotli_compressed_manifest_is_present_unreadable_and_changes_nothing(): void {
		$alone    = self::detect( F::webp( F::riff_chunk( 'C2PA', C::store( C::compressed( 'urn:c2pa:z' ) ) ) ) );
		$with_xmp = self::detect( F::webp( F::riff_chunk( 'XMP ', F::xmp( 'trainedAlgorithmicMedia' ) ), F::riff_chunk( 'C2PA', C::store( C::compressed( 'urn:c2pa:z' ) ) ) ) );

		$this->assertSame( Status::NoMarker, $alone->status );
		$this->assertSame( C2paPresence::Embedded, $alone->c2pa_presence );
		$this->assertFalse( $alone->c2pa_readable );
		$this->assertNull( $alone->error );
		$this->assertSame( Status::Generated, $with_xmp->status );
		$this->assertFalse( $with_xmp->c2pa_readable );
	}

	public function test_an_ai_disclosure_is_kept_for_the_details_and_decides_nothing(): void {
		$disclosure = C::assertion(
			'c2pa.ai-disclosure',
			array(
				'modelType'           => 'diffusion',
				'humanOversightLevel' => 'reviewed',
			)
		);
		$result     = self::detect( F::png( F::chunk( 'caBX', C::store( C::manifest( 'urn:c2pa:a', array( C::actions( self::CAPTURE ), $disclosure ) ) ) ) ) );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( array( 'active modelType: diffusion; humanOversightLevel: reviewed' ), self::signals( $result, SignalKind::AiDisclosure ) );
	}

	public function test_a_signal_repeated_across_the_store_is_kept_once(): void {
		$disclosure = static fn( int $i ): string => C::assertion( 'c2pa.ai-disclosure__' . $i, array( 'modelType' => 'diffusion' ) );
		$actions    = array_fill(
			0,
			C2paParser::MAX_SIGNALS + 1,
			array(
				'action'            => 'c2pa.created',
				'digitalSourceType' => self::GENERATED,
			)
		);
		$repeated   = array_merge( array( C::assertion( 'c2pa.actions.v2', array( 'actions' => $actions ) ) ), array_map( $disclosure, range( 0, C2paParser::MAX_SIGNALS ) ) );
		$result     = self::detect( F::png( F::chunk( 'caBX', C::store( C::manifest( 'urn:c2pa:a', $repeated ), C::manifest( 'urn:c2pa:b', $repeated ) ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( array( 'active ' . self::GENERATED, 'ingredient ' . self::GENERATED ), self::signals( $result ) );
		$this->assertSame( array( 'active modelType: diffusion', 'ingredient modelType: diffusion' ), self::signals( $result, SignalKind::AiDisclosure ) );
	}

	public function test_a_cabx_chunk_with_a_bad_crc_is_present_unreadable_and_no_error(): void {
		$chunk  = F::chunk( 'caBX', C::store_with( self::GENERATED ) );
		$result = self::detect( F::png( substr( $chunk, 0, -1 ) . ( "\x00" === substr( $chunk, -1 ) ? "\x01" : "\x00" ) ) );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
		$this->assertFalse( $result->c2pa_readable );
		$this->assertSame( SignatureState::NotVerified, $result->signature_state );
		$this->assertNull( $result->error );
	}

	public function test_a_compressed_ingredient_makes_the_whole_store_unreadable_but_the_active_manifest_decides(): void {
		$store  = C::store( C::compressed( 'urn:c2pa:z' ), C::manifest( 'urn:c2pa:active', array( C::actions( self::GENERATED ), C::ingredient( 'parentOf', 'urn:c2pa:z' ) ) ) );
		$result = self::detect( F::png( F::chunk( 'caBX', $store ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
		$this->assertFalse( $result->c2pa_readable );
		$this->assertNull( $result->error );
	}

	public function test_a_known_claim_generator_alone_gives_review(): void {
		$store  = C::store( C::manifest( 'urn:c2pa:a', array( C::actions( null ) ), array( 'claim_generator_info' => array( 'name' => 'Adobe Firefly' ) ) ) );
		$result = self::detect( F::png( F::chunk( 'caBX', $store ) ) );

		$this->assertSame( Status::Review, $result->status );
		$this->assertSame( array( 'active Adobe Firefly' ), self::signals( $result, SignalKind::KnownGenerator ) );
		$this->assertSame( Container::C2pa, $result->signals[0]->container );
	}

	public function test_app11_segments_of_another_jumbf_box_are_ignored(): void {
		$other  = C::superbox( 'json', 'not c2pa', C::box( 'json', '{}' ) );
		$result = self::detect( F::jpeg( ...C::jpeg_segments( $other, 200, 7 ) ) );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( C2paPresence::None, $result->c2pa_presence );
		$this->assertSame( SignatureState::Unsigned, $result->signature_state );
	}

	/**
	 * Each case: hostile file carrying a C2PA store.
	 *
	 * @return array<string, array{string}>
	 */
	public static function damaged(): array {
		$store    = C::store_with( self::GENERATED );
		$segments = C::jpeg_segments( $store, 100 );
		$bad_cbor = C::store( C::manifest( 'urn:c2pa:a', array( C::superbox( 'cbor', 'c2pa.actions.v2', C::box( 'cbor', "\xBF\x61a\x01\xFF" ) ) ) ) );
		$deep     = C::store( C::manifest( 'urn:c2pa:a', array( C::superbox( 'cbor', 'c2pa.actions.v2', C::box( 'cbor', str_repeat( "\x81", 40 ) . "\x00" ) ) ) ) );
		$distinct = array_map(
			static fn( int $i ): array => array(
				'action'            => 'c2pa.created',
				'digitalSourceType' => 'x' . $i,
			),
			range( 0, C2paParser::MAX_SIGNALS )
		);
		$many     = C::store( C::manifest( 'urn:c2pa:a', array( C::assertion( 'c2pa.actions.v2', array( 'actions' => $distinct ) ) ) ) );
		$huge     = C::store( C::manifest( 'urn:c2pa:a', array( C::superbox( 'cbor', 'c2pa.actions.v2', C::box( 'cbor', "\x9B\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xFF" ) ) ) ) );

		return array(
			'truncated jumbf in png'      => array( F::png( F::chunk( 'caBX', substr( $store, 0, -30 ) ) ) ),
			'box length past its parent'  => array( F::webp( F::riff_chunk( 'C2PA', substr( $store, 0, 8 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $store, 12 ) ) ) ),
			'jpeg segment missing'        => array( F::jpeg( $segments[0], ...array_slice( $segments, 2 ) ) ),
			'jpeg segment repeated'       => array( F::jpeg( $segments[0], $segments[1], $segments[1], ...array_slice( $segments, 2 ) ) ),
			'jpeg last segment cut'       => array( F::jpeg( ...array_slice( $segments, 0, -1 ) ) ),
			'two manifest stores'         => array( F::png( F::chunk( 'caBX', $store ), F::chunk( 'caBX', $store ) ) ),
			'indefinite-length cbor'      => array( F::png( F::chunk( 'caBX', $bad_cbor ) ) ),
			'cbor nested past the cap'    => array( F::png( F::chunk( 'caBX', $deep ) ) ),
			'cbor array longer than data' => array( F::png( F::chunk( 'caBX', $huge ) ) ),
			'store over the size cap'     => array( F::jpeg( C::jpeg_segments( pack( 'N', JumbfStore::MAX_STORE_LENGTH + 1 ) . substr( $store, 4 ) )[0] ) ),
			'more signals than the cap'   => array( F::png( F::chunk( 'caBX', $many ) ) ),
		);
	}

	/**
	 * A damaged store is C2PA present but unreadable, and with no other AI
	 * Signal the status is error: never no_marker.
	 *
	 * @dataProvider damaged
	 *
	 * @param string $bytes File content.
	 */
	public function test_a_damaged_store_is_an_error_with_c2pa_embedded( string $bytes ): void {
		$result = self::detect( $bytes );

		$this->assertSame( Status::Error, $result->status );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
		$this->assertFalse( $result->c2pa_readable );
		$this->assertSame( SignatureState::NotVerified, $result->signature_state );
		$this->assertNotNull( $result->error );
	}

	public function test_a_damaged_store_keeps_the_xmp_read_after_it(): void {
		$segments = C::jpeg_segments( C::store_with( self::CAPTURE ), 100 );
		$result   = self::detect( F::jpeg( $segments[0], F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ) ) );

		$this->assertSame( Status::Generated, $result->status );
		$this->assertStringStartsWith( PhpDetector::PARTIAL_READ, (string) $result->error );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
	}

	/**
	 * Photoshop-style XMP: a creator tool and dcterms:provenance, as an
	 * attribute (one value) or an rdf:Seq (several).
	 *
	 * @param string ...$provenance Values of dcterms:provenance.
	 */
	private static function provenance_xmp( string ...$provenance ): string {
		$ns = 'xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmp:CreatorTool="Adobe Photoshop 26.0"';
		if ( 1 === count( $provenance ) ) {
			return F::xmp_packet( $ns . ' dcterms:provenance="' . htmlspecialchars( $provenance[0], ENT_XML1 | ENT_QUOTES ) . '"', '' );
		}

		$items = implode( '', array_map( static fn( string $v ): string => '<rdf:li>' . htmlspecialchars( $v, ENT_XML1 ) . '</rdf:li>', $provenance ) );

		return F::xmp_packet( $ns, '<dcterms:provenance><rdf:Seq>' . $items . '</rdf:Seq></dcterms:provenance>' );
	}

	/**
	 * Each case: a file whose XMP references a remote manifest, with no store.
	 *
	 * @return array<string, array{string}>
	 */
	public static function remote_references(): array {
		$xmp = self::provenance_xmp( self::REMOTE );

		return array(
			'jpeg app1' => array( F::jpeg( F::jpeg_xmp( $xmp ) ) ),
			'png iTXt'  => array( F::png( F::itxt( 'XML:com.adobe.xmp', $xmp, false ) ) ),
			'webp XMP'  => array( F::webp( F::riff_chunk( 'XMP ', $xmp ) ) ),
		);
	}

	/**
	 * A Remote manifest reference is information only: kept, never verified,
	 * and the status stays no_marker.
	 *
	 * @dataProvider remote_references
	 *
	 * @param string $bytes File content.
	 */
	public function test_a_remote_manifest_reference_is_kept_and_changes_no_status( string $bytes ): void {
		$result = self::detect( $bytes );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( array(), self::signals( $result ) );
		$this->assertSame( C2paPresence::RemoteReference, $result->c2pa_presence );
		$this->assertSame( self::REMOTE, $result->remote_manifest_uri );
		$this->assertTrue( $result->c2pa_readable );
		$this->assertSame( SignatureState::NotVerified, $result->signature_state );
		$this->assertNull( $result->error );
	}

	/**
	 * Each case: store beside the reference, expected status, readable.
	 *
	 * @return array<string, array{string, Status, bool}>
	 */
	public static function stores_beside_a_reference(): array {
		return array(
			'intact store'     => array( C::store_with( self::GENERATED ), Status::Generated, true ),
			'damaged store'    => array( substr( C::store_with( self::GENERATED ), 0, -30 ), Status::Error, false ),
			'compressed store' => array( C::store( C::compressed( 'urn:c2pa:z' ) ), Status::NoMarker, false ),
		);
	}

	/**
	 * An embedded store always wins over a Remote manifest reference, even
	 * when it cannot be read (C2PA §14.5.2.1).
	 *
	 * @dataProvider stores_beside_a_reference
	 *
	 * @param string $store    Manifest store bytes.
	 * @param Status $status   Expected status.
	 * @param bool   $readable Expected readability.
	 */
	public function test_an_embedded_store_wins_over_a_remote_reference( string $store, Status $status, bool $readable ): void {
		$result = self::detect( F::png( F::itxt( 'XML:com.adobe.xmp', self::provenance_xmp( self::REMOTE ), false ), F::chunk( 'caBX', $store ) ) );

		$this->assertSame( $status, $result->status );
		$this->assertSame( C2paPresence::Embedded, $result->c2pa_presence );
		$this->assertSame( $readable, $result->c2pa_readable );
		$this->assertNull( $result->remote_manifest_uri );
		$this->assertSame( SignatureState::NotVerified, $result->signature_state );
	}

	/**
	 * Each case: a dcterms:provenance value that is not a Remote manifest reference.
	 *
	 * @return array<string, array{string}>
	 */
	public static function not_a_reference(): array {
		return array(
			'free text'        => array( 'Made by our studio' ),
			'http'             => array( 'http://cai-manifests.example.com/manifests/urn-c2pa-1' ),
			'https, 256 bytes' => array( 'https://example.com/' . str_repeat( 'a', 236 ) ),
		);
	}

	/**
	 * Anything but an absolute https URI of at most 255 bytes is ignored.
	 *
	 * @dataProvider not_a_reference
	 *
	 * @param string $value dcterms:provenance value.
	 */
	public function test_a_provenance_that_is_not_a_reference_is_ignored( string $value ): void {
		$result = self::detect( F::jpeg( F::jpeg_xmp( self::provenance_xmp( $value ) ) ) );

		$this->assertSame( Status::NoMarker, $result->status );
		$this->assertSame( C2paPresence::None, $result->c2pa_presence );
		$this->assertNull( $result->remote_manifest_uri );
		$this->assertSame( SignatureState::Unsigned, $result->signature_state );
	}

	public function test_the_first_valid_of_several_references_is_kept(): void {
		$second = 'https://other.example.com/manifests/2';
		$result = self::detect( F::jpeg( F::jpeg_xmp( self::provenance_xmp( 'http://example.com/1', self::REMOTE, $second ) ) ) );

		$this->assertSame( C2paPresence::RemoteReference, $result->c2pa_presence );
		$this->assertSame( self::REMOTE, $result->remote_manifest_uri );
	}
}
