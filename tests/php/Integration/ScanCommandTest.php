<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Integration;

use AiMediaInspector\Analysis\Analyzer;
use AiMediaInspector\Cli\ScanCommand;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\ScanScope;
use AiMediaInspector\Domain\ScanState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Plugin;
use AiMediaInspector\Scan\LibraryScanner;
use AiMediaInspector\Storage\AnalysisCodec;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\ScanJobStore;
use AiMediaInspector\Storage\ScanLock;
use RuntimeException;
use WP_UnitTestCase;

/**
 * `wp aimi scan`, called as a class: scopes, `--ids`, `--dry-run`, the
 * lock, and one site of a network (#10, ADR 0013).
 */
final class ScanCommandTest extends WP_UnitTestCase {

	use UploadsImages;

	public function set_up(): void {
		parent::set_up();
		delete_option( ScanJobStore::OPTION );
		self::lock()->clear();
	}

	public function tear_down(): void {
		$this->remove_uploads();
		parent::tear_down();
	}

	public function test_commands_are_registered_only_under_wp_cli(): void {
		// The command and its WpCliOutput are built only as the registrar's
		// argument, so a registrar never called proves none was built,
		// whatever other tests loaded before this one.
		Plugin::register_commands(
			false,
			function (): void {
				$this->fail( 'Outside WP-CLI no command is registered or built.' );
			},
			$this->scanner(),
			new AnalysisRepository()
		);

		$add = new class() {
			/**
			 * Commands added, by name.
			 *
			 * @var array<string, object>
			 */
			public array $added = array();

			/**
			 * Stands in for WP_CLI::add_command().
			 *
			 * @param string $name    Command name.
			 * @param object $command Command.
			 */
			public function __invoke( string $name, object $command ): void {
				$this->added[ $name ] = $command;
			}
		};

		Plugin::register_commands( true, $add, $this->scanner(), new AnalysisRepository() );
		$this->assertSame( array( 'aimi scan' ), array_keys( $add->added ) );
		$this->assertInstanceOf( ScanCommand::class, $add->added['aimi scan'] );
	}

