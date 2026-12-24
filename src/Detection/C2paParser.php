<?php
/**
 * C2PA manifest store parser.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Detection;

use AiMediaInspector\Domain\BoundedText;
use AiMediaInspector\Domain\Confidence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Scope;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the Digital Source Types, AI disclosures, claim generator, software
 * agents and declared watermarks of one C2PA manifest store, telling the
 * active manifest from its ingredients (decision 10 in #1, docs/adr/0009-c2pa-reading-rules.md).
 *
 * The active manifest is the last one in the store. Its actions give Signals
 * of Scope Active. Each of its ingredient assertions gives a Scope from its
 * relationship: its own `digitalSourceType` (v3), and the actions of the
 * manifest it points to, which is then walked the same way. Manifests no
 * ingredient reaches are ingredients whose relationship cannot be told.
 * The signature is never checked here.
 */
final class C2paParser {

	/**
	 * Longest ingredient chain followed from the active manifest.
	 */
	private const MAX_CHAIN = 8;

	/**
	 * Most distinct Signals kept from one store. Going over it is damage, not
	 * a cut: dropping a Signal could change the status.
	 */
	public const MAX_SIGNALS = 64;

	/**
	 * Most actions of the active manifest whose software agent is read. Going
	 * over it is a cut, not damage: a name gives `review` at most (ADR 0016).
	 */
	public const MAX_AGENT_ACTIONS = 64;

	/**
	 * Most soft bindings of the active manifest read. Going over it is a cut,
	 * not damage: a Declared watermark is information only (ADR 0016).
	 */
	public const MAX_SOFT_BINDINGS = 16;

	/**
	 * Deepest JSON nesting decoded from a JSON assertion.
	 */
	private const MAX_JSON_DEPTH = 32;

	/**
	 * Manifests of the store.
	 *
	 * @var list<array{label: string, kind: string, claim: array{string, string}|null, assertions: list<array{string, string, string}>}>
	 */
	private array $manifests;

	/**
	 * Indexes of the manifests already read.
	 *
	 * @var array<int, true>
	 */
	private array $visited = array();

	/**
	 * Signals found so far.
	 *
	 * @var list<Signal>
	 */
	private array $signals = array();

	/**
	 * Signals already kept, by kind, Scope and value.
	 *
	 * @var array<string, true>
	 */
	private array $seen = array();

	/**
	 * Software agents of the active manifest's actions, as keys.
	 *
	 * @var array<array-key, true>
	 */
	private array $agents = array();

	/**
	 * Actions already looked at for a software agent.
	 *
	 * @var int
	 */
	private int $agent_actions = 0;

	/**
	 * What the active manifest says about watermarks.
	 *
	 * @var DeclaredWatermarks
	 */
	private DeclaredWatermarks $watermarks;

	/**
	 * Soft bindings already looked at.
	 *
	 * @var int
	 */
	private int $soft_bindings = 0;

	/**
	 * Builds a parser over a split store.
	 *
	 * @param JumbfStore $store Manifest store.
	 */
	private function __construct( JumbfStore $store ) {
		$this->manifests  = $store->manifests;
		$this->watermarks = new DeclaredWatermarks();
	}

	/**
	 * What the store at $data says.
	 *
	 * @param string $data Manifest store bytes (untrusted).
	 *
	 * @throws UnreadableFile When a box or an assertion is false, truncated or over a cap.
	 */
	public static function parse( string $data ): C2paFacts {
		return ( new self( JumbfStore::parse( $data ) ) )->facts();
	}

	/**
	 * Walks the store from its active manifest.
	 *
	 * @throws UnreadableFile When an assertion is malformed.
	 */
	private function facts(): C2paFacts {
		$readable = ! in_array( 'compressed', array_column( $this->manifests, 'kind' ), true );
		$active   = array_key_last( $this->manifests );

		// No manifest, or an active one that cannot be read: present, nothing to tell.
		if ( null === $active || 'compressed' === $this->manifests[ $active ]['kind'] ) {
			return new C2paFacts( array(), null, $readable );
		}

		$this->visited[ $active ] = true;
		$this->read_manifest( $active, Scope::Active, 0 );

		foreach ( $this->manifests as $index => $manifest ) {
			if ( ! isset( $this->visited[ $index ] ) && 'compressed' !== $manifest['kind'] ) {
				$this->own_signals( $index, Scope::Ingredient );
			}
		}

		return new C2paFacts( $this->signals, self::generator( $this->manifests[ $active ]['claim'] ), $readable, array_map( 'strval', array_keys( $this->agents ) ), $this->watermarks->algorithms() );
	}

