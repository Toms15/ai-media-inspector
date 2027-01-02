<?php
/**
 * The "AI analysis" section of a single media item.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Admin;

use Imprinta\Analysis\SignaturePass;
use Imprinta\Domain\Analysis;
use Imprinta\Domain\C2paPresence;
use Imprinta\Domain\DetectionResult;
use Imprinta\Domain\IptcOrigin;
use Imprinta\Domain\ManualChoice;
use Imprinta\Domain\ManualChoiceRecord;
use Imprinta\Domain\ProvenanceDeclaration;
use Imprinta\Domain\Signal;
use Imprinta\Domain\SignalGroups;
use Imprinta\Domain\SignalKind;
use Imprinta\Domain\SignatureState;
use Imprinta\Domain\SkippedText;
use Imprinta\Domain\Status;
use Imprinta\Domain\WriteMode;
use Imprinta\Domain\WriteRecord;
use Imprinta\Rest\AnalysisController;
use Imprinta\Storage\AnalysisRepository;
use Imprinta\Storage\SettingsStore;
use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the section shown in the Media Library modal and on the attachment
 * edit screen, and the data the REST API returns for it. One renderer: the
 * REST API sends back the same read-only HTML, so the script never builds
 * markup from metadata (untrusted input) itself. Every value is escaped
 * here; the URI of a Remote manifest reference is plain text, never a link.
 */
final class AnalysisPanel {

	/**
	 * Builds the panel.
	 *
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 * @param SettingsStore      $settings   The site's settings: the Marker writing mode.
	 */
	public function __construct(
		private readonly AnalysisRepository $repository,
		private readonly SettingsStore $settings = new SettingsStore(),
	) {}

	/**
	 * The URL of one of the plugin's admin REST routes, asking for the
	 * user's own language: the HTML and messages it returns replace parts of
	 * an admin screen shown in that language, not in the site's.
	 *
	 * @param string $route Route, such as `imprinta/v1/scan`.
	 */
	public static function rest_url( string $route ): string {
		return add_query_arg( '_locale', 'user', rest_url( $route ) );
	}

