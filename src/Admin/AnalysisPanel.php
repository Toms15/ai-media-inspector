<?php
/**
 * The "AI analysis" section of a single media item.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Domain\Analysis;
use AiMediaInspector\Domain\C2paPresence;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\ManualChoice;
use AiMediaInspector\Domain\IptcOrigin;
use AiMediaInspector\Domain\ManualChoiceRecord;
use AiMediaInspector\Domain\SignatureState;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StatusDerivation;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Rest\AnalysisController;
use AiMediaInspector\Storage\AnalysisRepository;
use AiMediaInspector\Storage\SettingsStore;
use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the section shown in the Media Library modal and on the attachment
 * edit screen, and the data the REST API returns for it. The summary is
 * server-rendered, so the script never builds markup from metadata (untrusted
 * input) itself. Every value is escaped here; the URI of a Remote manifest
 * reference is plain text, never a link.
 */
final class AnalysisPanel {

	/**
	 * Builds the panel.
	 *
	 * @param AnalysisRepository $repository Stored Analyses and Manual choices.
	 * @param SettingsStore|null $settings   Per-site plugin settings.
	 */
	public function __construct(
		private readonly AnalysisRepository $repository,
		private readonly ?SettingsStore $settings = null,
	) {}

	/**
	 * The URL of one of the plugin's admin REST routes, asking for the
	 * user's own language: the HTML and messages it returns replace parts of
	 * an admin screen shown in that language, not in the site's.
	 *
	 * @param string $route Route, such as `aimi/v1/scan`.
	 */
	public static function rest_url( string $route ): string {
		return add_query_arg( '_locale', 'user', rest_url( $route ) );
	}

	/**
	 * The whole section: summary, manual choice, "Analyse again", IPTC copy
	 * controls and a live region for the results of the actions. "Save choice" starts
	 * unavailable (`aria-disabled`): the select shows the stored choice.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function render( int $attachment_id ): string {
		$choice = $this->repository->manual_choice( $attachment_id )->choice;
		$select = 'aimi-choice-' . $attachment_id;
		$base   = AnalysisController::NAMESPACE . '/attachments/' . $attachment_id;

		$options = '';
		foreach ( ManualChoice::cases() as $case ) {
			$options .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $case->value ),
				selected( $case->value, $choice->value, false ),
				esc_html( Wording::choice( $case ) )
			);
		}
		$analysis      = $this->repository->find( $attachment_id );
		$iptc_controls = null === $analysis || Status::Generated !== $analysis->result->status
			? $this->iptc_controls( $attachment_id )
			: '';

		return sprintf(
			'<div class="aimi-analysis" data-aimi-analysis data-aimi-rescan-url="%1$s" data-aimi-choice-url="%2$s" data-aimi-iptc-url="%14$s" data-aimi-nonce="%3$s" data-aimi-busy="%4$s" data-aimi-failed="%5$s">'
				. '<div class="aimi-analysis__summary" data-aimi-summary>%6$s</div>'
				. '<div class="aimi-analysis__actions">'
				. '<label for="%7$s">%8$s</label> '
				. '<select id="%7$s" data-aimi-choice data-aimi-saved="%12$s" data-aimi-unsaved="%13$s">%9$s</select> '
				. '<button type="button" class="button" data-aimi-save aria-disabled="true">%10$s</button> '
				. '<button type="button" class="button" data-aimi-rescan>%11$s</button>'
				. '</div>'
				. '%15$s'
				. '<p class="aimi-analysis__message" role="status" aria-live="polite" data-aimi-message></p>'
				. '</div>',
			esc_url( self::rest_url( $base . '/rescan' ) ),
			esc_url( self::rest_url( $base . '/manual-choice' ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			esc_attr__( 'Working…', 'ai-media-inspector' ),
			esc_attr__( 'The request failed. Try again.', 'ai-media-inspector' ),
			$this->summary( $attachment_id ),
			esc_attr( $select ),
			esc_html__( 'Manual choice', 'ai-media-inspector' ),
			$options,
			esc_html__( 'Save choice', 'ai-media-inspector' ),
			esc_html__( 'Analyse again', 'ai-media-inspector' ),
			esc_attr( $choice->value ),
			esc_attr__( 'Not saved yet: press Save choice.', 'ai-media-inspector' ),
			esc_url( self::rest_url( $base . '/iptc-copy' ) ),
			$iptc_controls
		);
	}

	/**
	 * The IPTC copy workflow is separate from analysis controls and is only
	 * available when automatic analysis has not already found generated media.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private function iptc_controls( int $attachment_id ): string {
		$update_original = ( $this->settings ?? new SettingsStore() )->get()->iptc_update_original;
		$origins         = '<option value="" selected disabled>' . esc_html__( 'Select an origin', 'ai-media-inspector' ) . '</option>';
		foreach ( IptcOrigin::cases() as $origin ) {
			$origins .= sprintf( '<option value="%s">%s</option>', esc_attr( $origin->value ), esc_html( self::origin( $origin ) ) );
		}

		return sprintf(
			'<section class="aimi-analysis__iptc" aria-labelledby="aimi-iptc-title-%1$d">'
			. '<h3 id="aimi-iptc-title-%1$d">%2$s</h3>'
			. '<p>%3$s</p>'
			. '<div class="aimi-analysis__iptc-fields">'
			. '<div><label for="aimi-origin-%1$d">%4$s</label><select id="aimi-origin-%1$d" data-aimi-origin>%5$s</select></div>'
			. '<div><label for="aimi-ai-system-%1$d">%6$s</label><input id="aimi-ai-system-%1$d" type="text" maxlength="255" data-aimi-ai-system disabled></div>'
			. '</div>'
			. '<label class="aimi-analysis__iptc-notice"><input type="checkbox" data-aimi-public-notice disabled> %7$s</label>'
			. '<button type="button" class="button button-primary" data-aimi-iptc-copy>%8$s</button>'
			. '<p class="description">%9$s</p><p class="description">%10$s</p>'
			. '</section>',
			$attachment_id,
			esc_html( $update_original ? __( 'Write IPTC metadata to this media file', 'ai-media-inspector' ) : __( 'Write IPTC metadata on a copy', 'ai-media-inspector' ) ),
			esc_html( $update_original ? __( 'The selected file and its generated sizes will be updated directly.', 'ai-media-inspector' ) : __( 'Create a separate Media Library file with the origin recorded in its metadata.', 'ai-media-inspector' ) ),
			esc_html__( 'Origin for the new copy', 'ai-media-inspector' ),
			$origins,
			esc_html__( 'AI system used (optional)', 'ai-media-inspector' ),
			esc_html__( 'Show the plugin’s AI label for this copy where enabled', 'ai-media-inspector' ),
			esc_html( $update_original ? __( 'Update IPTC metadata', 'ai-media-inspector' ) : __( 'Create IPTC copy in Media Library', 'ai-media-inspector' ) ),
			esc_html__( 'No AI declared and Unknown have no matching Digital Source Type value, so that IPTC field is left empty.', 'ai-media-inspector' ),
			esc_html__( 'Writing metadata changes the file and may invalidate an embedded C2PA signature.', 'ai-media-inspector' )
		);
	}

	/**
	 * Localized origin names.
	 *
	 * @param IptcOrigin $origin Origin.
	 */
	private static function origin( IptcOrigin $origin ): string {
		return match ( $origin ) {
			IptcOrigin::Generated => __( 'Generated with AI', 'ai-media-inspector' ),
			IptcOrigin::Edited    => __( 'Edited with AI', 'ai-media-inspector' ),
			IptcOrigin::NoAi      => __( 'No AI declared', 'ai-media-inspector' ),
			IptcOrigin::Unknown   => __( 'Unknown', 'ai-media-inspector' ),
		};
	}

