<?php
/**
 * The How it works tab of Media > AI analysis.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Admin;

use Imprinta\Detection\DeclaredWatermarks;
use Imprinta\Detection\ImageFormat;
use Imprinta\Detection\KnownGenerators;
use Imprinta\Detection\PhpDetector;
use Imprinta\Domain\Container;
use Imprinta\Domain\EffectiveStatus;
use Imprinta\Domain\Precedence;
use Imprinta\Domain\Rule;
use Imprinta\Domain\RuleCatalogue;
use Imprinta\Domain\Signal;
use Imprinta\Domain\SignalKind;
use Imprinta\Domain\StoredValue;

use const Imprinta\PLUGIN_FILE;
use const Imprinta\VERSION;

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

	public const HANDLE = 'imprinta-how-it-works';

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
			'markers'    => __( 'What is read', 'imprinta-ai-image-provenance' ),
			'precedence' => __( 'When there are several Markers', 'imprinta-ai-image-provenance' ),
			'review'     => __( 'What gives Needs review', 'imprinta-ai-image-provenance' ),
			'provenance' => __( 'Provenance combinations', 'imprinta-ai-image-provenance' ),
			'limits'     => __( 'What it cannot tell', 'imprinta-ai-image-provenance' ),
		);

		$links = '';
		foreach ( $sections as $id => $title ) {
			$links .= sprintf( '<li><a href="#imprinta-how-%1$s">%2$s</a></li>', esc_attr( $id ), esc_html( $title ) );
		}

		printf(
			'<div class="imprinta-how"><nav class="imprinta-how__toc" aria-labelledby="imprinta-how-toc-title"><p class="imprinta-how__toc-title" id="imprinta-how-toc-title">%1$s</p><ol>%2$s</ol><p class="imprinta-how__version">%3$s</p></nav><div class="imprinta-how__doc">',
			esc_html__( 'On this page', 'imprinta-ai-image-provenance' ),
			$links, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			/* translators: %s: version of the detection rules. */
			esc_html( sprintf( __( 'Rules version: %s', 'imprinta-ai-image-provenance' ), PhpDetector::RULES_VERSION ) )
		);

		echo '<p class="imprinta-how__lead">' . esc_html__( 'When an image is uploaded, or analysed again in a scan, the plugin reads the metadata stored in its file and looks for Markers: things that say the image was generated or edited with AI. This page describes the rules it follows. It shows nothing from this site.', 'imprinta-ai-image-provenance' ) . '</p>';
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
			'<div class="imprinta-how__formats"><p class="imprinta-how__formats-title" id="imprinta-how-formats">%1$s</p><ul class="imprinta-how__format-list" role="list" aria-labelledby="imprinta-how-formats">%2$s</ul><p>%3$s</p></div>',
			esc_html__( 'Formats read', 'imprinta-ai-image-provenance' ),
			$formats, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			/* translators: %s: the status of a file in any other format, "Unsupported format". */
			esc_html( sprintf( __( 'Any other format is shown as “%s”.', 'imprinta-ai-image-provenance' ), Wording::effective( EffectiveStatus::Unsupported ) ) )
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
			'<section class="imprinta-how__section" id="imprinta-how-%1$s" aria-labelledby="imprinta-how-%1$s-title"><h2 id="imprinta-how-%1$s-title">%2$s</h2><p class="imprinta-how__lead">%3$s</p>',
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
		self::open_section( 'markers', $title, __( 'Each Marker found becomes a Signal, listed in the technical details of the image: the one that decided the status first, then the others that point to AI, then other information. Information-only Signals are not Markers and never change the status.', 'imprinta-ai-image-provenance' ) );

		foreach ( SignalKind::cases() as $kind ) {
			$rule       = RuleCatalogue::rule( $kind );
			$containers = array_map( static fn( Container $c ): string => Wording::container( $c ), $rule->containers );

			printf(
				'<div class="imprinta-how__card"><h3>%1$s</h3><ul class="imprinta-how__outcome" role="list" aria-label="%2$s">%3$s</ul><p>%4$s</p><dl>'
					. '<dt>%5$s</dt><dd><p>%6$s</p><p>%7$s</p></dd><dt>%8$s</dt><dd><p>%9$s</p></dd></dl></div>',
				esc_html( Wording::kind( $kind ) ),
				esc_attr__( 'What it leads to', 'imprinta-ai-image-provenance' ),
				self::outcome( $rule ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in outcome().
				esc_html( self::note( $kind ) ),
				esc_html__( 'Where it is read', 'imprinta-ai-image-provenance' ),
				/* translators: %s: list of containers, such as "XMP and C2PA manifest". */
				esc_html( sprintf( __( 'Read from: %s.', 'imprinta-ai-image-provenance' ), wp_sprintf_l( '%l', $containers ) ) ),
				esc_html( self::where( $kind ) ),
				esc_html__( 'What is stored', 'imprinta-ai-image-provenance' ),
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
			return '<li class="imprinta-how__tag imprinta-how__tag--info">' . esc_html__( 'Information only: never changes the status', 'imprinta-ai-image-provenance' ) . '</li>';
		}

		$tags = '';
		foreach ( $rule->statuses as $status ) {
			$tags .= sprintf( '<li class="imprinta-how__tag imprinta-how__tag--%1$s">%2$s</li>', esc_attr( $status->value ), esc_html( Wording::detected( $status ) ) );
		}

		return $tags . sprintf(
			'<li class="imprinta-how__tag">%s</li>',
			/* translators: %s: confidence, such as "Medium". */
			esc_html( sprintf( __( 'Confidence up to %s', 'imprinta-ai-image-provenance' ), Wording::confidence( $rule->confidence ) ) )
		);
	}

	/**
	 * Where a kind is read, in detail.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	private static function where( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'The IPTC Digital Source Type in the file’s XMP or in a PNG text chunk of its own, as ImageMagick writes it, and the Digital Source Type of the actions in a C2PA manifest: the active manifest, which describes the file itself, and its ingredients, the files it was made from.', 'imprinta-ai-image-provenance' ),
			SignalKind::AigcLabel            => __( 'The machine-readable label that Chinese providers write under the standard GB 45438-2025: the AIGC property in the file’s XMP, the EXIF user comment when it holds the label, and the PNG text chunk named AIGC, up to 64 KiB each. It is separate from IPTC and C2PA, and it is not the label this plugin can show on the site.', 'imprinta-ai-image-provenance' ),
			SignalKind::GenerationParameters => __( 'Settings that image generators write: PNG text chunks with their own keywords (those of Stable Diffusion web UIs, ComfyUI and InvokeAI), NovelAI’s settings in a Comment chunk next to its Software name, and EXIF fields only when their content has a recognisable structure (the user comment of Stable Diffusion web UIs and NovelAI, and the fields where ComfyUI writes its workflow).', 'imprinta-ai-image-provenance' ),
			SignalKind::IptcAiField          => __( 'The IPTC fields AI System Used and AI Prompt Information in the file’s XMP, or in the PNG text chunks ImageMagick copies them to, when one of them is filled in.', 'imprinta-ai-image-provenance' ),
			/* translators: %s: names of AI image generators, separated by commas. */
			SignalKind::KnownGenerator       => sprintf( __( 'Fields that state the software used: Creator Tool and Software in XMP or in the PNG text chunks ImageMagick copies them to, Software in EXIF and in PNG text, Originating Program in IPTC, and, in the active C2PA manifest, the claim generator and the software agent of its actions. When one field names both a company and its product, such as “Azure OpenAI DALL-E”, only the product counts as the AI tool. The built-in list of names is: %s. It can be changed with the imprinta_known_generators filter.', 'imprinta-ai-image-provenance' ), implode( ', ', KnownGenerators::DEFAULTS ) ),
			SignalKind::AiMention            => __( 'Free text that a person may have typed: descriptions, titles, headlines, credits, instructions and comments in XMP, IPTC, EXIF, PNG text and JPEG comments, up to 64 KiB each. The plugin looks for names of AI tools that are not ordinary words, such as Midjourney or Stable Diffusion, and for phrases in English and Italian such as “AI generated”. The lists can be changed with the imprinta_ai_mention_names and imprinta_ai_mention_phrases filters.', 'imprinta-ai-image-provenance' ),
			SignalKind::IptcAiInformation    => __( 'The IPTC fields AI Prompt Writer Name and AI System Version Used in the file’s XMP, or in the PNG text chunks ImageMagick copies them to.', 'imprinta-ai-image-provenance' ),
			SignalKind::AiDisclosure         => __( 'An AI disclosure assertion in a C2PA manifest.', 'imprinta-ai-image-provenance' ),
			SignalKind::DeclaredWatermark    => __( 'The active C2PA manifest only, never its ingredients: an action that says an invisible watermark was inserted, or a soft binding whose algorithm, such as Adobe TrustMark, is a watermark in the C2PA list of algorithms.', 'imprinta-ai-image-provenance' ),
		};
	}

	/**
	 * What a kind means for the status, beyond the statuses it can give.
	 *
	 * @param SignalKind $kind Signal kind.
	 */
	private static function note( SignalKind $kind ): string {
		return match ( $kind ) {
			SignalKind::DigitalSourceType    => __( 'trainedAlgorithmicMedia, and C2PA’s trainedAlgorithmicData, give Generated with AI; compositeWithTrainedAlgorithmicMedia and compositeSynthetic give Edited with AI; composite and virtualRecording give Needs review. Any other value, digitalCapture and algorithmicMedia included, is not a Marker.', 'imprinta-ai-image-provenance' ),
			SignalKind::AigcLabel            => __( 'Only a Label value of 1 states that the content is generated or synthesised, and gives Generated with AI. Any other value, a missing one or a label that cannot be read gives Needs review.', 'imprinta-ai-image-provenance' ),
			SignalKind::GenerationParameters => __( 'They are written by the generator itself, so they can confirm AI on their own.', 'imprinta-ai-image-provenance' ),
			SignalKind::IptcAiField          => __( 'They say AI was used, not whether the image was generated or edited.', 'imprinta-ai-image-provenance' ),
			SignalKind::KnownGenerator       => __( 'A name alone never confirms AI: a person should look at the image.', 'imprinta-ai-image-provenance' ),
			SignalKind::AiMention            => __( 'Words in a text never confirm AI: a person should look at the image. A phrase right after a negation, such as “not AI generated”, is ignored, and it does not mean the image is not AI.', 'imprinta-ai-image-provenance' ),
			SignalKind::IptcAiInformation    => __( 'A prompt writer’s name or a system version carries no AI claim of its own.', 'imprinta-ai-image-provenance' ),
			SignalKind::AiDisclosure         => __( 'It describes how AI was used, as the manifest states it.', 'imprinta-ai-image-provenance' ),
			SignalKind::DeclaredWatermark    => __( 'The Content Credentials declare the watermark; the plugin does not look for it in the pixels. It does not mean the image is AI: photos can carry one too.', 'imprinta-ai-image-provenance' ),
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
			StoredValue::SourceType        => sprintf( __( 'The value as written in the file, up to %d bytes.', 'imprinta-ai-image-provenance' ), Signal::MAX_VALUE_LENGTH ),
			StoredValue::LabelStatement    => __( 'Only whether the label states generated content or is uncertain, never the provider’s code or the content numbers in it.', 'imprinta-ai-image-provenance' ),
			StoredValue::FieldName         => __( 'Only the field’s name, never its text: a prompt is never stored or shown.', 'imprinta-ai-image-provenance' ),
			StoredValue::FieldNameAndTool  => __( 'Only the field’s name and, for AI System Used, the names of known AI tools found in it, never the field’s text: a prompt is never stored or shown.', 'imprinta-ai-image-provenance' ),
			/* translators: %d: maximum length in bytes. */
			StoredValue::Software          => sprintf( __( 'The software field’s value that names the tool, up to %d bytes.', 'imprinta-ai-image-provenance' ), Signal::MAX_VALUE_LENGTH ),
			StoredValue::Mention           => __( 'Only the field’s name and the listed name or phrase that was found, never the text around it.', 'imprinta-ai-image-provenance' ),
			StoredValue::DisclosureSummary => __( 'Only the model type and the level of human oversight it states, or that it is present.', 'imprinta-ai-image-provenance' ),
			/* translators: %d: maximum length in bytes. */
			StoredValue::WatermarkAlgorithm => sprintf( __( 'Only the name of the watermark’s algorithm, up to %d bytes, or that none is named.', 'imprinta-ai-image-provenance' ), DeclaredWatermarks::MAX_NAME_LENGTH ),
		};
	}

	/**
	 * The precedence ladder, as a numbered stepper.
	 *
	 * @param string $title Section title.
	 */
	private static function precedence( string $title ): void {
		self::open_section( 'precedence', $title, __( 'The highest step decides the status, from the first:', 'imprinta-ai-image-provenance' ) );

		$steps = '';
		foreach ( Precedence::cases() as $step ) {
			$steps .= '<li>' . esc_html( self::step( $step ) ) . '</li>';
		}

		$rules = self::items(
			array(
				__( 'Only Markers that indicate AI take part: a Digital Source Type such as digitalCapture beside a filled-in IPTC AI field still gives Needs review.', 'imprinta-ai-image-provenance' ),
				__( 'Within the same step, Generated with AI comes before Edited with AI, which comes before Needs review.', 'imprinta-ai-image-provenance' ),
				__( 'A Manual choice always comes before all of them, and no scan changes it.', 'imprinta-ai-image-provenance' ),
			)
		);

		printf(
			'<ol class="imprinta-how__steps" role="list">%1$s</ol><ul>%2$s</ul></section>',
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
		self::open_section( 'review', $title, __( 'These cases give Needs review rather than Generated or Edited with AI, so that a person looks at the image:', 'imprinta-ai-image-provenance' ) );

		$items = self::items(
			array(
				__( 'An IPTC AI field, an uncertain or unreadable AIGC label, a Known generator name or an AI mention in free text, without a Marker from a higher step.', 'imprinta-ai-image-provenance' ),
				__( 'The Digital Source Type values composite and virtualRecording.', 'imprinta-ai-image-provenance' ),
				__( 'A Marker in a C2PA ingredient whose relationship to the file cannot be told.', 'imprinta-ai-image-provenance' ),
				__( 'A C2PA manifest whose signature a signature verifier found invalid, unless a source outside C2PA gives Generated with AI or Edited with AI. After a failure only in an ingredient’s manifest, every Marker from an ingredient gives Needs review at most.', 'imprinta-ai-image-provenance' ),
				__( 'An image that now points to a different file with no Marker, when the file read before had one.', 'imprinta-ai-image-provenance' ),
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
			Precedence::C2paActiveSourceType => __( 'A Digital Source Type in the C2PA active manifest.', 'imprinta-ai-image-provenance' ),
			Precedence::XmpSourceType        => __( 'A Digital Source Type in XMP.', 'imprinta-ai-image-provenance' ),
			Precedence::PngPropertySourceType => __( 'A Digital Source Type in a PNG text chunk of its own, as ImageMagick writes it.', 'imprinta-ai-image-provenance' ),
			Precedence::AigcLabel            => __( 'An AIGC label that states generated content.', 'imprinta-ai-image-provenance' ),
			Precedence::GenerationParameters => __( 'Generation parameters, in PNG text or EXIF.', 'imprinta-ai-image-provenance' ),
			Precedence::C2paIngredient       => __( 'A Marker in a C2PA ingredient: the ingredient’s status when the file is an edit of it, Edited with AI when a generated or edited ingredient was placed into the file, otherwise Needs review.', 'imprinta-ai-image-provenance' ),
			Precedence::IptcAiField          => __( 'An IPTC AI field, or an AIGC label that is uncertain or cannot be read.', 'imprinta-ai-image-provenance' ),
			Precedence::KnownGenerator       => __( 'A Known generator name in a software field.', 'imprinta-ai-image-provenance' ),
			Precedence::AiMention            => __( 'An AI mention in free text.', 'imprinta-ai-image-provenance' ),
		};
	}

	/**
	 * The four Provenance combinations (ADR 0017), as a 2×2 matrix of IPTC
	 * yes/no by C2PA yes/no.
	 *
	 * @param string $title Section title.
	 */
	private static function provenance( string $title ): void {
		self::open_section( 'provenance', $title, __( 'Which of the two provenance standards a file carries is a separate question from its status.', 'imprinta-ai-image-provenance' ) );

		$cell = static fn( string $name, string $meaning, string $modifier = '' ): string => sprintf(
			'<td%1$s><strong>%2$s</strong><br>%3$s</td>',
			'' === $modifier ? '' : ' class="imprinta-how__matrix-' . esc_attr( $modifier ) . '"',
			esc_html( $name ),
			esc_html( $meaning )
		);

		$cells  = $cell( __( 'IPTC and C2PA', 'imprinta-ai-image-provenance' ), __( 'The file carries both standards.', 'imprinta-ai-image-provenance' ) )
			. $cell( __( 'IPTC only', 'imprinta-ai-image-provenance' ), __( 'The file carries a Digital Source Type in its XMP, or in the PNG text chunk ImageMagick copies it to, and no C2PA.', 'imprinta-ai-image-provenance' ) );
		$second = $cell( __( 'C2PA only', 'imprinta-ai-image-provenance' ), __( 'The file carries C2PA and no Digital Source Type in its XMP or in a PNG text chunk.', 'imprinta-ai-image-provenance' ) )
			. $cell( __( 'Neither', 'imprinta-ai-image-provenance' ), __( 'The file carries neither standard. This does not mean the image is not AI.', 'imprinta-ai-image-provenance' ), 'neither' );
		$counts = self::items(
			array(
				__( 'IPTC counts when the file carries a Digital Source Type in its XMP, or in the PNG text chunk ImageMagick copies it to, whatever its value, digitalCapture included. A Digital Source Type only inside a C2PA manifest counts as C2PA, not as IPTC.', 'imprinta-ai-image-provenance' ),
				__( 'C2PA counts when a manifest store is embedded in the file, readable or not, or when the file carries only a Remote manifest reference, an address of a manifest stored elsewhere, which is never retrieved.', 'imprinta-ai-image-provenance' ),
				__( 'The AI analysis section of an image says, for each standard, whether it declares AI, is present without declaring it, or was not found. A value that only asks for a review is not a declaration of AI. When one of the two already gives Generated with AI or Edited with AI, the other Markers that agree are listed as Confirmations, otherwise as Other AI traces.', 'imprinta-ai-image-provenance' ),
				__( 'For IPTC and C2PA, Not known instead of None found means that the file was not read in full or, for IPTC only, that a Digital Source Type, or the XMP that may hold one, could not be read. Such an image is not counted as Neither.', 'imprinta-ai-image-provenance' ),
			)
		);

		printf(
			'<p>%1$s</p><table class="imprinta-how__matrix"><caption class="screen-reader-text">%2$s</caption>'
				. '<thead><tr><td></td><th scope="col">%3$s</th><th scope="col">%4$s</th></tr></thead>'
				. '<tbody><tr><th scope="row">%5$s</th>%7$s</tr><tr><th scope="row">%6$s</th>%8$s</tr></tbody></table>'
				. '<ul>%9$s</ul></section>',
			esc_html__( 'It says the metadata is there, not that it declares AI: cameras and editing software write it too.', 'imprinta-ai-image-provenance' ),
			esc_html__( 'Provenance combinations: IPTC in the rows, C2PA in the columns', 'imprinta-ai-image-provenance' ),
			esc_html__( 'C2PA: yes', 'imprinta-ai-image-provenance' ),
			esc_html__( 'C2PA: no', 'imprinta-ai-image-provenance' ),
			esc_html__( 'IPTC: yes', 'imprinta-ai-image-provenance' ),
			esc_html__( 'IPTC: no', 'imprinta-ai-image-provenance' ),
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
		self::open_section( 'limits', $title, __( 'A status is only as good as the metadata the file still carries.', 'imprinta-ai-image-provenance' ) );

		$items = self::items(
			array(
				__( 'It reads metadata only. It never looks at the pixels, so it cannot see invisible watermarks such as SynthID, only report one that the Content Credentials declare, and it never uses the network.', 'imprinta-ai-image-provenance' ),
				__( 'Metadata is easily lost: many apps, sites and image optimisation plugins remove it. An image made with AI can carry no Marker at all.', 'imprinta-ai-image-provenance' ),
				__( '“No marker found” never means the image is not AI.', 'imprinta-ai-image-provenance' ),
				__( 'Only a Manual choice, made by a person, can say an image is not AI.', 'imprinta-ai-image-provenance' ),
				__( 'The signature of a C2PA manifest is checked only by a signature verifier, when one is configured; otherwise it is “Not verified”.', 'imprinta-ai-image-provenance' ),
				__( 'The plugin supports the disclosure of AI-generated and AI-edited images under the EU AI Act. It does not guarantee compliance: whoever publishes an image remains responsible for it.', 'imprinta-ai-image-provenance' ),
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
