<?php
/**
 * The How it works tab of Media > AI analysis.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin;

use AiMediaInspector\Detection\DeclaredWatermarks;
use AiMediaInspector\Detection\ImageFormat;
use AiMediaInspector\Detection\KnownGenerators;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\EffectiveStatus;
use AiMediaInspector\Domain\Precedence;
use AiMediaInspector\Domain\Rule;
use AiMediaInspector\Domain\RuleCatalogue;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\StoredValue;

use const AiMediaInspector\PLUGIN_FILE;
use const AiMediaInspector\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * The How it works tab (`upload_files`, ADR 0019): the formats read, a
 * card per Signal kind, the precedence ladder, what gives Needs review, the
 * four Provenance combinations and what the plugin cannot tell, beside a
 * table of contents. Rules, not data: it reads nothing from the site. The
 * formats come from the detector's ImageFormat and the cards from the Rule
 * catalogue; every match here is exhaustive, so a new kind or format
 * without its words fails PHPStan as the catalogue does.
 */
final class HowItWorksPage {

	public const HANDLE = 'aimi-how-it-works';

	/**
	 * Loads the tab's stylesheet; AdminPage calls it on this tab only.
	 */
	public function enqueue(): void {
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/how-it-works.css', PLUGIN_FILE ), array(), VERSION );
	}

	/**
	 * Prints the tab: a table of contents beside the sections, which become
	 * one column, contents first, on narrow screens.
	 */
	public function render(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		$sections = array(
			'markers'    => __( 'What is read', 'ai-media-inspector' ),
			'precedence' => __( 'When there are several Markers', 'ai-media-inspector' ),
			'review'     => __( 'What gives Needs review', 'ai-media-inspector' ),
			'provenance' => __( 'Provenance combinations', 'ai-media-inspector' ),
			'limits'     => __( 'What it cannot tell', 'ai-media-inspector' ),
		);

		$links = '';
		foreach ( $sections as $id => $title ) {
			$links .= sprintf( '<li><a href="#aimi-how-%1$s">%2$s</a></li>', esc_attr( $id ), esc_html( $title ) );
		}

		printf(
			'<div class="aimi-how"><nav class="aimi-how__toc" aria-labelledby="aimi-how-toc-title"><p class="aimi-how__toc-title" id="aimi-how-toc-title">%1$s</p><ol>%2$s</ol><p class="aimi-how__version">%3$s</p></nav><div class="aimi-how__doc">',
			esc_html__( 'On this page', 'ai-media-inspector' ),
			$links, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			/* translators: %s: version of the detection rules. */
			esc_html( sprintf( __( 'Rules version: %s', 'ai-media-inspector' ), PhpDetector::RULES_VERSION ) )
		);

		echo '<p class="aimi-how__lead">' . esc_html__( 'When an image is uploaded, or analysed again in a scan, the plugin reads the metadata stored in its file and looks for Markers: things that say the image was generated or edited with AI. This page describes the rules it follows. It shows nothing from this site.', 'ai-media-inspector' ) . '</p>';
		self::formats();

		self::markers( $sections['markers'] );
		self::precedence( $sections['precedence'] );
		self::review( $sections['review'] );
		self::provenance( $sections['provenance'] );
		self::limits( $sections['limits'] );

		echo '</div></div>';
	}

	/**
	 * The formats the detector reads, from its own list, and what happens
	 * to any other.
	 */
	private static function formats(): void {
		$formats = '';
		foreach ( ImageFormat::cases() as $format ) {
			$formats .= '<li>' . esc_html( Wording::format( $format ) ) . '</li>';
		}

		printf(
			'<div class="aimi-how__formats"><p class="aimi-how__formats-title" id="aimi-how-formats">%1$s</p><ul class="aimi-how__format-list" role="list" aria-labelledby="aimi-how-formats">%2$s</ul><p>%3$s</p></div>',
			esc_html__( 'Formats read', 'ai-media-inspector' ),
			$formats, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			/* translators: %s: the status of a file in any other format, "Unsupported format". */
			esc_html( sprintf( __( 'Any other format is shown as “%s”.', 'ai-media-inspector' ), Wording::effective( EffectiveStatus::Unsupported ) ) )
		);
	}