	/**
	 * The REST representation: codes for scripts, the read-only HTML, and a
	 * message for the live region.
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
			'html'            => $this->summary( $attachment_id ),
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

		$rows = array( __( 'Status', 'ai-media-inspector' ) => '<strong class="aimi-analysis__status">' . $status_text . '</strong>' );

		if ( null === $analysis ) {
			return self::fields( $rows ) . '<p>' . esc_html__( 'This file has not been analysed yet.', 'ai-media-inspector' ) . '</p>';
		}

		$result = $analysis->result;

		// A Marker found in a processed copy keeps its status, but the summary still says the Analysis is provisional (ADR 0012).
		if ( ManualChoice::Auto === $record->choice && $analysis->is_provisional() && Status::NoMarker !== $result->status ) {
			$rows[ __( 'Status', 'ai-media-inspector' ) ] .= ' ' . esc_html__( '(provisional: only a processed version of the upload was analysed)', 'ai-media-inspector' );
		}

		// Only a Manual choice can make the Effective status differ from the Detected status worth showing.
		if ( ManualChoice::Auto !== $record->choice && $status->value !== $result->status->value ) {
			$detected = esc_html( Wording::detected( $result->status ) );
			if ( $analysis->is_provisional() ) {
				$detected .= ' ' . esc_html__( '(provisional: only a processed version of the upload was analysed)', 'ai-media-inspector' );
			}
			$rows[ __( 'Detected status', 'ai-media-inspector' ) ] = $detected;
		}

		// The deciding Signal and its confidence, when the stored Signals still give the stored status.
		$verdict = StatusDerivation::derive( $result->signals, $result->signature_state, $result->ingredient_failure );
		$decided = $verdict->status === $result->status ? $verdict : null;
		if ( null !== $decided?->signal ) {
			$rows[ __( 'Signal type', 'ai-media-inspector' ) ] = esc_html( Wording::kind( $decided->signal->kind ) );
		}
		if ( null !== $decided?->confidence ) {
			$rows[ __( 'Confidence', 'ai-media-inspector' ) ] = esc_html( Wording::confidence( $decided->confidence ) );
		}
		if ( null !== $result->tool && '' !== $result->tool ) {
			$rows[ __( 'Tool', 'ai-media-inspector' ) ] = esc_html( $result->tool );
		}
		if ( null !== $result->creation_date ) {
			$rows[ __( 'Creation date', 'ai-media-inspector' ) ] = esc_html( self::date( $result->creation_date ) );
		}
		$iptc_types = array();
		foreach ( $result->signals as $signal ) {
			if ( SignalKind::DigitalSourceType === $signal->kind && Container::Xmp === $signal->container && in_array( $signal->value, $iptc_types, true ) === false ) {
				$iptc_types[] = $signal->value;
			}
		}
		if ( array() !== $iptc_types ) {
			$rows[ __( 'IPTC Digital Source Type', 'ai-media-inspector' ) ] = '<code>' . esc_html( implode( ', ', $iptc_types ) ) . '</code>';
		}
		$rows[ __( 'C2PA', 'ai-media-inspector' ) ]        = esc_html( Wording::c2pa( $result ) );
		$rows[ __( 'Signature', 'ai-media-inspector' ) ]   = esc_html( Wording::signature( $result->signature_state ) );
		$rows[ __( 'Analysed on', 'ai-media-inspector' ) ] = esc_html( self::date( $analysis->analysed_at ) );
		if ( null !== $result->error ) {
			$rows[ __( 'Error', 'ai-media-inspector' ) ] = esc_html( $result->error );
		}

		return self::fields( $rows ) . $this->notice( $analysis, $record ) . self::technical( $analysis );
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

		$text = esc_html__( 'No marker was found in the file’s metadata. This does not mean the image was made without AI: if AI was used to generate or edit it, declare it with the manual choice.', 'ai-media-inspector' );
		if ( $analysis->is_provisional() ) {
			$text .= ' ' . esc_html__( 'Only a processed version of the upload was analysed, so this result is provisional until the original file is analysed.', 'ai-media-inspector' );
		}

		if ( C2paPresence::RemoteReference === $analysis->result->c2pa_presence ) {
			$text .= ' ' . esc_html__( 'The file points to Content Credentials stored elsewhere, which were not retrieved: check them with the tool that exported the file before deciding.', 'ai-media-inspector' );
		}

		return '<div class="notice notice-warning inline aimi-analysis__notice"><p>' . $text . '</p></div>';
	}

	/**
	 * The technical details: every Signal, C2PA, detector version and the
	 * analysed file, the only place its name appears.
	 *
	 * @param Analysis $analysis Stored Analysis.
	 */
	private static function technical( Analysis $analysis ): string {
		$result = $analysis->result;

		if ( array() === $result->signals ) {
			$signals = '<p>' . esc_html__( 'No signals found.', 'ai-media-inspector' ) . '</p>';
		} else {
			// One item per Signal: the value gets a line of its own, so it wraps inside a narrow column.
			$signals = '<ul class="aimi-analysis__signals">';
			foreach ( $result->signals as $signal ) {
				$signals .= sprintf(
					'<li><strong class="aimi-analysis__signal-type">%s</strong><span class="aimi-analysis__signal-meta">%s</span><code class="aimi-analysis__signal-value">%s</code></li>',
					esc_html( Wording::kind( $signal->kind ) ),
					esc_html( Wording::signal_meta( $signal ) ),
					esc_html( $signal->value )
				);
			}
			$signals .= '</ul>';
		}

		$lines = array();
		if ( C2paPresence::RemoteReference === $result->c2pa_presence ) {
			// Plain selectable text, never a link: the URI is untrusted and never fetched (ADR 0010).
			$lines[] = esc_html__( 'Content Credentials: reference to a remote manifest, not retrieved or verified', 'ai-media-inspector' )
				. ( null === $result->remote_manifest_uri
					? ' ' . esc_html__( '(its address was not kept)', 'ai-media-inspector' )
					: ' <code class="aimi-analysis__uri">' . esc_html( $result->remote_manifest_uri ) . '</code>' );
		} elseif ( C2paPresence::Embedded === $result->c2pa_presence ) {
			$lines[] = esc_html(
				$result->c2pa_readable
					? __( 'Content Credentials: manifest store embedded in the file.', 'ai-media-inspector' )
					: __( 'Content Credentials: manifest store embedded in the file but not readable (compressed or damaged); its signals may be missing.', 'ai-media-inspector' )
			);
		}

		if ( null !== $result->verifier_version ) {
			/* translators: %s: name and version of the signature verifier, such as "c2patool 0.29.1". */
			$lines[] = esc_html( sprintf( __( 'Signature checked by %s, configured not to use the network.', 'ai-media-inspector' ), $result->verifier_version ) );
		}

		if ( $result->ingredient_failure ) {
			$lines[] = esc_html__( 'Ingredient failure: the Content Credentials of an ingredient failed the signature check. AI signals from ingredients give “Needs review” at most.', 'ai-media-inspector' );
		}

		if ( array() !== $result->signature_failures ) {
			/* translators: %s: comma-separated C2PA failure codes. */
			$lines[] = sprintf( esc_html__( 'Signature check failures: %s', 'ai-media-inspector' ), '<code>' . esc_html( implode( ', ', $result->signature_failures ) ) . '</code>' );
		}

		if ( null !== $analysis->held ) {
			/* translators: %s: earlier status, such as "Generated with AI". */
			$lines[] = esc_html( sprintf( __( 'The file cannot be read now. Earlier result: %s. It comes back when the file can be read again and the image is analysed. The details listed here come from the earlier analysis.', 'ai-media-inspector' ), Wording::detected( $analysis->held->status ) ) );
		} elseif ( null !== $analysis->earlier_status ) {
			/* translators: %s: earlier status, such as "Generated with AI". */
			$lines[] = esc_html( sprintf( __( 'The image now points to a file other than the one analysed before, and no AI marker was found in it: a plugin may have converted the image, or it may be a different one. Earlier result: %s. The signals listed here come from the earlier file.', 'ai-media-inspector' ), Wording::detected( $analysis->earlier_status ) ) );
		} elseif ( $analysis->rewritten ) {
			$lines[] = esc_html__( 'This result was read from the original upload, before its file was changed, for example by a plugin that converts, resizes or compresses images. The markers listed here may no longer be in the file.', 'ai-media-inspector' );
		}

		if ( $analysis->file_changed && C2paPresence::Embedded === $result->c2pa_presence && SignatureState::NotVerified === $result->signature_state ) {
			$lines[] = esc_html__( 'The file was changed after it was first read, so the signature of its Content Credentials could not be checked.', 'ai-media-inspector' );
		}

		if ( $analysis->is_provisional() ) {
			$lines[] = esc_html__( 'Only a processed version of the upload was analysed (a browser-made copy or a scaled-down copy). The result becomes final when the original file is analysed.', 'ai-media-inspector' );
		}

		/* translators: %s: detector version. */
		$lines[] = esc_html( sprintf( __( 'Detector version: %s', 'ai-media-inspector' ), $result->detector_version ) );
		if ( null === $result->rules_version ) {
			$lines[] = esc_html__( 'Rules version: unknown', 'ai-media-inspector' );
		} else {
			/* translators: %s: version of the detection rules. */
			$lines[] = esc_html( sprintf( __( 'Rules version: %s', 'ai-media-inspector' ), $result->rules_version ) );
		}
		if ( null !== $analysis->file ) {
			/* translators: %s: path of the analysed file, relative to the uploads directory. */
			$lines[] = esc_html( sprintf( __( 'Analysed file: %s', 'ai-media-inspector' ), $analysis->file ) );
		}

		if ( null !== $analysis->fingerprint ) {
			/* translators: %s: size of the analysed file, formatted. */
			$lines[] = esc_html( sprintf( __( 'Size: %s', 'ai-media-inspector' ), size_format( $analysis->fingerprint->size ) ) );
			/* translators: %s: SHA-256 hash of the analysed file, shortened on screen. */
			$lines[] = sprintf( esc_html__( 'SHA-256: %s', 'ai-media-inspector' ), self::hash( $analysis->fingerprint->hash ) );
		}

		return sprintf(
			'<details class="aimi-analysis__technical" data-aimi-technical><summary>%s</summary>%s<ul><li>%s</li></ul></details>',
			esc_html__( 'Technical details', 'ai-media-inspector' ),
			$signals,
			implode( '</li><li>', $lines )
		);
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
			return '<code class="aimi-analysis__hash">' . esc_html( $hash ) . '</code>';
		}

		return sprintf(
			'<code class="aimi-analysis__hash" title="%1$s">%2$s<span class="aimi-analysis__hash-middle">%3$s</span>%4$s</code>',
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
		$html = '<dl class="aimi-analysis__fields">';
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
		$name = false === $user ? __( 'an unknown user', 'ai-media-inspector' ) : $user->display_name;

		if ( null === $record->made_at ) {
			/* translators: %s: name of the person who made the choice. */
			return sprintf( __( '(manual choice by %s)', 'ai-media-inspector' ), $name );
		}

		/* translators: 1: name of the person who made the choice, 2: date and time. */
		return sprintf( __( '(manual choice by %1$s on %2$s)', 'ai-media-inspector' ), $name, self::date( $record->made_at ) );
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
