<?php
/**
 * Builds C2PA manifest stores in code.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Tests\Fixtures;

/**
 * Byte-level builders for CBOR, JUMBF boxes, C2PA manifest stores and the
 * containers that embed them. Stores carry no real signature: the PHP
 * detector never checks it.
 */
final class C2paFixtures {

	public const C2PA_DST = 'http://c2pa.org/digitalsourcetype/';

	private const UUID_SUFFIX = "\x00\x11\x00\x10\x80\x00\x00\xAA\x00\x38\x9B\x71";

	private const BMFF_UUID = "\xD8\xFE\xC3\xD6\x1B\x0E\x48\x3C\x92\x97\x58\x28\x87\x7E\xC4\x81";

	/**
	 * Deterministic CBOR for a PHP value: int, string (as text), bool, null,
	 * list (array) or other array (map). An ArrayObject is the list or map it
	 * holds, written with an indefinite length.
	 *
	 * @param mixed $value Value.
	 */
	public static function cbor( mixed $value ): string {
		return match ( true ) {
			is_int( $value ) && $value >= 0 => self::head( 0, $value ),
			is_int( $value )                => self::head( 1, -1 - $value ),
			is_string( $value )             => self::head( 3, strlen( $value ) ) . $value,
			false === $value                => "\xF4",
			true === $value                 => "\xF5",
			$value instanceof \ArrayObject  => self::indefinite( $value->getArrayCopy() ),
			is_array( $value ) && array_is_list( $value ) => self::head( 4, count( $value ) ) . implode( '', array_map( array( self::class, 'cbor' ), $value ) ),
			is_array( $value )              => self::head( 5, count( $value ) ) . implode( '', array_map( static fn( $k, $v ) => self::cbor( (string) $k ) . self::cbor( $v ), array_keys( $value ), $value ) ),
			default                         => "\xF6",
		};
	}

	/**
	 * CBOR of indefinite length for a list or a map: the same items after an
	 * initial byte without a count, closed by a break code.
	 *
	 * @param array<mixed> $value List or map.
	 */
	private static function indefinite( array $value ): string {
		$list = array_is_list( $value );
		$body = substr( self::cbor( $value ), strlen( self::head( $list ? 4 : 5, count( $value ) ) ) );

		return ( $list ? "\x9F" : "\xBF" ) . $body . "\xFF";
	}

	/**
	 * A CBOR initial byte and argument.
	 *
	 * @param int $major    Major type.
	 * @param int $argument Argument.
	 */
	public static function head( int $major, int $argument ): string {
		$type = $major << 5;

		return match ( true ) {
			$argument < 24       => chr( $type | $argument ),
			$argument < 0x100    => chr( $type | 24 ) . chr( $argument ),
			$argument < 0x10000  => chr( $type | 25 ) . pack( 'n', $argument ),
			default              => chr( $type | 26 ) . pack( 'N', $argument ),
		};
	}

	/**
	 * A JUMBF box.
	 *
	 * @param string $type    Four-character type.
	 * @param string $payload Content.
	 */
	public static function box( string $type, string $payload ): string {
		return pack( 'N', 8 + strlen( $payload ) ) . $type . $payload;
	}

	/**
	 * A JUMBF superbox with a C2PA-form type UUID and a label.
	 *
	 * @param string $code     Four-character code of the type UUID.
	 * @param string $label    Label.
	 * @param string ...$boxes Children.
	 */
	public static function superbox( string $code, string $label, string ...$boxes ): string {
		return self::box( 'jumb', self::box( 'jumd', $code . self::UUID_SUFFIX . "\x03" . $label . "\x00" ) . implode( '', $boxes ) );
	}

	/**
	 * A CBOR assertion.
	 *
	 * @param string       $label Assertion label.
	 * @param array<mixed> $data  Content.
	 */
	public static function assertion( string $label, array $data ): string {
		return self::superbox( 'cbor', $label, self::box( 'cbor', self::cbor( $data ) ) );
	}

	/**
	 * A `c2pa.actions.v2` assertion with one action.
	 *
	 * @param string|null  $dst       Digital Source Type URI, or null for none.
	 * @param string       $action    Action name.
	 * @param array<mixed> $templates Templates.
	 */
	public static function actions( ?string $dst, string $action = 'c2pa.created', array $templates = array() ): string {
		$item = array( 'action' => $action );
		if ( null !== $dst ) {
			$item['digitalSourceType'] = $dst;
		}

		$data = array( 'actions' => array( $item ) );
		if ( $templates ) {
			$data['templates'] = $templates;
		}

		return self::assertion( 'c2pa.actions.v2', $data );
	}