	/**
	 * Records the Signals of one manifest and follows its ingredients.
	 *
	 * @param int   $index Manifest index.
	 * @param Scope $scope Scope of what this manifest says about the file.
	 * @param int   $depth Ingredient links followed to reach it.
	 *
	 * @throws UnreadableFile When an assertion is malformed.
	 */
	private function read_manifest( int $index, Scope $scope, int $depth ): void {
		$this->own_signals( $index, $scope );

		foreach ( $this->manifests[ $index ]['assertions'] as [ $label, $type, $bytes ] ) {
			if ( ! in_array( self::base_label( $label ), array( 'c2pa.ingredient', 'c2pa.ingredient.v2', 'c2pa.ingredient.v3' ), true ) ) {
				continue;
			}

			$ingredient = self::decode( $type, $bytes );
			$relation   = self::combine( $scope, $ingredient['relationship'] ?? null );

			if ( isset( $ingredient['digitalSourceType'] ) && is_string( $ingredient['digitalSourceType'] ) ) {
				$this->add( self::source_type( $ingredient['digitalSourceType'], $relation ) );
			}

			$target = $this->resolve( $ingredient['activeManifest'] ?? $ingredient['c2pa_manifest'] ?? null );
			unset( $ingredient ); // Freed before the next box is decoded, here or down the chain: each may take all the memory its caps allow.
			if ( null !== $target && ! isset( $this->visited[ $target ] ) && $depth < self::MAX_CHAIN && 'compressed' !== $this->manifests[ $target ]['kind'] ) {
				$this->visited[ $target ] = true;
				$this->read_manifest( $target, $relation, $depth + 1 );
			}
		}
	}

	/**
	 * Records the Digital Source Types in a manifest's actions and its AI
	 * disclosures, with $scope, and the active manifest's software agents and
	 * declared watermarks.
	 *
	 * @param int   $index Manifest index.
	 * @param Scope $scope Scope of what this manifest says about the file.
	 *
	 * @throws UnreadableFile When an assertion is malformed.
	 */
	private function own_signals( int $index, Scope $scope ): void {
		foreach ( $this->manifests[ $index ]['assertions'] as [ $label, $type, $bytes ] ) {
			$base = self::base_label( $label );

			if ( 'c2pa.actions' === $base || 'c2pa.actions.v2' === $base ) {
				$actions = self::decode( $type, $bytes );
				foreach ( self::action_source_types( $actions ) as $value ) {
					$this->add( self::source_type( $value, $scope ) );
				}
				if ( Scope::Active === $scope ) {
					$this->read_agents( $actions );
					foreach ( self::maps( $actions['actions'] ?? null ) as $action ) {
						$this->watermarks->action( $action['action'] ?? null );
					}
				}
				unset( $actions, $action ); // Freed before the next box is decoded, as in read_manifest().
			} elseif ( 'c2pa.soft-binding' === $base && Scope::Active === $scope ) {
				$this->read_soft_binding( $type, $bytes );
			} elseif ( 'c2pa.ai-disclosure' === $base || 'c2pa.ai-disclosure.ingredient' === $base ) {
				$disclosure = self::decode( $type, $bytes );
				$about      = 'c2pa.ai-disclosure' === $base ? $scope : Scope::Ingredient;
				$this->add( new Signal( SignalKind::AiDisclosure, self::disclosure( $disclosure ), Container::C2pa, Confidence::Low, $about ) );
				unset( $disclosure );
			}
		}
	}

	/**
	 * Keeps the `softwareAgent` of the actions: a string (v1) or a map with a
	 * name and maybe a version (v2). Any other type is skipped. Each value is
	 * cut to what KnownGenerators matches.
	 *
	 * @param array<mixed> $actions Decoded actions assertion of the active manifest.
	 */
	private function read_agents( array $actions ): void {
		foreach ( self::maps( $actions['actions'] ?? null ) as $action ) {
			if ( ++$this->agent_actions > self::MAX_AGENT_ACTIONS ) {
				return;
			}

			$agent = $action['softwareAgent'] ?? null;
			$agent = is_string( $agent ) ? trim( $agent ) : self::name_and_version( $agent );
			if ( null !== $agent && '' !== $agent ) {
				$this->agents[ BoundedText::cut( $agent, KnownGenerators::MAX_FIELD_LENGTH ) ] = true;
			}
		}
	}

