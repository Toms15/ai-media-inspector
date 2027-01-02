<?php

declare(strict_types=1);

namespace Imprinta\Tests\Integration;

use Imprinta\Domain\ManualChoice;
use Imprinta\Storage\AnalysisRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The public function, filter and action of the Manual choice.
 */
final class ManualChoiceTest extends WP_UnitTestCase {

	/**
	 * Stored Manual choices.
	 *
	 * @var AnalysisRepository
	 */
	private AnalysisRepository $repository;

	/**
	 * An image attachment.
	 *
	 * @var int
	 */
	private int $image;

	/**
	 * Who makes the choice; not the current user.
	 *
	 * @var int
	 */
	private int $user;

	public function set_up(): void {
		parent::set_up();
		$this->repository = new AnalysisRepository();
		$this->image      = self::factory()->attachment->create_object(
			array(
				'file'           => 'photo.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$this->user       = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	public function test_the_function_records_the_choice_for_the_given_user(): void {
		$this->assertTrue( imprinta_set_manual_choice( $this->image, 'not_ai', $this->user ) );

		$record = $this->repository->manual_choice( $this->image );
		$this->assertSame( ManualChoice::NotAi, $record->choice );
		$this->assertSame( $this->user, $record->user_id );
		$this->assertNotNull( $record->made_at );
		$this->assertSame( 'not_ai', imprinta_get_status( $this->image ) );
	}

	public function test_the_function_returns_an_error_for_invalid_input_and_stores_nothing(): void {
		$post = self::factory()->post->create();

		$this->assert_error( 'imprinta_invalid_attachment', imprinta_set_manual_choice( $post, 'edited', $this->user ) );
		$this->assert_error( 'imprinta_invalid_choice', imprinta_set_manual_choice( $this->image, 'human', $this->user ) );
		$this->assert_error( 'imprinta_invalid_user', imprinta_set_manual_choice( $this->image, 'edited', 0 ) );
		$this->assert_error( 'imprinta_invalid_user', imprinta_set_manual_choice( $this->image, 'edited', 999999 ) );
		$this->assert_error( 'imprinta_invalid_context', imprinta_set_manual_choice( $this->image, 'edited', $this->user, array( 'reason' => array() ) ) );

		$this->assertSame( array(), $this->stored( $post ) );
		$this->assertSame( array(), $this->stored( $this->image ) );
	}

	public function test_the_filter_refuses_a_save_with_an_error_the_caller_receives(): void {
		imprinta_set_manual_choice( $this->image, 'generated', $this->user );
		$before  = $this->stored( $this->image );
		$context = array( 'reason' => 'Shot on film' );
		$other   = self::factory()->user->create();
		$saved   = did_action( 'imprinta_manual_choice_saved' );
		$seen    = array();
		$refusal = new WP_Error( 'my_plugin_reason', 'Give a longer reason.' );
		$filter  = static function ( mixed ...$args ) use ( &$seen, $refusal ): WP_Error {
			$seen = $args;

			return $refusal;
		};
		add_filter( 'imprinta_allow_manual_choice', $filter, 10, 6 );

		$this->assertSame( $refusal, imprinta_set_manual_choice( $this->image, 'not_ai', $other, $context ) );

		[ $allowed, $id, $choice, $earlier, $user, $values ] = $seen;
		$this->assertTrue( $allowed );
		$this->assertSame( array( $this->image, 'not_ai', $other, $context ), array( $id, $choice, $user, $values ) );
		$this->assertSame( array( 'generated', $this->user ), array( $earlier['choice'], $earlier['user_id'] ) );
		$this->assertSame( $before, $this->stored( $this->image ), 'Nothing is stored.' );
		$this->assertSame( $saved, did_action( 'imprinta_manual_choice_saved' ), 'Nobody is told of a save.' );
	}

	public function test_a_filter_result_other_than_true_refuses_too(): void {
		foreach ( array( '__return_false', '__return_null', static fn(): WP_Error => new WP_Error() ) as $callback ) {
			add_filter( 'imprinta_allow_manual_choice', $callback );
			$this->assert_error( 'imprinta_manual_choice_refused', imprinta_set_manual_choice( $this->image, 'edited', $this->user ) );
			remove_filter( 'imprinta_allow_manual_choice', $callback );
		}

		$this->assertSame( array(), $this->stored( $this->image ) );
	}

	public function test_the_action_tells_the_choice_the_earlier_record_the_user_and_the_time(): void {
		$context = array( 'reason' => 'Shot on film' );
		$calls   = array();
		add_action(
			'imprinta_manual_choice_saved',
			function ( mixed ...$args ) use ( &$calls ): void {
				$calls[] = array( ...$args, $this->repository->manual_choice( $this->image ) );
			},
			10,
			6
		);
		$other = self::factory()->user->create();

		imprinta_set_manual_choice( $this->image, 'generated', $this->user );
		imprinta_set_manual_choice( $this->image, 'not_ai', $other, $context );

		$this->assertCount( 2, $calls );
		[ $id, $choice, $earlier, $user, $made_at, $values, $stored ] = $calls[0];
		$this->assertSame( array( $this->image, 'generated', $this->user, array() ), array( $id, $choice, $user, $values ) );
		$this->assertSame(
			array(
				'choice'  => 'auto',
				'user_id' => null,
				'made_at' => null,
			),
			$earlier,
			'No choice was made before.'
		);
		$this->assertSame( ManualChoice::Generated, $stored->choice, 'Already stored when the action fires.' );
		$this->assertEquals( $stored->made_at, $made_at );

		[ , $choice, $earlier, $user, , $values ] = $calls[1];
		$this->assertSame( array( 'not_ai', $other, $context ), array( $choice, $user, $values ) );
		$this->assertSame( array( 'generated', $this->user ), array( $earlier['choice'], $earlier['user_id'] ) );
		$this->assertEquals( $made_at, $earlier['made_at'] );

		$this->assertStringNotContainsString( 'Shot on film', (string) wp_json_encode( get_post_meta( $this->image ) ), 'The context is never stored.' );
	}

	public function test_the_rest_route_passes_the_context_and_returns_the_refusal(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		add_filter(
			'imprinta_allow_manual_choice',
			static fn( bool|WP_Error $allowed, int $id, string $choice, array $earlier, int $user, array $context ): bool|WP_Error => '' === ( $context['reason'] ?? '' ) ? new WP_Error( 'my_plugin_reason', 'Give a reason.' ) : $allowed,
			10,
			6
		);

		$refused = $this->post( array( 'choice' => 'not_ai' ) );
		$this->assertSame( 422, $refused->get_status(), 'A refusal is not a server error.' );
		$this->assertSame( array( 'my_plugin_reason', 'Give a reason.' ), array( $refused->get_data()['code'], $refused->get_data()['message'] ) );
		$this->assertSame( array(), $this->stored( $this->image ) );

		foreach ( array( 'text', array( 'a list' ), array( 'reason' => array( 'nested' ) ) ) as $bad ) {
			$this->assertSame(
				400,
				$this->post(
					array(
						'choice'  => 'not_ai',
						'context' => $bad,
					)
				)->get_status()
			);
		}
		$this->assertSame( array(), $this->stored( $this->image ) );

		$saved = $this->post(
			array(
				'choice'  => 'not_ai',
				'context' => array( 'reason' => 'Shot on film' ),
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( $admin, $this->repository->manual_choice( $this->image )->user_id );
	}

	public function test_an_invalid_context_error_names_the_key_and_why(): void {
		$errors = array(
			'"my_ids" must be'           => array( 'my_ids', array( 'my_ids' => array( 1 ) ) ),
			'"my_reason" is too long'    => array( 'my_reason', array( 'my_reason' => str_repeat( 'x', 8193 ) ) ),
			'"my_reason" is not valid'   => array( 'my_reason', array( 'my_reason' => "\xE9" ) ),
			'"My reason" is not a valid' => array( 'My reason', array( 'My reason' => 'x' ) ),
			'Too many details'           => array( '', array_fill_keys( array_map( static fn( int $n ): string => "k$n", range( 1, 21 ) ), 1 ) ),
		);

		foreach ( $errors as $text => [ $key, $context ] ) {
			$error = $this->assert_error( 'imprinta_invalid_context', imprinta_set_manual_choice( $this->image, 'edited', $this->user, $context ) );
			$this->assertStringContainsString( $text, $error->get_error_message() );
			$this->assertSame( $key, $error->get_error_data()['key'] );
		}
	}

	public function test_the_rest_route_keeps_only_an_error_status_a_refusal_carries(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$status = null;
		add_filter(
			'imprinta_allow_manual_choice',
			static function () use ( &$status ): WP_Error {
				return new WP_Error(
					'my_plugin_locked',
					'Locked.',
					array(
						'status' => $status,
						'by'     => 'Ada',
					)
				);
			}
		);

		foreach ( array( array( 423, 423 ), array( '400', 400 ), array( 599, 599 ), array( 200, 422 ), array( 399, 422 ), array( 600, 422 ), array( 'locked', 422 ) ) as [ $status, $sent ] ) {
			$response = $this->post( array( 'choice' => 'edited' ) );

			$this->assertSame( $sent, $response->get_status(), "Status $status" );
			$this->assertSame( array( $sent, 'Ada' ), array( (int) $response->get_data()['data']['status'], $response->get_data()['data']['by'] ) );
		}
	}

	/**
	 * Sends a Manual choice to the REST route.
	 *
	 * @param array<string, mixed> $body Body.
	 */
	private function post( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/imprinta/v1/attachments/' . $this->image . '/manual-choice' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Asserts an error with this code and a message, and returns it.
	 *
	 * @param string $code   Error code.
	 * @param mixed  $result What the function returned.
	 */
	private function assert_error( string $code, mixed $result ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertNotSame( '', $result->get_error_message() );

		return $result;
	}

	/**
	 * The Manual choice post meta of a post.
	 *
	 * @param int $id Post ID.
	 * @return array<string, mixed>
	 */
	private function stored( int $id ): array {
		return array_filter( (array) get_post_meta( $id ), static fn( string $key ): bool => str_starts_with( $key, AnalysisRepository::MANUAL_CHOICE ), ARRAY_FILTER_USE_KEY );
	}
}