	/**
	 * A `c2pa.ingredient.v3` assertion pointing to a manifest of the store, or
	 * carrying its own Digital Source Type.
	 *
	 * @param string      $relationship parentOf, componentOf or inputTo.
	 * @param string|null $manifest     Label of the ingredient's manifest.
	 * @param string|null $dst          Its own Digital Source Type.
	 * @param string      $label        Assertion label.
	 */
	public static function ingredient( string $relationship, ?string $manifest, ?string $dst = null, string $label = 'c2pa.ingredient.v3' ): string {
		$data = array(
			'relationship' => $relationship,
			'title'        => 'source.jpg',
		);
		if ( null !== $manifest ) {
			$data['activeManifest'] = array(
				'url' => 'self#jumbf=/c2pa/' . $manifest,
				'alg' => 'sha256',
			);
		}
		if ( null !== $dst ) {
			$data['digitalSourceType'] = $dst;
		}

		return self::assertion( $label, $data );
	}

	/**
	 * A manifest with its assertion store, claim and a dummy signature.
	 *
	 * @param string       $label      Manifest label (URN).
	 * @param string[]     $assertions Assertion superboxes.
	 * @param array<mixed> $claim      Claim map.
	 * @param string       $code       c2ma, c2md or c2um.
	 */
	public static function manifest( string $label, array $assertions, array $claim = array(), string $code = 'c2ma' ): string {
		$claim += array(
			'instanceID'           => 'xmp:iid:1',
			'claim_generator_info' => array( 'name' => 'Test Tool' ),
		);

		return self::superbox(
			$code,
			$label,
			self::superbox( 'c2as', 'c2pa.assertions', ...$assertions ),
			self::superbox( 'c2cl', 'c2pa.claim.v2', self::box( 'cbor', self::cbor( $claim ) ) ),
			self::superbox( 'c2cs', 'c2pa.signature', self::box( 'cbor', self::cbor( array( 'not a real signature' ) ) ) )
		);
	}

	/**
	 * A Brotli-compressed manifest (the bytes are not real Brotli: never read).
	 *
	 * @param string $label Manifest label.
	 */
	public static function compressed( string $label ): string {
		return self::superbox( 'c2cm', $label, self::box( 'brob', "\x8B\x02\x80hello\x03" ) );
	}

	/**
	 * A manifest store.
	 *
	 * @param string ...$manifests Manifest superboxes, the active one last.
	 */
	public static function store( string ...$manifests ): string {
		return self::superbox( 'c2pa', 'c2pa', ...$manifests );
	}

	/**
	 * A store whose active manifest declares $dst on c2pa.created.
	 *
	 * @param string $dst Digital Source Type URI.
	 */
	public static function store_with( string $dst ): string {
		return self::store( self::manifest( 'urn:c2pa:active', array( self::actions( $dst ) ) ) );
	}

	/**
	 * JPEG APP11 segments carrying $store, split into parts of $part bytes.
	 *
	 * @param string $store    Manifest store.
	 * @param int    $part     Box bytes per segment after the first header.
	 * @param int    $instance Box instance number.
	 * @return list<string>
	 */
	public static function jpeg_segments( string $store, int $part = 200, int $instance = 0x0211 ): array {
		$header   = substr( $store, 0, 8 );
		$body     = substr( $store, 8 );
		$segments = array();
		foreach ( str_split( $body, max( 1, $part ) ) as $i => $piece ) {
			$segments[] = FixtureFactory::segment( 0xEB, 'JP' . pack( 'nN', $instance, $i + 1 ) . $header . $piece );
		}

		return $segments;
	}

	/**
	 * An ISOBMFF C2PA `uuid` box.
	 *
	 * @param string $store   Manifest store.
	 * @param string $purpose manifest, original or update.
	 */
	public static function bmff_box( string $store, string $purpose = 'manifest' ): string {
		$merkle = 'update' === $purpose ? '' : pack( 'J', 0 );

		return FixtureFactory::box( 'uuid', self::BMFF_UUID . "\x00\x00\x00\x00" . $purpose . "\x00" . $merkle . $store . "\x00\x00" );
	}
}