	/**
	 * Opens a section: its anchor, its one `h2` and its lead sentence.
	 *
	 * @param string $id    Section id, without the prefix.
	 * @param string $title Section title.
	 * @param string $lead  Lead sentence.
	 */
	private static function open_section( string $id, string $title, string $lead ): void {
		printf(
			'<section class="aimi-how__section" id="aimi-how-%1$s" aria-labelledby="aimi-how-%1$s-title"><h2 id="aimi-how-%1$s-title">%2$s</h2><p class="aimi-how__lead">%3$s</p>',
			esc_attr( $id ),
			esc_html( $title ),
			esc_html( $lead )
		);
	}

	/**
	 * One card per Signal kind of the Rule catalogue.
	 *
	 * @param string $title Section title.
	 */
	private static function markers( string $title ): void {
		self::open_section( 'markers', $title, __( 'Each Marker found becomes a Signal, listed in the technical details of the image: the one that decided the status first, then the others that point to AI, then other information. Information-only Signals are not Markers and never change the status.', 'ai-media-inspector' ) );

		foreach ( SignalKind::cases() as $kind ) {
			$rule       = RuleCatalogue::rule( $kind );
			$containers = array_map( static fn( Container $c ): string => Wording::container( $c ), $rule->containers );

			printf(
				'<div class="aimi-how__card"><h3>%1$s</h3><ul class="aimi-how__outcome" role="list" aria-label="%2$s">%3$s</ul><p>%4$s</p><dl>'
					. '<dt>%5$s</dt><dd><p>%6$s</p><p>%7$s</p></dd><dt>%8$s</dt><dd><p>%9$s</p></dd></dl></div>',
				esc_html( Wording::kind( $kind ) ),
				esc_attr__( 'What it leads to', 'ai-media-inspector' ),
				self::outcome( $rule ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in outcome().
				esc_html( self::note( $kind ) ),
				esc_html__( 'Where it is read', 'ai-media-inspector' ),
				/* translators: %s: list of containers, such as "XMP and C2PA manifest". */
				esc_html( sprintf( __( 'Read from: %s.', 'ai-media-inspector' ), wp_sprintf_l( '%l', $containers ) ) ),
				esc_html( self::where( $kind ) ),
				esc_html__( 'What is stored', 'ai-media-inspector' ),
				esc_html( self::stored( $rule->stored ) )
			);
		}

		echo '</section>';
	}

	/**
	 * What a kind leads to, as list items in words: each status it can
	 * give and its highest confidence, or Information only.
	 *
	 * @param Rule $rule Rule.
	 */
	private static function outcome( Rule $rule ): string {
		if ( ! $rule->decides() || null === $rule->confidence ) {
			return '<li class="aimi-how__tag aimi-how__tag--info">' . esc_html__( 'Information only: never changes the status', 'ai-media-inspector' ) . '</li>';
		}

		$tags = '';
		foreach ( $rule->statuses as $status ) {
			$tags .= sprintf( '<li class="aimi-how__tag aimi-how__tag--%1$s">%2$s</li>', esc_attr( $status->value ), esc_html( Wording::detected( $status ) ) );
		}

		return $tags . sprintf(
			'<li class="aimi-how__tag">%s</li>',
			/* translators: %s: confidence, such as "Medium". */
			esc_html( sprintf( __( 'Confidence up to %s', 'ai-media-inspector' ), Wording::confidence( $rule->confidence ) ) )
		);
	}

	/**
	 * Where a kind is read, in detail.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	private static function where( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'The IPTC Digital Source Type in the file’s XMP or in a PNG text chunk of its own, as ImageMagick writes it, and the Digital Source Type of the actions in a C2PA manifest: the active manifest, which describes the file itself, and its ingredients, the files it was made from.', 'ai-media-inspector' ),
			SignalKind::AigcLabel            => __( 'The machine-readable label that Chinese providers write under the standard GB 45438-2025: the AIGC property in the file’s XMP, the EXIF user comment when it holds the label, and the PNG text chunk named AIGC, up to 64 KiB each. It is separate from IPTC and C2PA, and it is not the label this plugin can show on the site.', 'ai-media-inspector' ),
			SignalKind::GenerationParameters => __( 'Settings that image generators write: PNG text chunks with their own keywords (those of Stable Diffusion web UIs, ComfyUI and InvokeAI), NovelAI’s settings in a Comment chunk next to its Software name, and EXIF fields only when their content has a recognisable structure (the user comment of Stable Diffusion web UIs and NovelAI, and the fields where ComfyUI writes its workflow).', 'ai-media-inspector' ),
			SignalKind::IptcAiField          => __( 'The IPTC fields AI System Used and AI Prompt Information in the file’s XMP, or in the PNG text chunks ImageMagick copies them to, when one of them is filled in.', 'ai-media-inspector' ),
			/* translators: %s: names of AI image generators, separated by commas. */
			SignalKind::KnownGenerator       => sprintf( __( 'Fields that state the software used: Creator Tool and Software in XMP or in the PNG text chunks ImageMagick copies them to, Software in EXIF and in PNG text, Originating Program in IPTC, and, in the active C2PA manifest, the claim generator and the software agent of its actions. When one field names both a company and its product, such as “Azure OpenAI DALL-E”, only the product counts as the AI tool. The built-in list of names is: %s. It can be changed with the aimi_known_generators filter.', 'ai-media-inspector' ), implode( ', ', KnownGenerators::DEFAULTS ) ),
			SignalKind::AiMention            => __( 'Free text that a person may have typed: descriptions, titles, headlines, credits, instructions and comments in XMP, IPTC, EXIF, PNG text and JPEG comments, up to 64 KiB each. The plugin looks for names of AI tools that are not ordinary words, such as Midjourney or Stable Diffusion, and for phrases in English and Italian such as “AI generated”. The lists can be changed with the aimi_ai_mention_names and aimi_ai_mention_phrases filters.', 'ai-media-inspector' ),
			SignalKind::IptcAiInformation    => __( 'The IPTC fields AI Prompt Writer Name and AI System Version Used in the file’s XMP, or in the PNG text chunks ImageMagick copies them to.', 'ai-media-inspector' ),
			SignalKind::AiDisclosure         => __( 'An AI disclosure assertion in a C2PA manifest.', 'ai-media-inspector' ),
			SignalKind::DeclaredWatermark    => __( 'The active C2PA manifest only, never its ingredients: an action that says an invisible watermark was inserted, or a soft binding whose algorithm, such as Adobe TrustMark, is a watermark in the C2PA list of algorithms.', 'ai-media-inspector' ),
		};
	}

	/**
	 * What a kind means for the status, beyond the statuses it can give.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	private static function note( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'trainedAlgorithmicMedia, and C2PA’s trainedAlgorithmicData, give Generated with AI; compositeWithTrainedAlgorithmicMedia and compositeSynthetic give Edited with AI; composite and virtualRecording give Needs review. Any other value, digitalCapture and algorithmicMedia included, is not a Marker.', 'ai-media-inspector' ),
			SignalKind::AigcLabel            => __( 'Only a Label value of 1 states that the content is generated or synthesised, and gives Generated with AI. Any other value, a missing one or a label that cannot be read gives Needs review.', 'ai-media-inspector' ),
			SignalKind::GenerationParameters => __( 'They are written by the generator itself, so they can confirm AI on their own.', 'ai-media-inspector' ),
			SignalKind::IptcAiField          => __( 'They say AI was used, not whether the image was generated or edited.', 'ai-media-inspector' ),
			SignalKind::KnownGenerator       => __( 'A name alone never confirms AI: a person should look at the image.', 'ai-media-inspector' ),
			SignalKind::AiMention            => __( 'Words in a text never confirm AI: a person should look at the image. A phrase right after a negation, such as “not AI generated”, is ignored, and it does not mean the image is not AI.', 'ai-media-inspector' ),
			SignalKind::IptcAiInformation    => __( 'A prompt writer’s name or a system version carries no AI claim of its own.', 'ai-media-inspector' ),
			SignalKind::AiDisclosure         => __( 'It describes how AI was used, as the manifest states it.', 'ai-media-inspector' ),
			SignalKind::DeclaredWatermark    => __( 'The Content Credentials declare the watermark; the plugin does not look for it in the pixels. It does not mean the image is AI: photos can carry one too.', 'ai-media-inspector' ),
		};
	}

	/**
	 * What a Signal keeps from the file.
	 *
	 * @param StoredValue $stored What is stored.
	 */
	private static function stored( StoredValue $stored ): string {
		return match ( $stored ) {
			/* translators: %d: maximum length in bytes. */
			StoredValue::SourceType        => sprintf( __( 'The value as written in the file, up to %d bytes.', 'ai-media-inspector' ), Signal::MAX_VALUE_LENGTH ),
			StoredValue::LabelStatement    => __( 'Only whether the label states generated content or is uncertain, never the provider’s code or the content numbers in it.', 'ai-media-inspector' ),
			StoredValue::FieldName         => __( 'Only the field’s name, never its text: a prompt is never stored or shown.', 'ai-media-inspector' ),
			StoredValue::FieldNameAndTool  => __( 'Only the field’s name and, for AI System Used, the names of known AI tools found in it, never the field’s text: a prompt is never stored or shown.', 'ai-media-inspector' ),
			/* translators: %d: maximum length in bytes. */
			StoredValue::Software          => sprintf( __( 'The software field’s value that names the tool, up to %d bytes.', 'ai-media-inspector' ), Signal::MAX_VALUE_LENGTH ),
			StoredValue::Mention           => __( 'Only the field’s name and the listed name or phrase that was found, never the text around it.', 'ai-media-inspector' ),
			StoredValue::DisclosureSummary => __( 'Only the model type and the level of human oversight it states, or that it is present.', 'ai-media-inspector' ),
			/* translators: %d: maximum length in bytes. */
			StoredValue::WatermarkAlgorithm => sprintf( __( 'Only the name of the watermark’s algorithm, up to %d bytes, or that none is named.', 'ai-media-inspector' ), DeclaredWatermarks::MAX_NAME_LENGTH ),
		};
	}

	/**
	 * The precedence ladder, as a numbered stepper.
	 *
	 * @param string $title Section title.
	 */
	private static function precedence( string $title ): void {
		self::open_section( 'precedence', $title, __( 'The highest step decides the status, from the first:', 'ai-media-inspector' ) );

		$steps = '';
		foreach ( Precedence::cases() as $step ) {
			$steps .= '<li>' . esc_html( self::step( $step ) ) . '</li>';
		}

		$rules = self::items(
			array(
				__( 'Only Markers that indicate AI take part: a Digital Source Type such as digitalCapture beside a filled-in IPTC AI field still gives Needs review.', 'ai-media-inspector' ),
				__( 'Within the same step, Generated with AI comes before Edited with AI, which comes before Needs review.', 'ai-media-inspector' ),
				__( 'A Manual choice always comes before all of them, and no scan changes it.', 'ai-media-inspector' ),
			)
		);

		printf(
			'<ol class="aimi-how__steps" role="list">%1$s</ol><ul>%2$s</ul></section>',
			$steps, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			$rules // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
		);
	}

	/**
	 * What gives Needs review rather than Generated or Edited with AI.
	 *
	 * @param string $title Section title.
	 */
	private static function review( string $title ): void {
		self::open_section( 'review', $title, __( 'These cases give Needs review rather than Generated or Edited with AI, so that a person looks at the image:', 'ai-media-inspector' ) );

		$items = self::items(
			array(
				__( 'An IPTC AI field, an uncertain or unreadable AIGC label, a Known generator name or an AI mention in free text, without a Marker from a higher step.', 'ai-media-inspector' ),
				__( 'The Digital Source Type values composite and virtualRecording.', 'ai-media-inspector' ),
				__( 'A Marker in a C2PA ingredient whose relationship to the file cannot be told.', 'ai-media-inspector' ),
				__( 'A C2PA manifest whose signature a signature verifier found invalid, unless a source outside C2PA gives Generated with AI or Edited with AI. After a failure only in an ingredient’s manifest, every Marker from an ingredient gives Needs review at most.', 'ai-media-inspector' ),
				__( 'An image that now points to a different file with no Marker, when the file read before had one.', 'ai-media-inspector' ),
			)
		);

		printf(
			'<ul>%s</ul></section>',
			$items // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
		);
	}

	/**
	 * The words of one step of the ladder.
	 *
	 * @param Precedence $step Step.
	 */
	private static function step( Precedence $step ): string {
		return match ( $step ) {
			Precedence::C2paActiveSourceType => __( 'A Digital Source Type in the C2PA active manifest.', 'ai-media-inspector' ),
			Precedence::XmpSourceType        => __( 'A Digital Source Type in XMP.', 'ai-media-inspector' ),
			Precedence::PngPropertySourceType => __( 'A Digital Source Type in a PNG text chunk of its own, as ImageMagick writes it.', 'ai-media-inspector' ),
			Precedence::AigcLabel            => __( 'An AIGC label that states generated content.', 'ai-media-inspector' ),
			Precedence::GenerationParameters => __( 'Generation parameters, in PNG text or EXIF.', 'ai-media-inspector' ),
			Precedence::C2paIngredient       => __( 'A Marker in a C2PA ingredient: the ingredient’s status when the file is an edit of it, Edited with AI when a generated or edited ingredient was placed into the file, otherwise Needs review.', 'ai-media-inspector' ),
			Precedence::IptcAiField          => __( 'An IPTC AI field, or an AIGC label that is uncertain or cannot be read.', 'ai-media-inspector' ),
			Precedence::KnownGenerator       => __( 'A Known generator name in a software field.', 'ai-media-inspector' ),
			Precedence::AiMention            => __( 'An AI mention in free text.', 'ai-media-inspector' ),
		};
	}

	/**
	 * The four Provenance combinations (ADR 0017), as a 2×2 matrix of IPTC
	 * yes/no by C2PA yes/no.
	 *
	 * @param string $title Section title.
	 */
	private static function provenance( string $title ): void {
		self::open_section( 'provenance', $title, __( 'Which of the two provenance standards a file carries is a separate question from its status.', 'ai-media-inspector' ) );

		$cell = static fn( string $name, string $meaning, string $modifier = '' ): string => sprintf(
			'<td%1$s><strong>%2$s</strong><br>%3$s</td>',
			'' === $modifier ? '' : ' class="aimi-how__matrix-' . esc_attr( $modifier ) . '"',
			esc_html( $name ),
			esc_html( $meaning )
		);

		$cells  = $cell( __( 'IPTC and C2PA', 'ai-media-inspector' ), __( 'The file carries both standards.', 'ai-media-inspector' ) )
			. $cell( __( 'IPTC only', 'ai-media-inspector' ), __( 'The file carries a Digital Source Type in its XMP, or in the PNG text chunk ImageMagick copies it to, and no C2PA.', 'ai-media-inspector' ) );
		$second = $cell( __( 'C2PA only', 'ai-media-inspector' ), __( 'The file carries C2PA and no Digital Source Type in its XMP or in a PNG text chunk.', 'ai-media-inspector' ) )
			. $cell( __( 'Neither', 'ai-media-inspector' ), __( 'The file carries neither standard. This does not mean the image is not AI.', 'ai-media-inspector' ), 'neither' );
		$counts = self::items(
			array(
				__( 'IPTC counts when the file carries a Digital Source Type in its XMP, or in the PNG text chunk ImageMagick copies it to, whatever its value, digitalCapture included. A Digital Source Type only inside a C2PA manifest counts as C2PA, not as IPTC.', 'ai-media-inspector' ),
				__( 'C2PA counts when a manifest store is embedded in the file, readable or not, or when the file carries only a Remote manifest reference, an address of a manifest stored elsewhere, which is never retrieved.', 'ai-media-inspector' ),
				__( 'The AI analysis section of an image says, for each standard, whether it declares AI, is present without declaring it, or was not found. A value that only asks for a review is not a declaration of AI. When one of the two already gives Generated with AI or Edited with AI, the other Markers that agree are listed as Confirmations, otherwise as Other AI traces.', 'ai-media-inspector' ),
			)
		);

		printf(
			'<p>%1$s</p><table class="aimi-how__matrix"><caption class="screen-reader-text">%2$s</caption>'
				. '<thead><tr><td></td><th scope="col">%3$s</th><th scope="col">%4$s</th></tr></thead>'
				. '<tbody><tr><th scope="row">%5$s</th>%7$s</tr><tr><th scope="row">%6$s</th>%8$s</tr></tbody></table>'
				. '<ul>%9$s</ul></section>',
			esc_html__( 'It says the metadata is there, not that it declares AI: cameras and editing software write it too.', 'ai-media-inspector' ),
			esc_html__( 'Provenance combinations: IPTC in the rows, C2PA in the columns', 'ai-media-inspector' ),
			esc_html__( 'C2PA: yes', 'ai-media-inspector' ),
			esc_html__( 'C2PA: no', 'ai-media-inspector' ),
			esc_html__( 'IPTC: yes', 'ai-media-inspector' ),
			esc_html__( 'IPTC: no', 'ai-media-inspector' ),
			$cells, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in $cell.
			$second, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in $cell.
			$counts // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
		);
	}

	/**
	 * What the plugin cannot tell (ADR 0019).
	 *
	 * @param string $title Section title.
	 */
	private static function limits( string $title ): void {
		self::open_section( 'limits', $title, __( 'A status is only as good as the metadata the file still carries.', 'ai-media-inspector' ) );

		$items = self::items(
			array(
				__( 'It reads metadata only. It never looks at the pixels, so it cannot see invisible watermarks such as SynthID, only report one that the Content Credentials declare, and it never uses the network.', 'ai-media-inspector' ),
				__( 'Metadata is easily lost: many apps, sites and image optimisation plugins remove it. An image made with AI can carry no Marker at all.', 'ai-media-inspector' ),
				__( '“No marker found” never means the image is not AI.', 'ai-media-inspector' ),
				__( 'Only a Manual choice, made by a person, can say an image is not AI.', 'ai-media-inspector' ),
				__( 'The signature of a C2PA manifest is checked only by a signature verifier, when one is configured; otherwise it is “Not verified”.', 'ai-media-inspector' ),
				__( 'The plugin supports the disclosure of AI-generated and AI-edited images under the EU AI Act. It does not guarantee compliance: whoever publishes an image remains responsible for it.', 'ai-media-inspector' ),
			)
		);

		printf(
			'<ul>%s</ul></section>',
			$items // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in items().
		);
	}

	/**
	 * List items, escaped.
	 *
	 * @param string[] $texts Texts.
	 */
	private static function items( array $texts ): string {
		return '<li>' . implode( '</li><li>', array_map( 'esc_html', $texts ) ) . '</li>';
	}
}