	/**
	 * The whole section: read-only summary, manual choice, what other plugins
	 * add, "Analyse again", the Marker writing form when it is offered, a live
	 * region for the results of every action, and a link to the How it works
	 * tab. "Save choice" starts unavailable (`aria-disabled`): the select
	 * shows the stored choice.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function render( int $attachment_id ): string {
		$choice = $this->repository->manual_choice( $attachment_id )->choice;
		$select = 'imprinta-choice-' . $attachment_id;
		$base   = AnalysisController::NAMESPACE . '/attachments/' . $attachment_id;
		$added  = self::added( $attachment_id );

		$options = '';
		foreach ( ManualChoice::cases() as $case ) {
			$options .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $case->value ),
				selected( $case->value, $choice->value, false ),
				esc_html( Wording::choice( $case ) )
			);
		}

		return sprintf(
			'<div class="imprinta-analysis" data-imprinta-analysis data-imprinta-rescan-url="%1$s" data-imprinta-choice-url="%2$s" data-imprinta-nonce="%3$s" data-imprinta-busy="%4$s" data-imprinta-failed="%5$s">'
				. '<div class="imprinta-analysis__summary" data-imprinta-summary>%6$s</div>'
				. '<div class="imprinta-analysis__actions">'
				. '<label for="%7$s">%8$s</label> '
				. '<select id="%7$s" data-imprinta-choice data-imprinta-saved="%12$s" data-imprinta-unsaved="%13$s">%9$s</select> '
				. '%17$s'
				. '<button type="button" class="button" data-imprinta-save aria-disabled="true">%10$s</button> '
				. '<button type="button" class="button" data-imprinta-rescan>%11$s</button>'
				. '</div>'
				. '%14$s'
				. '<p class="imprinta-analysis__message" role="status" aria-live="polite" data-imprinta-message></p>'
				. '<p class="imprinta-analysis__help"><a href="%15$s">%16$s</a></p>'
				. '</div>',
			esc_url( self::rest_url( $base . '/rescan' ) ),
			esc_url( self::rest_url( $base . '/manual-choice' ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			esc_attr__( 'Working…', 'imprinta-ai-image-provenance' ),
			esc_attr__( 'The request failed. Try again.', 'imprinta-ai-image-provenance' ),
			$this->summary( $attachment_id ),
			esc_attr( $select ),
			esc_html__( 'Manual choice', 'imprinta-ai-image-provenance' ),
			$options,
			esc_html__( 'Save choice', 'imprinta-ai-image-provenance' ),
			esc_html__( 'Analyse again', 'imprinta-ai-image-provenance' ),
			esc_attr( $choice->value ),
			esc_attr__( 'Not saved yet: press Save choice.', 'imprinta-ai-image-provenance' ),
			$this->writing( $attachment_id, $choice, $base ),
			esc_url( AdminPage::url( AdminPage::TAB_HOW_IT_WORKS ) ),
			esc_html__( 'How the analysis works', 'imprinta-ai-image-provenance' ),
			null === $added ? '' : '<div class="imprinta-analysis__added" data-imprinta-added>' . $added . '</div> '
		);
	}

	/**
	 * What other plugins add to the section, as they print it; null when none
	 * is hooked, and then the section has no place for it.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function added( int $attachment_id ): ?string {
		if ( ! has_action( 'imprinta_analysis_section' ) ) {
			return null;
		}

		ob_start();
		try {
			/**
			 * Prints fields and read-only content in the "AI analysis" section,
			 * between the Manual choice and "Save choice".
			 *
			 * The value of each form control with a `data-imprinta-context`
			 * attribute is sent under that key in the `$context` of
			 * `imprinta_allow_manual_choice` and `imprinta_manual_choice_saved`.
			 * Fires for every image the media library lists, and in the REST
			 * requests that update the section: hook it there too, not only
			 * when `is_admin()`. Escape everything printed.
			 *
			 * @param int $attachment_id Attachment ID of an image the user can edit.
			 */
			do_action( 'imprinta_analysis_section', $attachment_id );
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * The Marker writing form (ADR 0018), only while the Detected status is
	 * neither `generated` nor `edited`. A Manual choice of `generated` or
	 * `edited` preselects the origin. Writing to the image's own files asks
	 * for a confirmation: no backup is kept.
	 *
	 * @param int          $attachment_id Attachment ID.
	 * @param ManualChoice $choice        Stored Manual choice.
	 * @param string       $base          REST route base of the attachment.
	 */
	private function writing( int $attachment_id, ManualChoice $choice, string $base ): string {
		if ( ! IptcOrigin::offered_for( $this->repository->detected_status( $attachment_id ) ) ) {
			return '';
		}

		$in_place = $this->settings->get()->write_in_place;
		$selected = IptcOrigin::preselected( $choice );
		$options  = sprintf( '<option value=""%s disabled>%s</option>', null === $selected ? ' selected' : '', esc_html__( 'Choose an origin', 'imprinta-ai-image-provenance' ) );
		foreach ( IptcOrigin::cases() as $origin ) {
			$options .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $origin->value ),
				$origin === $selected ? ' selected' : '',
				esc_html( IptcOrigin::Generated === $origin ? __( 'Generated with AI', 'imprinta-ai-image-provenance' ) : __( 'Edited with AI', 'imprinta-ai-image-provenance' ) )
			);
		}

		return sprintf(
			'<fieldset class="imprinta-analysis__write" data-imprinta-write data-imprinta-write-url="%1$s" data-imprinta-missing="%13$s"%2$s>'
				. '<legend>%3$s</legend>'
				. '<p>%4$s</p>'
				. '<div class="imprinta-analysis__write-fields">'
				. '<div><label for="imprinta-origin-%5$d">%6$s</label><select id="imprinta-origin-%5$d" data-imprinta-origin>%7$s</select></div>'
				. '<div><label for="imprinta-ai-system-%5$d">%8$s</label><input type="text" id="imprinta-ai-system-%5$d" maxlength="%9$d" autocomplete="off" data-imprinta-ai-system></div>'
				. '</div>'
				. '<p><label><input type="checkbox" data-imprinta-names-system> %10$s</label></p>'
				. '<p><button type="button" class="button" data-imprinta-write-button>%11$s</button></p>'
				. '<p class="description">%12$s</p>'
				. '</fieldset>',
			esc_url( self::rest_url( $base . '/write-marker' ) ),
			$in_place ? ' data-imprinta-confirm="' . esc_attr__( 'Write the AI marker into this image’s files? No backup is kept and this cannot be undone.', 'imprinta-ai-image-provenance' ) . '"' : '',
			esc_html__( 'Add an AI marker to the file', 'imprinta-ai-image-provenance' ),
			esc_html(
				$in_place
					? __( 'Writes the IPTC Digital Source Type into this image’s files: the Original file and every size. No backup is kept and it cannot be undone.', 'imprinta-ai-image-provenance' )
					: __( 'Creates a new image in the Media Library from the Original file, with the IPTC Digital Source Type in its metadata. This image is not changed.', 'imprinta-ai-image-provenance' )
			),
			$attachment_id,
			esc_html__( 'Origin', 'imprinta-ai-image-provenance' ),
			$options,
			esc_html__( 'AI system used (optional)', 'imprinta-ai-image-provenance' ),
			WriteRecord::MAX_AI_SYSTEM_BYTES,
			esc_html__( 'Name the AI system in the Label, such as “Generated with {name}”', 'imprinta-ai-image-provenance' ),
			esc_html( $in_place ? __( 'Write to this image’s files', 'imprinta-ai-image-provenance' ) : __( 'Create a marked copy', 'imprinta-ai-image-provenance' ) ),
			esc_html__( 'The plugin only adds a marker: it never removes or replaces one, and never writes to an image with C2PA. The marker records what you declare; it does not certify where the image comes from.', 'imprinta-ai-image-provenance' ),
			esc_attr__( 'Choose the origin first.', 'imprinta-ai-image-provenance' )
		);
	}

	/**
	 * The REST representation: codes for scripts, the read-only HTML, what
	 * other plugins add (null when none does), and a message for the live region.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $message       What to announce, if anything.
	 * @return array<string, mixed>
	 */
	public function data( int $attachment_id, string $message = '' ): array {
		$analysis = $this->repository->find( $attachment_id );
		$record   = $this->repository->manual_choice( $attachment_id );
		$status   = $this->repository->effective_status( $attachment_id );

		return array(
			'id'              => $attachment_id,
			'status'          => $status->value,
			'status_label'    => Wording::effective( $status ),
			'detected_status' => ( $analysis?->result->status ?? Status::NotScanned )->value,
			'provisional'     => $analysis?->is_provisional() ?? false,
			'manual_choice'   => array(
				'choice'  => $record->choice->value,
				'user_id' => $record->user_id,
				'made_at' => $record->made_at?->format( DATE_ATOM ),
			),
			'c2pa_presence'   => ( $analysis?->result->c2pa_presence ?? C2paPresence::None )->value,
			'analysed_at'     => $analysis?->analysed_at->format( DATE_ATOM ),
			'writable'        => IptcOrigin::offered_for( $analysis?->result->status ?? Status::NotScanned ),
			'html'            => $this->summary( $attachment_id ),
			'added_html'      => self::added( $attachment_id ),
			'message'         => $message,
		);
	}

	/**
	 * The read-only part: fields, the `no_marker` notice and the technical
	 * details.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function summary( int $attachment_id ): string {
		$analysis = $this->repository->find( $attachment_id );
		$record   = $this->repository->manual_choice( $attachment_id );
		$status   = $this->repository->effective_status( $attachment_id );

		$status_text = esc_html( Wording::effective( $status ) );
		if ( ManualChoice::Auto !== $record->choice ) {
			$status_text .= ' ' . esc_html( self::declared( $record ) );
		}

		$rows = array( __( 'Status', 'imprinta-ai-image-provenance' ) => '<strong class="imprinta-analysis__status">' . $status_text . '</strong>' );

		if ( null === $analysis ) {
			return self::fields( $rows ) . '<p>' . esc_html__( 'This file has not been analysed yet.', 'imprinta-ai-image-provenance' ) . '</p>';
		}

		$result = $analysis->result;

		// A Marker found in a processed copy keeps its status, but the summary still says the Analysis is provisional (ADR 0012).
		if ( ManualChoice::Auto === $record->choice && $analysis->is_provisional() && Status::NoMarker !== $result->status ) {
			$rows[ __( 'Status', 'imprinta-ai-image-provenance' ) ] .= ' ' . esc_html__( '(provisional: only a processed version of the upload was analysed)', 'imprinta-ai-image-provenance' );
		}

		// Only a Manual choice can make the Effective status differ from the Detected status worth showing.
		if ( ManualChoice::Auto !== $record->choice && $status->value !== $result->status->value ) {
			$detected = esc_html( Wording::detected( $result->status ) );
			if ( $analysis->is_provisional() ) {
				$detected .= ' ' . esc_html__( '(provisional: only a processed version of the upload was analysed)', 'imprinta-ai-image-provenance' );
			}
			$rows[ __( 'Detected status', 'imprinta-ai-image-provenance' ) ] = $detected;
		}

		// The deciding Signal and its confidence, when the stored Signals still give the stored status.
		$decided = $result->verdict();
		if ( null !== $decided?->signal ) {
			$rows[ __( 'Signal type', 'imprinta-ai-image-provenance' ) ] = esc_html( Wording::kind( $decided->signal->kind ) );
		}
		if ( null !== $decided?->confidence ) {
			$rows[ __( 'Confidence', 'imprinta-ai-image-provenance' ) ] = esc_html( Wording::confidence( $decided->confidence ) );
		}
		if ( null !== $result->tool && '' !== $result->tool ) {
			$rows[ __( 'Tool', 'imprinta-ai-image-provenance' ) ] = esc_html( $result->tool );
		}
		if ( null !== $result->creation_date ) {
			$rows[ __( 'Creation date', 'imprinta-ai-image-provenance' ) ] = esc_html( self::date( $result->creation_date ) );
		}
		$c2pa = ProvenanceDeclaration::c2pa( $analysis );
		$rows[ __( 'IPTC (Digital Source Type)', 'imprinta-ai-image-provenance' ) ] = esc_html( self::iptc( $analysis ) );
		$rows[ __( 'C2PA', 'imprinta-ai-image-provenance' ) ]                       = esc_html( Wording::declaration( $c2pa ) );
		$rows[ __( 'Signature', 'imprinta-ai-image-provenance' ) ]                  = esc_html( ProvenanceDeclaration::Unknown === $c2pa ? __( 'Not known', 'imprinta-ai-image-provenance' ) : Wording::signature( $result->signature_state ) );
		$rows[ __( 'Analysed on', 'imprinta-ai-image-provenance' ) ]                = esc_html( self::date( $analysis->analysed_at ) );
		if ( null !== $result->error ) {
			$rows[ __( 'Error', 'imprinta-ai-image-provenance' ) ] = esc_html( ErrorText::of( $result->error ) );
		}

		return self::fields( $rows ) . $this->notice( $analysis, $record ) . self::technical( $attachment_id, $analysis, $this->repository->write_record( $attachment_id ) );
	}

	/**
	 * With `no_marker` and no Manual choice, the notice that invites the
	 * person to declare any use of AI; it never says "not AI".
	 *
	 * @param Analysis           $analysis Stored Analysis.
	 * @param ManualChoiceRecord $record   Manual choice.
	 */
	private function notice( Analysis $analysis, ManualChoiceRecord $record ): string {
		if ( Status::NoMarker !== $analysis->result->status || ManualChoice::Auto !== $record->choice ) {
			return '';
		}

		$text = esc_html__( 'No marker was found in the file’s metadata. This does not mean the image was made without AI: if AI was used to generate or edit it, declare it with the manual choice.', 'imprinta-ai-image-provenance' );
		if ( $analysis->is_provisional() ) {
			$text .= ' ' . esc_html__( 'Only a processed version of the upload was analysed, so this result is provisional until the original file is analysed.', 'imprinta-ai-image-provenance' );
		}

		if ( C2paPresence::RemoteReference === $analysis->result->c2pa_presence ) {
			$text .= ' ' . esc_html__( 'The file points to Content Credentials stored elsewhere, which were not retrieved: check them with the tool that exported the file before deciding.', 'imprinta-ai-image-provenance' );
		}

		return '<div class="notice notice-warning inline imprinta-analysis__notice"><p>' . $text . '</p></div>';
	}

	/**
	 * What IPTC contributes. An Earlier-rules analysis is to be redone, as in
	 * the list filter and the CSV report (ADR 0017): what it found is still
	 * said, but nothing is called absent. In a file read in full, what is not
	 * known is a Digital Source Type, or an XMP packet, that was skipped: the
	 * technical details name it.
	 *
	 * @param Analysis $analysis Stored Analysis.
	 */
	private static function iptc( Analysis $analysis ): string {
		$iptc = ProvenanceDeclaration::iptc( $analysis );
		if ( ! AnalysisRepository::is_earlier_rules( $analysis ) ) {
			return ProvenanceDeclaration::Unknown === $iptc && $analysis->read_in_full() ? __( 'Not known', 'imprinta-ai-image-provenance' ) : Wording::declaration( $iptc );
		}

		return $analysis->result->iptc_present
			/* translators: %s: what the metadata says, such as "Declares AI". */
			? sprintf( __( '%s (to analyse again: read with earlier detection rules)', 'imprinta-ai-image-provenance' ), Wording::declaration( $iptc ) )
			: __( 'To analyse again: read with earlier detection rules', 'imprinta-ai-image-provenance' );
	}

	/**
	 * Every Signal in its group: the deciding one, the other AI Signals, and
	 * other information. A group with nothing in it is left out.
	 *
	 * @param DetectionResult $result        Detection result.
	 * @param int             $attachment_id Attachment ID, for the ids of the headings.
	 */
	private static function signals( DetectionResult $result, int $attachment_id ): string {
		if ( array() === $result->signals ) {
			return '<p>' . esc_html__( 'No signals found.', 'imprinta-ai-image-provenance' ) . '</p>';
		}

		$groups  = SignalGroups::of( $result );
		$reasons = array_map( static fn( array $entry ): string => Wording::information_reason( $entry[1], $result->status ), $groups->information );

		return self::group( "imprinta-deciding-{$attachment_id}", __( 'Deciding signal', 'imprinta-ai-image-provenance' ), null === $groups->deciding ? array() : array( $groups->deciding ) )
			. self::group( "imprinta-traces-{$attachment_id}", $groups->confirmed ? __( 'Confirmations', 'imprinta-ai-image-provenance' ) : __( 'Other AI traces', 'imprinta-ai-image-provenance' ), $groups->traces )
			. self::group( "imprinta-information-{$attachment_id}", __( 'Other information', 'imprinta-ai-image-provenance' ), array_column( $groups->information, 0 ), $reasons );
	}

	/**
	 * One group: its title and one item per Signal, whose value, and reason
	 * if any, get a line of their own, so they wrap inside a narrow column.
	 *
	 * @param string   $id      Id of the title, which names the list.
	 * @param string   $title   Title.
	 * @param Signal[] $signals Signals.
	 * @param string[] $reasons Why each Signal is in the group, by the same keys, when it needs saying.
	 */
	private static function group( string $id, string $title, array $signals, array $reasons = array() ): string {
		if ( array() === $signals ) {
			return '';
		}

		$items = '';
		foreach ( $signals as $key => $signal ) {
			$items .= sprintf(
				'<li><strong class="imprinta-analysis__signal-type">%s</strong><span class="imprinta-analysis__signal-meta">%s</span><code class="imprinta-analysis__signal-value">%s</code>%s</li>',
				esc_html( Wording::kind( $signal->kind ) ),
				esc_html( Wording::signal_meta( $signal ) ),
				esc_html( Wording::signal_value( $signal ) ),
				isset( $reasons[ $key ] ) ? '<span class="imprinta-analysis__signal-reason">' . esc_html( $reasons[ $key ] ) . '</span>' : ''
			);
		}

		return self::titled_list( $id, $title, $items, 'imprinta-analysis__signals' );
	}

	/**
	 * A list named by the title above it. The `list` role is explicit because
	 * Safari drops it, and the name, from a list without markers.
	 *
	 * @param string $id         Id of the title.
	 * @param string $title      Title.
	 * @param string $items      List items, already escaped.
	 * @param string $class_name Class of the list.
	 */
	private static function titled_list( string $id, string $title, string $items, string $class_name ): string {
		return sprintf(
			'<p class="imprinta-analysis__group" id="%1$s">%2$s</p><ul class="%3$s" role="list" aria-labelledby="%1$s">%4$s</ul>',
			esc_attr( $id ),
			esc_html( $title ),
			esc_attr( $class_name ),
			$items
		);
	}

	/**
	 * The technical details: every Signal by group, C2PA, detector version
	 * and the analysed file, the only place its name appears.
	 *
	 * @param int              $attachment_id Attachment ID.
	 * @param Analysis         $analysis      Stored Analysis.
	 * @param WriteRecord|null $written       Write record, if any.
	 */
	private static function technical( int $attachment_id, Analysis $analysis, ?WriteRecord $written ): string {
		$result = $analysis->result;

		$signals = self::signals( $result, $attachment_id );

		$lines = array();
		if ( C2paPresence::RemoteReference === $result->c2pa_presence ) {
			// Plain selectable text, never a link: the URI is untrusted and never fetched (ADR 0010).
			$lines[] = esc_html__( 'Content Credentials: reference to a remote manifest, not retrieved or verified', 'imprinta-ai-image-provenance' )
				. ( null === $result->remote_manifest_uri
					? ' ' . esc_html__( '(its address was not kept)', 'imprinta-ai-image-provenance' )
					: ' <code class="imprinta-analysis__uri">' . esc_html( $result->remote_manifest_uri ) . '</code>' );
		} elseif ( C2paPresence::Embedded === $result->c2pa_presence ) {
			$lines[] = esc_html(
				$result->c2pa_readable
					? __( 'Content Credentials: manifest store embedded in the file.', 'imprinta-ai-image-provenance' )
					: __( 'Content Credentials: manifest store embedded in the file but not readable (compressed or damaged); its signals may be missing.', 'imprinta-ai-image-provenance' )
			);
		}

		if ( in_array( SignalKind::DeclaredWatermark, array_column( $result->signals, 'kind' ), true ) ) {
			$lines[] = esc_html__( 'Watermark: only declared in the Content Credentials. The plugin does not look for it in the pixels, and it does not mean the image is AI.', 'imprinta-ai-image-provenance' );
		}

		if ( array() !== $result->skipped_text ) {
			$fields = array_map( static fn( SkippedText $text ): string => $text->field . ' (' . Wording::container( $text->container ) . ')', $result->skipped_text );
			/* translators: %s: comma-separated list of metadata fields and chunks, such as "Description (PNG text chunk)". */
			$lines[] = esc_html( sprintf( __( 'Metadata that could not be read and was skipped: %s. An AI marker in it would not be listed here.', 'imprinta-ai-image-provenance' ), implode( ', ', $fields ) ) );
		}

		if ( null !== $result->verifier_version ) {
			/* translators: %s: name and version of the signature verifier, such as "c2patool 0.29.1". */
			$lines[] = esc_html( sprintf( __( 'Signature checked by %s, configured not to use the network.', 'imprinta-ai-image-provenance' ), $result->verifier_version ) );
		}

		if ( SignaturePass::crashed_twice( $attachment_id ) ) {
			$lines[] = esc_html__( 'Signature check stopped twice and was not retried', 'imprinta-ai-image-provenance' );
		}

		if ( $result->ingredient_failure ) {
			$lines[] = esc_html__( 'Ingredient failure: the Content Credentials of an ingredient failed the signature check. AI signals from ingredients give “Needs review” at most.', 'imprinta-ai-image-provenance' );
		}

		if ( array() !== $result->signature_failures ) {
			/* translators: %s: comma-separated C2PA failure codes. */
			$lines[] = sprintf( esc_html__( 'Signature check failures: %s', 'imprinta-ai-image-provenance' ), '<code>' . esc_html( implode( ', ', $result->signature_failures ) ) . '</code>' );
		}

		if ( null !== $analysis->held ) {
			/* translators: %s: earlier status, such as "Generated with AI". */
			$lines[] = esc_html( sprintf( __( 'The file cannot be read now. Earlier result: %s. It comes back when the file can be read again and the image is analysed. The details listed here come from the earlier analysis.', 'imprinta-ai-image-provenance' ), Wording::detected( $analysis->held->status ) ) );
		} elseif ( null !== $analysis->earlier_status ) {
			/* translators: %s: earlier status, such as "Generated with AI". */
			$lines[] = esc_html( sprintf( __( 'The image now points to a file other than the one analysed before, and no AI marker was found in it: a plugin may have converted the image, or it may be a different one. Earlier result: %s. The signals listed here come from the earlier file.', 'imprinta-ai-image-provenance' ), Wording::detected( $analysis->earlier_status ) ) );
		} elseif ( $analysis->rewritten ) {
			$lines[] = esc_html__( 'This result was read from the original upload, before its file was changed, for example by a plugin that converts, resizes or compresses images. The markers listed here may no longer be in the file.', 'imprinta-ai-image-provenance' );
		}

		if ( $analysis->file_changed && C2paPresence::Embedded === $result->c2pa_presence && SignatureState::NotVerified === $result->signature_state ) {
			$lines[] = esc_html__( 'The file was changed after it was first read, so the signature of its Content Credentials could not be checked.', 'imprinta-ai-image-provenance' );
		}

		if ( $analysis->is_provisional() ) {
			$lines[] = esc_html__( 'Only a processed version of the upload was analysed (a browser-made copy or a scaled-down copy). The result becomes final when the original file is analysed.', 'imprinta-ai-image-provenance' );
		}

		/* translators: %s: detector version. */
		$lines[] = esc_html( sprintf( __( 'Detector version: %s', 'imprinta-ai-image-provenance' ), $result->detector_version ) );
		if ( null === $result->rules_version ) {
			$lines[] = esc_html__( 'Rules version: unknown', 'imprinta-ai-image-provenance' );
		} else {
			/* translators: %s: version of the detection rules. */
			$lines[] = esc_html( sprintf( __( 'Rules version: %s', 'imprinta-ai-image-provenance' ), $result->rules_version ) );
		}
		if ( null !== $analysis->file ) {
			/* translators: %s: path of the analysed file, relative to the uploads directory. */
			$lines[] = esc_html( sprintf( __( 'Analysed file: %s', 'imprinta-ai-image-provenance' ), $analysis->file ) );
		}

		if ( null !== $analysis->fingerprint ) {
			/* translators: %s: size of the analysed file, formatted. */
			$lines[] = esc_html( sprintf( __( 'Size: %s', 'imprinta-ai-image-provenance' ), size_format( $analysis->fingerprint->size ) ) );
			/* translators: %s: SHA-256 hash of the analysed file, shortened on screen. */
			$lines[] = sprintf( esc_html__( 'SHA-256: %s', 'imprinta-ai-image-provenance' ), self::hash( $analysis->fingerprint->hash ) );
		}

		if ( null !== $written ) {
			$lines[] = esc_html( self::written( $written ) );
		}

		return sprintf(
			'<details class="imprinta-analysis__technical" data-imprinta-technical><summary>%s</summary>%s%s</details>',
			esc_html__( 'Technical details', 'imprinta-ai-image-provenance' ),
			$signals,
			self::titled_list( "imprinta-about-{$attachment_id}", __( 'About this analysis', 'imprinta-ai-image-provenance' ), '<li>' . implode( '</li><li>', $lines ) . '</li>', 'imprinta-analysis__about' )
		);
	}

	/**
	 * The Write record in one line: value, mode, who, when, AI system.
	 *
	 * @param WriteRecord $record Write record.
	 */
	private static function written( WriteRecord $record ): string {
		$user   = get_userdata( $record->user_id );
		$name   = false === $user ? __( 'an unknown user', 'imprinta-ai-image-provenance' ) : $user->display_name;
		$origin = IptcOrigin::Generated === $record->origin ? __( 'Generated with AI', 'imprinta-ai-image-provenance' ) : __( 'Edited with AI', 'imprinta-ai-image-provenance' );
		$line   = WriteMode::Copy === $record->mode
			/* translators: 1: Generated with AI or Edited with AI, 2: name of the person, 3: date and time. */
			? sprintf( __( 'Marker written: %1$s, on this marked copy, by %2$s on %3$s.', 'imprinta-ai-image-provenance' ), $origin, $name, self::date( $record->at ) )
			/* translators: 1: Generated with AI or Edited with AI, 2: name of the person, 3: date and time. */
			: sprintf( __( 'Marker written: %1$s, into this image’s files, by %2$s on %3$s.', 'imprinta-ai-image-provenance' ), $origin, $name, self::date( $record->at ) );
		if ( null !== $record->ai_system ) {
			$line .= ' ' . ( $record->names_system
				/* translators: %s: name of the AI system. */
				? sprintf( __( 'AI system: %s (named in the Label).', 'imprinta-ai-image-provenance' ), $record->ai_system )
				/* translators: %s: name of the AI system. */
				: sprintf( __( 'AI system: %s.', 'imprinta-ai-image-provenance' ), $record->ai_system ) );
		}

		return $line;
	}

	/**
	 * A hash shortened on screen to its first and last 8 characters. The whole
	 * value stays in the text, so selecting or copying the code takes all of
	 * it; the middle is only hidden by the stylesheet, and the title shows it.
	 *
	 * @param string $hash Hash.
	 */
	private static function hash( string $hash ): string {
		if ( strlen( $hash ) <= 20 ) {
			return '<code class="imprinta-analysis__hash">' . esc_html( $hash ) . '</code>';
		}

		return sprintf(
			'<code class="imprinta-analysis__hash" title="%1$s">%2$s<span class="imprinta-analysis__hash-middle">%3$s</span>%4$s</code>',
			esc_attr( $hash ),
			esc_html( substr( $hash, 0, 8 ) ),
			esc_html( substr( $hash, 8, -8 ) ),
			esc_html( substr( $hash, -8 ) )
		);
	}

	/**
	 * Rows as a description list. Keys are plain text, values already escaped.
	 *
	 * @param array<string, string> $rows Label => escaped HTML.
	 */
	private static function fields( array $rows ): string {
		$html = '<dl class="imprinta-analysis__fields">';
		foreach ( $rows as $label => $value ) {
			$html .= '<dt>' . esc_html( $label ) . '</dt><dd>' . $value . '</dd>';
		}

		return $html . '</dl>';
	}

	/**
	 * Who made a Manual choice, and when.
	 *
	 * @param ManualChoiceRecord $record Manual choice.
	 */
	private static function declared( ManualChoiceRecord $record ): string {
		$user = null === $record->user_id ? false : get_userdata( $record->user_id );
		$name = false === $user ? __( 'an unknown user', 'imprinta-ai-image-provenance' ) : $user->display_name;

		if ( null === $record->made_at ) {
			/* translators: %s: name of the person who made the choice. */
			return sprintf( __( '(manual choice by %s)', 'imprinta-ai-image-provenance' ), $name );
		}

		/* translators: 1: name of the person who made the choice, 2: date and time. */
		return sprintf( __( '(manual choice by %1$s on %2$s)', 'imprinta-ai-image-provenance' ), $name, self::date( $record->made_at ) );
	}

	/**
	 * A date in the site's format and time zone.
	 *
	 * @param DateTimeImmutable $date Date.
	 */
	private static function date( DateTimeImmutable $date ): string {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		return (string) wp_date( $format, $date->getTimestamp() );
	}
}
