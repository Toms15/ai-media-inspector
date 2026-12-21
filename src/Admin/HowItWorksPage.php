<?php
/**
 * The How it works tab of Media > AI analysis.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Precedence;
use AiMediaInspector\Domain\Rule;
use AiMediaInspector\Domain\RuleCatalogue;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\Status;
use AiMediaInspector\Domain\StoredValue;

defined( 'ABSPATH' ) || exit;

/**
 * The How it works tab (`upload_files`, ADR 0019): what the plugin reads,
 * what each Marker leads to, the precedence ladder, the four Provenance
 * combinations and what the plugin cannot tell. Rules, not data: it reads
 * nothing from the site. The Marker table comes from the Rule catalogue;
 * every match here is exhaustive, so a new kind without its words fails
 * PHPStan as the catalogue does.
 */
final class HowItWorksPage {

	/**
	 * Prints the tab.
	 */
	public function render(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		// PROTOTYPE (branch prototype/how-it-works, never merged): layout variants.
		if ( Prototype\HowItWorksVariants::active() ) {
			Prototype\HowItWorksVariants::render();
			return;
		}

		self::render_current();
	}

	/**
	 * Prints the current layout of the tab.
	 */
	public static function render_current(): void {
		echo '<div class="aimi-rules">';
		echo '<p>' . esc_html__( 'When an image is uploaded, or analysed again in a scan, the plugin reads the metadata stored in its file and looks for Markers: things that say the image was generated or edited with AI. This page describes the rules it follows. It shows nothing from this site.', 'ai-media-inspector' ) . '</p>';

		self::markers();
		self::precedence();
		self::provenance();
		self::limits();

		/* translators: %s: version of the detection rules, such as "1.1". */
		echo '<p>' . esc_html( sprintf( __( 'Rules version: %s', 'ai-media-inspector' ), PhpDetector::RULES_VERSION ) ) . '</p>';
		echo '</div>';
	}