	/**
	 * Notes the algorithm of a soft binding. One that cannot be read, or is
	 * over the cap, is only noted as such: information only must not turn a
	 * readable file into `error`.
	 *
	 * @param string $type  Content type.
	 * @param string $bytes Content.
	 */
	private function read_soft_binding( string $type, string $bytes ): void {
		if ( ++$this->soft_bindings > self::MAX_SOFT_BINDINGS ) {
			$this->watermarks->unread_soft_binding();
			return;
		}

		try {
			$this->watermarks->soft_binding( self::decode( $type, $bytes )['alg'] ?? null );
		} catch ( UnreadableFile ) {
			$this->watermarks->unread_soft_binding();
		}
	}

	/**
	 * Keeps a Signal unless the store already gave the same kind, Scope and
	 * value.
	 *
	 * @param Signal $signal Signal read from the store.
	 *
	 * @throws UnreadableFile When the store gives more distinct Signals than MAX_SIGNALS.
	 */
	private function add( Signal $signal ): void {
		$key = $signal->kind->value . "\x00" . $signal->scope->value . "\x00" . $signal->value;
		if ( isset( $this->seen[ $key ] ) ) {
			return;
		}

		if ( count( $this->signals ) >= self::MAX_SIGNALS ) {
			throw new UnreadableFile( 'The C2PA manifest store has more signals than the analysis limit.' );
		}

		$this->seen[ $key ] = true;
		$this->signals[]    = $signal;
	}