	public function test_a_run_drives_the_stored_job_and_reports_per_status(): void {
		$this->upload( 'fresh.jpg' );
		$never   = $this->upload( 'never.jpg' );
		$changed = $this->upload( 'changed.jpg' );
		$throws  = $this->upload( 'throws.jpg' );
		$last    = $this->upload( 'last.jpg' );
		foreach ( AnalysisCodec::KEYS as $key ) {
			delete_post_meta( max( 1, $never ), $key );
		}
		file_put_contents( (string) get_attached_file( $changed ), self::jpeg( 'trainedAlgorithmicMedia' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The file changes behind WordPress.

		// One bad file (a storage plugin's filter, say) never stops the run.
		$explode = static function ( $file, $id ) use ( $throws ) {
			if ( $throws === $id ) {
				throw new RuntimeException( 'Broken storage plugin.' );
			}
			return $file;
		};
		add_filter( 'get_attached_file', $explode, 10, 2 );
		$out = $this->run_command( array(), 2 );
		remove_filter( 'get_attached_file', $explode );

		$this->assertNull( $out->code, $out->text() );
		$job = ( new ScanJobStore() )->get();
		$this->assertNotNull( $job, 'The run is the stored job the page shows.' );
		$this->assertSame( array( ScanScope::Pending, ScanState::Completed, $last ), array( $job->scope, $job->state, $job->cursor ) );
		$this->assertSame( array( 5, 2, 2, 1 ), array( $job->examined, $job->analysed, $job->skipped, $job->failed ) );
		$this->assertSame( 5, $out->ticks );
		$this->assertSame( 3, $out->batches, 'The caches are cleared after every batch (2 + 2 + 1).' );
		$this->assertSame( Status::Generated, ( new AnalysisRepository() )->detected_status( $changed ) );
		$this->assertNotNull( ( new AnalysisRepository() )->find( $never ) );

		$text = $out->text();
		$this->assertStringContainsString( 'line: Generated with AI: 1', $text );
		$this->assertStringContainsString( 'line: No marker found: 1', $text );
		$this->assertStringContainsString( 'No marker found does not prove an image is not AI-generated.', $text );
		$this->assertStringContainsString( 'success: Scan complete. Examined 5 of 5 images (100%). Analysed 2, up to date 2, could not be processed 1.', $text );
		$this->assertStringNotContainsString( 'Not AI', $text, 'No automatic status reads "not AI".' );
		$this->assertFalse( self::lock()->held_by_other( null ), 'The run releases the lock.' );
	}

	public function test_the_errors_scope_and_an_unknown_scope(): void {
		$this->upload( 'fine.jpg' );
		$this->upload( 'broken.jpg', self::CORRUPT );

		$out = $this->run_command( array( 'scope' => 'errors' ) );
		$job = ( new ScanJobStore() )->get();
		$this->assertNull( $out->code, $out->text() );
		$this->assertNotNull( $job );
		$this->assertSame( array( 1, 1, array( 'error' => 1 ) ), array( $job->examined, $job->analysed, $job->counts ) );
		$this->assertStringContainsString( 'line: Analysis error: 1', $out->text() );

		$out = $this->run_command( array( 'scope' => 'everything' ) );
		$this->assertSame( 1, $out->code );
		$this->assertStringContainsString( 'error: Unknown --scope.', $out->text() );
	}

	public function test_the_earlier_rules_scope_with_and_without_a_dry_run(): void {
		$this->upload( 'current.jpg' );
		$older = $this->upload( 'older.jpg' );
		update_post_meta( $older, AnalysisCodec::RULES_VERSION, '1.0' );

		$out = $this->run_command(
			array(
				'scope'   => 'earlier-rules',
				'dry-run' => true,
			)
		);
		$this->assertNull( $out->code, $out->text() );
		$this->assertSame( array( $older ), array_column( $out->rows, 'ID' ) );
		$this->assertSame( '1.0', get_post_meta( $older, AnalysisCodec::RULES_VERSION, true ), 'A dry run analyses nothing.' );

		$out = $this->run_command( array( 'scope' => 'earlier-rules' ) );
		$job = ( new ScanJobStore() )->get();
		$this->assertNull( $out->code, $out->text() );
		$this->assertSame( array( 1, 1 ), array( $job?->examined, $job?->analysed ) );
		$this->assertSame( PhpDetector::RULES_VERSION, get_post_meta( $older, AnalysisCodec::RULES_VERSION, true ) );
	}

	public function test_ids_are_validated_and_run_once_outside_the_stored_job(): void {
		$first  = $this->upload( 'first.jpg' );
		$second = $this->upload( 'second.jpg' );
		$pdf    = self::factory()->attachment->create_object(
			array(
				'file'           => 'doc.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);
		$post   = self::factory()->post->create();

		foreach ( array( "{$first},abc", '0', '-3', "{$first},,{$second}", '' ) as $bad ) {
			$out = $this->run_command( array( 'ids' => $bad ) );
			$this->assertSame( 1, $out->code, $bad );
			$this->assertStringContainsString( 'error: Invalid ID', $out->text(), $bad );
		}

		$out = $this->run_command( array( 'ids' => "{$first},{$pdf},{$post},999999" ) );
		$this->assertSame( 1, $out->code );
		$this->assertStringContainsString( "error: Not image attachments on this site: {$pdf}, {$post}, 999999.", $out->text() );
		$refused = ( new ScanJobStore() )->get();
		$this->assertNull( $refused, 'A refused run analyses nothing.' );

		// A stored job, finished on the page or by a run without --ids.
		$this->assertNull( $this->run_command( array( 'scope' => 'all' ) )->code );
		$stored = ( new ScanJobStore() )->get();
		$this->assertNotNull( $stored );

		// The default scope skips images whose Analysis is up to date.
		$out = $this->run_command( array( 'ids' => " {$second} " ) );
		$this->assertNull( $out->code, $out->text() );
		$this->assertStringContainsString( 'Analysed 0, up to date 1, could not be processed 0.', $out->text() );

		$out = $this->run_command(
			array(
				'ids'   => "{$second},{$first},{$second}",
				'scope' => 'all',
			),
			1
		);
		$this->assertNull( $out->code, $out->text() );
		$this->assertStringContainsString( 'success: Scan complete. Examined 2 of 2 images (100%). Analysed 2,', $out->text() );
		$this->assertSame( 2, $out->ticks );
		$this->assertSame( 2, $out->batches, 'The caches are cleared after every batch of a one-off run too.' );
		$this->assertEquals( $stored, ( new ScanJobStore() )->get(), 'A run on --ids leaves the stored job and its report alone.' );
		$this->assertFalse( self::lock()->held_by_other( null ) );
	}

	public function test_a_dry_run_lists_the_images_and_writes_nothing(): void {
		$this->upload( 'fresh.jpg' );
		$never = $this->upload( 'never.jpg' );
		foreach ( AnalysisCodec::KEYS as $key ) {
			delete_post_meta( max( 1, $never ), $key );
		}
		// A name set by an import or another plugin: no escape sequence reaches the terminal.
		update_post_meta( max( 1, $never ), '_wp_attached_file', "never\e[2J\u{9B}.jpg" );
		self::lock()->acquire( 'someone-else', LibraryScanner::LOCK_TTL );

		$writes = array();
		$watch  = static function ( $sql ) use ( &$writes ) {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) $sql ) ) {
				$writes[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		$out = $this->run_command( array( 'dry-run' => true ) );
		remove_filter( 'query', $watch );

		$this->assertNull( $out->code, $out->text() );
		$this->assertSame( array(), $writes, 'A dry run writes nothing, a lock included.' );
		$this->assertSame(
			array(
				array(
					'ID'     => $never,
					'file'   => 'never?[2J?.jpg',
					'status' => 'Not analysed yet',
				),
			),
			$out->rows
		);
		$this->assertStringContainsString( 'warning: A scan is in progress', $out->text() );
		$this->assertStringContainsString( 'success: Dry run: 1 image would be analysed. Nothing was analysed or saved.', $out->text() );
		$this->assertNull( ( new AnalysisRepository() )->find( $never ) );
		$this->assertTrue( self::lock()->held_by_other( null ), 'The other holder keeps its lock.' );

		$out = $this->run_command(
			array(
				'dry-run' => true,
				'scope'   => 'all',
				'ids'     => (string) $never,
			)
		);
		$this->assertSame( array( $never ), array_column( $out->rows, 'ID' ) );
	}

	public function test_the_lock_is_respected_and_released_on_every_exit(): void {
		$this->upload( 'one.jpg' );
		$image = $this->upload( 'two.jpg' );

		// A scan started on the page, running or paused, refuses both kinds of run.
		$this->scanner()->start( ScanScope::All, 'tab' );
		foreach ( array( array(), array( 'ids' => (string) $image ) ) as $options ) {
			$out = $this->run_command( $options );
			$this->assertSame( 1, $out->code );
			$this->assertStringContainsString( 'error: A scan is already in progress (running or paused). Resume or cancel it in Media > AI analysis first.', $out->text() );
		}
		$this->assertTrue( self::lock()->held_by_other( null ), 'The page keeps its lock.' );
		$this->scanner()->cancel();

		// Another holder (a one-off run elsewhere) with an unexpired lock.
		self::lock()->acquire( 'other', LibraryScanner::LOCK_TTL );
		foreach ( array( array(), array( 'ids' => (string) $image ) ) as $options ) {
			$out = $this->run_command( $options );
			$this->assertSame( 1, $out->code );
			$this->assertStringContainsString( 'error: The scan is being run from another window or by WP-CLI.', $out->text() );
		}
		self::lock()->clear();

		// A failure outside any one image stops the run: the job is paused, the lock freed.
		$fail = static function ( $sql ) {
			if ( str_contains( (string) $sql, 'ORDER BY p.ID ASC LIMIT' ) ) {
				throw new RuntimeException( "Database\e]0;x\x07 gone." );
			}
			return $sql;
		};
		add_filter( 'query', $fail );
		$out = $this->run_command( array() );
		remove_filter( 'query', $fail );

		$this->assertSame( 1, $out->code );
		$this->assertStringContainsString( "error: The scan stopped: Database?]0;x? gone.\nline: The scan is paused: resume it in Media > AI analysis.", $out->text() );
		$this->assertSame( ScanState::Paused, ( new ScanJobStore() )->get()?->state, 'The page can resume it.' );
		$this->assertFalse( self::lock()->held_by_other( null ) );
		$this->scanner()->cancel();

		// The same on a one-off run: the lock is freed when its batch fails.
		$calls = 0;
		$fail  = static function ( $sql ) use ( &$calls ) {
			if ( str_contains( (string) $sql, 'AND p.ID IN (' ) && 2 === ++$calls ) {
				throw new RuntimeException( 'Database gone.' );
			}
			return $sql;
		};
		add_filter( 'query', $fail );
		$out = $this->run_command( array( 'ids' => (string) $image ) );
		remove_filter( 'query', $fail );

		$this->assertSame( 1, $out->code, $out->text() );
		$this->assertFalse( self::lock()->held_by_other( null ) );
	}

	public function test_a_cancel_on_the_page_between_two_batches_is_reported_with_its_counts(): void {
		$this->upload( 'one.jpg' );
		$this->upload( 'two.jpg' );
		$this->upload( 'three.jpg' );

		$out           = new RecordingOutput();
		$out->on_batch = function (): void {
			$this->scanner()->cancel();
		};
		( new ScanCommand( $this->scanner(), new AnalysisRepository(), $out, 2 ) )( array(), array( 'scope' => 'all' ) );

		$this->assertSame( 1, $out->code );
		$this->assertStringContainsString( 'error: Scan cancelled. Examined 2 of 3 images (66%). Analysed 2,', $out->text() );
		$this->assertStringNotContainsString( 'not in a state', $out->text() );
		$this->assertFalse( self::lock()->held_by_other( null ) );
	}

	public function test_a_run_scans_only_the_site_it_runs_on(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$this->upload( 'main.jpg' );
		$site = self::factory()->blog->create();

		// `--url` makes WP-CLI load that site; switch_to_blog() stands in for it.
		switch_to_blog( $site );
		delete_option( ScanJobStore::OPTION );
		$image = $this->upload( 'site.jpg' );
		$out   = $this->run_command( array( 'scope' => 'all' ) );
		$job   = ( new ScanJobStore() )->get();
		restore_current_blog();

		$this->assertNull( $out->code, $out->text() );
		$this->assertNotNull( $job );
		$this->assertSame( array( 1, $image ), array( $job->examined, $job->cursor ), 'Only that site\'s images.' );
		$this->assertNull( ( new ScanJobStore() )->get(), 'The main site keeps no job.' );
	}

	/**
	 * Runs the command as WP-CLI would, with a recording output.
	 *
	 * @param array<string, mixed> $options Options.
	 * @param int                  $batch   Images per batch.
	 */
	private function run_command( array $options, int $batch = LibraryScanner::MAX_BATCH ): RecordingOutput {
		$out = new RecordingOutput();
		( new ScanCommand( $this->scanner(), new AnalysisRepository(), $out, $batch ) )( array(), $options );

		return $out;
	}

	/**
	 * The scanner as a new request builds it.
	 */
	private function scanner(): LibraryScanner {
		return LibraryScanner::create( Analyzer::create(), new AnalysisRepository() );
	}

	/**
	 * The scan lock on the wall clock.
	 */
	private static function lock(): ScanLock {
		return new ScanLock( static fn(): int => time() );
	}
}