	/**
	 * The Marker table, one row per Signal kind of the Rule catalogue.
	 */
	public static function markers(): void {
		$rows = '';
		foreach ( SignalKind::cases() as $kind ) {
			$rule       = RuleCatalogue::rule( $kind );
			$containers = array_map( static fn( Container $c ): string => Wording::container( $c ), $rule->containers );

			$leads_to = self::leads_to( $rule );

			$rows .= sprintf(
				'<tr><th scope="row">%1$s</th><td><p>%2$s</p><p>%3$s</p></td><td><p>%4$s</p><p>%5$s</p></td><td><p>%6$s</p></td></tr>',
				esc_html( Wording::kind( $kind ) ),
				/* translators: %s: list of containers, such as "XMP and C2PA manifest". */
				esc_html( sprintf( __( 'Read from: %s.', 'ai-media-inspector' ), wp_sprintf_l( '%l', $containers ) ) ),
				esc_html( self::where( $kind ) ),
				esc_html( $leads_to ),
				esc_html( self::note( $kind ) ),
				esc_html( self::stored( $rule->stored ) )
			);
		}

		printf(
			'<h2 id="aimi-rules-markers">%1$s</h2>'
				. '<p>%2$s</p>'
				. '<table class="widefat striped aimi-rules__markers" aria-labelledby="aimi-rules-markers">'
				. '<thead><tr><th scope="col">%3$s</th><th scope="col">%4$s</th><th scope="col">%5$s</th><th scope="col">%6$s</th></tr></thead>'
				. '<tbody>%7$s</tbody></table>',
			esc_html__( 'What is read', 'ai-media-inspector' ),
			esc_html__( 'Formats read: JPEG, PNG, WebP, AVIF and HEIC/HEIF. Each Marker found becomes a Signal, listed in the technical details of the image. Some Signals are kept only as information for the technical details: they are not Markers and never change the status.', 'ai-media-inspector' ),
			esc_html__( 'Signal kind', 'ai-media-inspector' ),
			esc_html__( 'Where it is read', 'ai-media-inspector' ),
			esc_html__( 'What it leads to', 'ai-media-inspector' ),
			esc_html__( 'What is stored', 'ai-media-inspector' ),
			$rows // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);
	}

	/**
	 * What a Rule leads to, in one sentence.
	 *
	 * @param Rule $rule Rule.
	 */
	public static function leads_to( Rule $rule ): string {
		if ( $rule->decides() && null !== $rule->confidence ) {
			$statuses = array_map( static fn( Status $s ): string => Wording::detected( $s ), $rule->statuses );

			return sprintf(
				/* translators: 1: one or more statuses, such as "Generated with AI", 2: confidence, such as "Medium". */
				__( '%1$s, with confidence up to %2$s.', 'ai-media-inspector' ),
				wp_sprintf_l( '%l', $statuses ),
				Wording::confidence( $rule->confidence )
			);
		}

		return __( 'Information only: shown in the technical details, never changes the status.', 'ai-media-inspector' );
	}

	/**
	 * Where a kind is read, in detail.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	public static function where( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'The IPTC Digital Source Type in the file’s XMP, and the Digital Source Type of the actions in a C2PA manifest: the active manifest, which describes the file itself, and its ingredients, the files it was made from.', 'ai-media-inspector' ),
			SignalKind::GenerationParameters => __( 'Settings that image generators write: PNG text chunks with their own keywords (those of Stable Diffusion web UIs, ComfyUI and InvokeAI), NovelAI’s settings in a Comment chunk next to its Software name, and EXIF fields only when their content has a recognisable structure (the user comment of Stable Diffusion web UIs and NovelAI, and the fields where ComfyUI writes its workflow).', 'ai-media-inspector' ),
			SignalKind::IptcAiField          => __( 'The IPTC fields AI System Used and AI Prompt Information in the file’s XMP, when one of them is filled in.', 'ai-media-inspector' ),
			SignalKind::KnownGenerator       => __( 'Fields that state the software used: Creator Tool and Software in XMP, Software in EXIF and in PNG text, Originating Program in IPTC, and the claim generator of a C2PA manifest. The list of names can be changed with the aimi_known_generators filter.', 'ai-media-inspector' ),
			SignalKind::IptcAiInformation    => __( 'The IPTC fields AI Prompt Writer Name and AI System Version Used in the file’s XMP.', 'ai-media-inspector' ),
			SignalKind::AiDisclosure         => __( 'An AI disclosure assertion in a C2PA manifest.', 'ai-media-inspector' ),
		};
	}

	/**
	 * What a kind means for the status, beyond the statuses it can give.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	public static function note( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'trainedAlgorithmicMedia, and C2PA’s trainedAlgorithmicData, give Generated with AI; compositeWithTrainedAlgorithmicMedia and compositeSynthetic give Edited with AI; composite and virtualRecording give Needs review. Any other value, digitalCapture and algorithmicMedia included, is not a Marker.', 'ai-media-inspector' ),
			SignalKind::GenerationParameters => __( 'They are written by the generator itself, so they can confirm AI on their own.', 'ai-media-inspector' ),
			SignalKind::IptcAiField          => __( 'They say AI was used, not whether the image was generated or edited.', 'ai-media-inspector' ),
			SignalKind::KnownGenerator       => __( 'A name alone never confirms AI: a person should look at the image.', 'ai-media-inspector' ),
			SignalKind::IptcAiInformation    => __( 'A prompt writer’s name or a system version carries no AI claim of its own.', 'ai-media-inspector' ),
			SignalKind::AiDisclosure         => __( 'It describes how AI was used, as the manifest states it.', 'ai-media-inspector' ),
		};
	}

	/**
	 * What a Signal keeps from the file.
	 *
	 * @param StoredValue $stored What is stored.
	 */
	public static function stored( StoredValue $stored ): string {
		return match ( $stored ) {
			/* translators: %d: maximum length in bytes. */
			StoredValue::SourceType        => sprintf( __( 'The value as written in the file, up to %d bytes.', 'ai-media-inspector' ), Signal::MAX_VALUE_LENGTH ),
			StoredValue::FieldName         => __( 'Only the field’s name, never its text: a prompt is never stored or shown.', 'ai-media-inspector' ),
			/* translators: %d: maximum length in bytes. */
			StoredValue::Software          => sprintf( __( 'The software field’s value that names the tool, up to %d bytes.', 'ai-media-inspector' ), Signal::MAX_VALUE_LENGTH ),
			StoredValue::DisclosureSummary => __( 'Only the model type and the level of human oversight it states, or that it is present.', 'ai-media-inspector' ),
		};
	}

	/**
	 * The precedence ladder and what gives Needs review.
	 */
	public static function precedence(): void {
		$steps = '';
		foreach ( Precedence::cases() as $step ) {
			$steps .= '<li>' . esc_html( self::step( $step ) ) . '</li>';
		}

		$rules = self::precedence_rules();

		$review = self::review_cases();

		printf(
			'<h2>%1$s</h2><p>%2$s</p><ol>%3$s</ol><ul>%4$s</ul><h3>%5$s</h3><ul>%6$s</ul>',
			esc_html__( 'When there are several Markers', 'ai-media-inspector' ),
			esc_html__( 'The highest step decides the status, from the first:', 'ai-media-inspector' ),
			$steps, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			self::items( $rules ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
			esc_html__( 'What gives Needs review rather than Generated or Edited with AI', 'ai-media-inspector' ),
			self::items( $review ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
		);
	}

	/**
	 * The words of one step of the ladder.
	 *
	 * @param Precedence $step Step.
	 */
	public static function step( Precedence $step ): string {
		return match ( $step ) {
			Precedence::C2paActiveSourceType => __( 'A Digital Source Type in the C2PA active manifest.', 'ai-media-inspector' ),
			Precedence::XmpSourceType        => __( 'A Digital Source Type in XMP.', 'ai-media-inspector' ),
			Precedence::GenerationParameters => __( 'Generation parameters, in PNG text or EXIF.', 'ai-media-inspector' ),
			Precedence::C2paIngredient       => __( 'A Marker in a C2PA ingredient: the ingredient’s status when the file is an edit of it, Edited with AI when a generated or edited ingredient was placed into the file, otherwise Needs review.', 'ai-media-inspector' ),
			Precedence::IptcAiField          => __( 'An IPTC AI field.', 'ai-media-inspector' ),
			Precedence::KnownGenerator       => __( 'A Known generator name in a software field.', 'ai-media-inspector' ),
		};
	}

	/**
	 * The four Provenance combinations (ADR 0017).
	 */
	public static function provenance(): void {
		$rows = '';
		foreach ( self::provenance_rows() as list( $combination, $meaning ) ) {
			$rows .= sprintf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $combination ), esc_html( $meaning ) );
		}

		$counts = self::items( self::provenance_counts() );

		printf(
			'<h2 id="aimi-rules-provenance">%1$s</h2>'
				. '<p>%2$s</p>'
				. '<table class="widefat striped aimi-rules__provenance" aria-labelledby="aimi-rules-provenance">'
				. '<thead><tr><th scope="col">%3$s</th><th scope="col">%4$s</th></tr></thead><tbody>%5$s</tbody></table>'
				. '<ul>%6$s</ul>',
			esc_html__( 'Provenance combinations', 'ai-media-inspector' ),
			esc_html__( 'Which of the two provenance standards a file carries is a separate question from its status. It says the metadata is there, not that it declares AI: cameras and editing software write it too.', 'ai-media-inspector' ),
			esc_html__( 'Combination', 'ai-media-inspector' ),
			esc_html__( 'Meaning', 'ai-media-inspector' ),
			$rows, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			$counts // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
		);
	}

	/**
	 * What the plugin cannot tell (ADR 0019).
	 */
	public static function limits(): void {
		$limits = self::items( self::limit_items() );

		printf(
			'<h2>%1$s</h2><ul>%2$s</ul>',
			esc_html__( 'What it cannot tell', 'ai-media-inspector' ),
			$limits // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
		);
	}

	/**
	 * List items, escaped.
	 *
	 * @param string[] $texts Texts.
	 */
	public static function items( array $texts ): string {
		return '<li>' . implode( '</li><li>', array_map( 'esc_html', $texts ) ) . '</li>';
	}

	/**
	 * How the ladder is applied.
	 *
	 * @return string[]
	 */
	public static function precedence_rules(): array {
		return array(
			__( 'Only Markers that indicate AI take part: a Digital Source Type such as digitalCapture beside a filled-in IPTC AI field still gives Needs review.', 'ai-media-inspector' ),
			__( 'Within the same step, Generated with AI comes before Edited with AI, which comes before Needs review.', 'ai-media-inspector' ),
			__( 'A Manual choice always comes before all of them, and no scan changes it.', 'ai-media-inspector' ),
		);
	}

	/**
	 * What gives Needs review.
	 *
	 * @return string[]
	 */
	public static function review_cases(): array {
		return array(
			__( 'A Known generator name or an IPTC AI field, without a Marker from a higher step.', 'ai-media-inspector' ),
			__( 'The Digital Source Type values composite and virtualRecording.', 'ai-media-inspector' ),
			__( 'A Marker in a C2PA ingredient whose relationship to the file cannot be told.', 'ai-media-inspector' ),
			__( 'A C2PA manifest whose signature a signature verifier found invalid, unless a source outside C2PA gives Generated with AI or Edited with AI. After a failure only in an ingredient’s manifest, every Marker from an ingredient gives Needs review at most.', 'ai-media-inspector' ),
			__( 'An image that now points to a different file with no Marker, when the file read before had one.', 'ai-media-inspector' ),
		);
	}

	/**
	 * The four Provenance combinations: label and meaning.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provenance_rows(): array {
		return array(
			'both'    => array( __( 'IPTC and C2PA', 'ai-media-inspector' ), __( 'The file carries both standards.', 'ai-media-inspector' ) ),
			'iptc'    => array( __( 'IPTC only', 'ai-media-inspector' ), __( 'The file carries a Digital Source Type in its XMP and no C2PA.', 'ai-media-inspector' ) ),
			'c2pa'    => array( __( 'C2PA only', 'ai-media-inspector' ), __( 'The file carries C2PA and no Digital Source Type in its XMP.', 'ai-media-inspector' ) ),
			'neither' => array( __( 'Neither', 'ai-media-inspector' ), __( 'The file carries neither standard. This does not mean the image is not AI.', 'ai-media-inspector' ) ),
		);
	}

	/**
	 * When IPTC and C2PA count.
	 *
	 * @return string[]
	 */
	public static function provenance_counts(): array {
		return array(
			__( 'IPTC counts when the file’s XMP carries a Digital Source Type, whatever its value, digitalCapture included. A Digital Source Type only inside a C2PA manifest counts as C2PA, not as IPTC.', 'ai-media-inspector' ),
			__( 'C2PA counts when a manifest store is embedded in the file, readable or not, or when the file carries only a Remote manifest reference, an address of a manifest stored elsewhere, which is never retrieved.', 'ai-media-inspector' ),
		);
	}

	/**
	 * What the plugin cannot tell.
	 *
	 * @return string[]
	 */
	public static function limit_items(): array {
		return array(
			__( 'It reads metadata only. It never looks at the pixels, so it cannot see invisible watermarks such as SynthID, and it never uses the network.', 'ai-media-inspector' ),
			__( 'Metadata is easily lost: many apps, sites and image optimisation plugins remove it. An image made with AI can carry no Marker at all.', 'ai-media-inspector' ),
			__( '“No marker found” never means the image is not AI.', 'ai-media-inspector' ),
			__( 'Only a Manual choice, made by a person, can say an image is not AI.', 'ai-media-inspector' ),
			__( 'The signature of a C2PA manifest is checked only by a signature verifier, when one is configured; otherwise it is “Not verified”.', 'ai-media-inspector' ),
			__( 'The plugin supports the disclosure of AI-generated and AI-edited images under the EU AI Act. It does not guarantee compliance: whoever publishes an image remains responsible for it.', 'ai-media-inspector' ),
		);
	}
}