	/**
	 * The Digital Source Type of each action, its own or, failing that, the
	 * one a template gives it: the last template naming its action, else the
	 * `*` template (C2PA §16.4.1.6.1).
	 *
	 * @param array<mixed> $actions Decoded actions assertion.
	 * @return list<string>
	 */
	private static function action_source_types( array $actions ): array {
		$fallback = array();
		foreach ( self::maps( $actions['templates'] ?? null ) as $template ) {
			if ( isset( $template['action'], $template['digitalSourceType'] ) && is_string( $template['action'] ) && is_string( $template['digitalSourceType'] ) ) {
				$fallback[ $template['action'] ] = $template['digitalSourceType'];
			}
		}

		$values = array();
		foreach ( self::maps( $actions['actions'] ?? null ) as $action ) {
			$name  = is_string( $action['action'] ?? null ) ? $action['action'] : '';
			$value = $action['digitalSourceType'] ?? $fallback[ $name ] ?? $fallback['*'] ?? null;
			if ( is_string( $value ) ) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/**
	 * The manifest index a hashed URI points to, or null when it points
	 * nowhere in this store or to a label two manifests share. Only
	 * `self#jumbf=` URIs are resolved, and never over the network.
	 *
	 * @param mixed $reference Hashed URI map from an ingredient assertion.
	 */
	private function resolve( mixed $reference ): ?int {
		$url = is_array( $reference ) && is_string( $reference['url'] ?? null ) ? $reference['url'] : '';
		if ( ! str_starts_with( $url, 'self#jumbf=' ) ) {
			return null;
		}

		$path = explode( '/', ltrim( substr( $url, strlen( 'self#jumbf=' ) ), '/' ) );
		if ( 'c2pa' !== $path[0] || ! isset( $path[1] ) ) {
			return null;
		}

		$found = array_keys( array_column( $this->manifests, 'label' ), $path[1], true );

		return 1 === count( $found ) ? $found[0] : null;
	}

	/**
	 * The claim generator: `claim_generator_info` name and version (v2), or
	 * the v1 `claim_generator` string, or the name in its info list.
	 *
	 * @param array{string, string}|null $claim Claim content type and bytes.
	 *
	 * @throws UnreadableFile When the claim is malformed.
	 */
	private static function generator( ?array $claim ): ?string {
		if ( null === $claim ) {
			return null;
		}

		$map = self::decode( $claim[0], $claim[1], true );
		if ( is_string( $map['claim_generator'] ?? null ) && '' !== trim( $map['claim_generator'] ) ) {
			return trim( $map['claim_generator'] );
		}

		$info = $map['claim_generator_info'] ?? null;

		return self::name_and_version( is_array( $info ) && array_is_list( $info ) ? ( $info[0] ?? null ) : $info );
	}

	/**
	 * The name in a generator-info map, with its version when it has one; null
	 * without a name.
	 *
	 * @param mixed $info Decoded generator-info map.
	 */
	private static function name_and_version( mixed $info ): ?string {
		if ( ! is_array( $info ) || ! is_string( $info['name'] ?? null ) || '' === trim( $info['name'] ) ) {
			return null;
		}

		$version = is_string( $info['version'] ?? null ) ? ' ' . $info['version'] : '';

		return trim( $info['name'] . $version );
	}

	/**
	 * A short description of an AI disclosure for the technical details: its
	 * text fields that describe the model and oversight, or "present".
	 *
	 * @param array<mixed> $disclosure Decoded assertion.
	 */
	private static function disclosure( array $disclosure ): string {
		$parts = array();
		foreach ( array( 'modelType', 'humanOversightLevel' ) as $key ) {
			if ( is_string( $disclosure[ $key ] ?? null ) ) {
				$parts[] = $key . ': ' . $disclosure[ $key ];
			}
		}

		return $parts ? implode( '; ', $parts ) : 'present';
	}

	/**
	 * The Scope of an ingredient of a manifest whose own Scope is $parent:
	 * a parent's parent is still a parent; anything placed along the way
	 * makes a component; an unknown relationship anywhere cannot be told.
	 *
	 * @param Scope $outer        Scope of the manifest holding the ingredient.
	 * @param mixed $relationship Ingredient `relationship` value.
	 */
	private static function combine( Scope $outer, mixed $relationship ): Scope {
		$own = match ( $relationship ) {
			'parentOf'    => Scope::ParentOf,
			'componentOf' => Scope::ComponentOf,
			default       => Scope::Ingredient,
		};

		return match ( $outer ) {
			Scope::Active, Scope::ParentOf => $own,
			Scope::ComponentOf             => Scope::Ingredient === $own ? Scope::Ingredient : Scope::ComponentOf,
			Scope::Ingredient              => Scope::Ingredient,
		};
	}

	/**
	 * A Digital Source Type Signal read from C2PA.
	 *
	 * @param string $value Raw value.
	 * @param Scope  $scope Active or ingredient.
	 */
	private static function source_type( string $value, Scope $scope ): Signal {
		return new Signal( SignalKind::DigitalSourceType, $value, Container::C2pa, Confidence::High, $scope );
	}

	/**
	 * An assertion label without its `__N` instance suffix (C2PA §8.4).
	 *
	 * @param string $label Assertion label.
	 */
	private static function base_label( string $label ): string {
		return (string) preg_replace( '/__\d+$/', '', $label );
	}

	/**
	 * The maps in a decoded list, or among the values of a map whatever its
	 * keys (a deliberate exception, ADR 0009), skipping anything else.
	 *
	 * @param mixed $value Decoded value.
	 * @return list<array<mixed>>
	 */
	private static function maps( mixed $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
	}

	/**
	 * The JSON with Cbor::MAP_MARK added to every object whose first key is
	 * "0", the only ones json_decode() can turn into what PHP takes for a list.
	 * Inside a string the quotes are escaped, so valid JSON has this pattern
	 * only at the start of an object; malformed JSON stays malformed.
	 *
	 * Only for the claim, whose maps are read by named keys alone: the mark is
	 * none of them, and the order of the keys does not count. An object that
	 * already has that key keeps its own value, moved to the front, and is no
	 * list either way. Not for actions and templates, where the order counts.
	 *
	 * @param string $json JSON bytes (untrusted).
	 */
	private static function mark_json_maps( string $json ): string {
		return preg_replace( '/\{(?=\s*+"(?:0|\\\\u0030)"\s*+:)/', '{"' . Cbor::MAP_MARK . '":null,', $json ) ?? $json;
	}

	/**
	 * A CBOR or JSON content box as a map (empty when it holds no map). Both
	 * encodings have the same cap on their items; those of JSON are counted
	 * before anything is added to it or decoded.
	 *
	 * @param string $type      `cbor` or `json`.
	 * @param string $bytes     Content.
	 * @param bool   $mark_maps Whether to mark the maps of JSON that PHP would take for lists (only for the claim, see mark_json_maps()).
	 * @return array<mixed>
	 *
	 * @throws UnreadableFile When the content is malformed or over the item cap.
	 */
	private static function decode( string $type, string $bytes, bool $mark_maps = false ): array {
		if ( 'cbor' === $type ) {
			$value = Cbor::decode( $bytes );
		} else {
			if ( JsonItems::exceed( $bytes, Cbor::MAX_ITEMS ) ) {
				throw new UnreadableFile( 'A C2PA JSON box is larger than the analysis limit.' );
			}

			$value = json_decode( $mark_maps ? self::mark_json_maps( $bytes ) : $bytes, true, self::MAX_JSON_DEPTH );
			if ( JSON_ERROR_NONE !== json_last_error() ) {
				throw new UnreadableFile( 'A C2PA JSON assertion is malformed.' );
			}
		}

		return is_array( $value ) ? $value : array();
	}
}
