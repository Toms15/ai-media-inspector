<?php
/**
 * PROTOTYPE, throwaway: layout variants of the How it works tab.
 *
 * Lives only on the branch prototype/how-it-works and never merges into main.
 * Question: "What should this page look like to be pleasant and clear to read?"
 *
 * Plan: the same route (Media > AI analysis > How it works) renders one of
 * five layouts, chosen with ?variant=, and a floating switcher bar (bottom
 * centre, ← label →, ←/→ keys) cycles them:
 *
 * - current: the page as it is on main, for comparison.
 * - A "Outcome-first": Signal kinds grouped by what they lead to (Generated
 *   or Edited with AI · Needs review at most · Information only), one compact
 *   card per kind with status and confidence as text+icon chips; where it is
 *   read and what is stored behind a <details>.
 * - B "Questions": FAQ sections led by the questions people ask, each
 *   answered briefly with the catalogue data inside, plus a question index.
 * - C "Docs layout": two columns with a sticky table of contents, a short
 *   lead per section, the precedence ladder as a vertical stepper and
 *   Provenance as a 2×2 matrix (IPTC yes/no × C2PA yes/no).
 * - D "Summary + deep dive": an "In short" box of key takeaways, one compact
 *   table (kind · leads to), every detail behind expand/collapse.
 *
 * Every rule fact comes from the Rule catalogue and HowItWorksPage's existing
 * strings; new strings are translatable and never claim compliance or that
 * "No marker found" means not AI. The variants and the switcher exist only
 * with WP_DEBUG and `manage_options`; anyone else gets the current page.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Admin\Prototype;

use AiMediaInspector\Admin\HowItWorksPage;
use AiMediaInspector\Admin\Wording;
use AiMediaInspector\Detection\PhpDetector;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Precedence;
use AiMediaInspector\Domain\Rule;
use AiMediaInspector\Domain\RuleCatalogue;
use AiMediaInspector\Domain\SignalKind;
use AiMediaInspector\Domain\Status;

use const AiMediaInspector\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the chosen variant and the switcher. Prototype only.
 */
final class HowItWorksVariants {

	/**
	 * Variants in switcher order.
	 *
	 * @return array<string, string>
	 */
	private static function variants(): array {
		return array(
			'current' => 'Current',
			'A'       => 'A (Outcome-first)',
			'B'       => 'B (Questions)',
			'C'       => 'C (Docs layout)',
			'D'       => 'D (Summary + deep dive)',
		);
	}

	/**
	 * Whether the prototype may show: WP_DEBUG and `manage_options` only.
	 */
	public static function active(): bool {
		return defined( 'WP_DEBUG' ) && WP_DEBUG && current_user_can( 'manage_options' );
	}

	/**
	 * The variant asked for; A when none or unknown.
	 */
	private static function current(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Prototype: only picks a layout.
		$asked = isset( $_GET['variant'] ) && is_string( $_GET['variant'] ) ? sanitize_text_field( wp_unslash( $_GET['variant'] ) ) : '';
		foreach ( array_keys( self::variants() ) as $key ) {
			if ( 0 === strcasecmp( $key, $asked ) ) {
				return $key;
			}
		}

		return 'A';
	}

	/**
	 * Prints the chosen variant and the switcher.
	 */
	public static function render(): void {
		$variant = self::current();
		$url     = plugins_url( '', PLUGIN_FILE );
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'aimi-prototype-how-it-works', $url . '/assets/css/prototype-how-it-works.css', array(), (string) filemtime( dirname( PLUGIN_FILE ) . '/assets/css/prototype-how-it-works.css' ) );
		wp_enqueue_script( 'aimi-prototype-switcher', $url . '/assets/js/prototype-switcher.js', array(), (string) filemtime( dirname( PLUGIN_FILE ) . '/assets/js/prototype-switcher.js' ), true );

		match ( $variant ) {
			'A'     => self::outcome_first(),
			'B'     => self::questions(),
			'C'     => self::docs_layout(),
			'D'     => self::summary(),
			default => HowItWorksPage::render_current(),
		};

		self::switcher( $variant );
	}

	/**
	 * The floating switcher bar.
	 *
	 * @param string $variant Current variant.
	 */
	private static function switcher( string $variant ): void {
		$variants = self::variants();
		printf(
			'<nav class="aimi-proto-switcher" aria-label="Prototype variants" data-variants="%1$s" data-current="%2$s">'
				. '<button type="button" class="aimi-proto-switcher__prev" aria-label="Previous variant">←</button>'
				. '<span class="aimi-proto-switcher__label" aria-live="polite">%3$s</span>'
				. '<button type="button" class="aimi-proto-switcher__next" aria-label="Next variant">→</button>'
				. '</nav>',
			esc_attr( (string) wp_json_encode( array_keys( $variants ) ) ),
			esc_attr( $variant ),
			esc_html( $variants[ $variant ] )
		);
	}

	// ---- Shared pieces ----

	/**
	 * The page's opening paragraph, as on main.
	 */
	private static function intro(): string {
		return __( 'When an image is uploaded, or analysed again in a scan, the plugin reads the metadata stored in its file and looks for Markers: things that say the image was generated or edited with AI. This page describes the rules it follows. It shows nothing from this site.', 'ai-media-inspector' );
	}

	/**
	 * The formats paragraph, as on main.
	 */
	private static function formats(): string {
		return __( 'Formats read: JPEG, PNG, WebP, AVIF and HEIC/HEIF. Each Marker found becomes a Signal, listed in the technical details of the image. Some Signals are kept only as information for the technical details: they are not Markers and never change the status.', 'ai-media-inspector' );
	}

	/**
	 * The rules version line.
	 */
	private static function version(): string {
		/* translators: %s: version of the detection rules, such as "1.1". */
		return '<p class="aimi-proto-version">' . esc_html( sprintf( __( 'Rules version: %s', 'ai-media-inspector' ), PhpDetector::RULES_VERSION ) ) . '</p>';
	}

	/**
	 * "Read from: XMP and C2PA manifest."
	 *
	 * @param Rule $rule Rule.
	 */
	private static function read_from( Rule $rule ): string {
		$containers = array_map( static fn( Container $c ): string => Wording::container( $c ), $rule->containers );

		/* translators: %s: list of containers, such as "XMP and C2PA manifest". */
		return sprintf( __( 'Read from: %s.', 'ai-media-inspector' ), wp_sprintf_l( '%l', $containers ) );
	}

	/**
	 * A text+icon chip for a status.
	 *
	 * @param Status $status Status.
	 */
	private static function status_chip( Status $status ): string {
		$icon = match ( $status ) {
			Status::Generated => 'dashicons-admin-customizer',
			Status::Edited    => 'dashicons-edit',
			Status::Review    => 'dashicons-visibility',
			default           => 'dashicons-minus',
		};

		return sprintf(
			'<span class="aimi-proto-chip aimi-proto-chip--%1$s"><span class="dashicons %2$s" aria-hidden="true"></span>%3$s</span>',
			esc_attr( $status->value ),
			esc_attr( $icon ),
			esc_html( Wording::detected( $status ) )
		);
	}

	/**
	 * The chips of a Rule: its statuses and confidence, or Information only.
	 *
	 * @param Rule $rule Rule.
	 */
	private static function chips( Rule $rule ): string {
		if ( ! $rule->decides() || null === $rule->confidence ) {
			return '<span class="aimi-proto-chip aimi-proto-chip--info"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span>'
				. esc_html__( 'Information only', 'ai-media-inspector' ) . '</span>';
		}

		$chips = implode( '', array_map( array( self::class, 'status_chip' ), $rule->statuses ) );

		return $chips . sprintf(
			'<span class="aimi-proto-chip aimi-proto-chip--confidence"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>%s</span>',
			/* translators: %s: confidence, such as "Medium". */
			esc_html( sprintf( __( 'Confidence up to %s', 'ai-media-inspector' ), Wording::confidence( $rule->confidence ) ) )
		);
	}

	/**
	 * The Signal kinds grouped by the strongest status they can give.
	 *
	 * @return array{confirm: SignalKind[], review: SignalKind[], info: SignalKind[]}
	 */
	private static function groups(): array {
		$groups = array(
			'confirm' => array(),
			'review'  => array(),
			'info'    => array(),
		);
		foreach ( SignalKind::cases() as $kind ) {
			$rule = RuleCatalogue::rule( $kind );
			if ( ! $rule->decides() ) {
				$groups['info'][] = $kind;
			} elseif ( in_array( Status::Generated, $rule->statuses, true ) || in_array( Status::Edited, $rule->statuses, true ) ) {
				$groups['confirm'][] = $kind;
			} else {
				$groups['review'][] = $kind;
			}
		}

		return $groups;
	}

	/**
	 * Group headings and leads.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function group_words(): array {
		return array(
			'confirm' => array(
				__( 'Can give Generated with AI or Edited with AI', 'ai-media-inspector' ),
				__( 'These Markers can set the status on their own.', 'ai-media-inspector' ),
			),
			'review'  => array(
				__( 'Give Needs review at most', 'ai-media-inspector' ),
				__( 'These Markers hint at AI but never confirm it: a person should look at the image.', 'ai-media-inspector' ),
			),
			'info'    => array(
				__( 'Information only', 'ai-media-inspector' ),
				__( 'Shown in the technical details, never changes the status.', 'ai-media-inspector' ),
			),
		);
	}

	/**
	 * Kind names joined as a list.
	 *
	 * @param SignalKind[] $kinds Kinds.
	 */
	private static function kind_list( array $kinds ): string {
		return wp_sprintf_l( '%l', array_map( static fn( SignalKind $k ): string => Wording::kind( $k ), $kinds ) );
	}

	/**
	 * Escaped <li> items.
	 *
	 * @param string[] $texts Texts.
	 */
	private static function li( array $texts ): string {
		return HowItWorksPage::items( $texts );
	}

	/**
	 * The precedence steps as plain strings.
	 *
	 * @return string[]
	 */
	private static function steps(): array {
		return array_map( static fn( Precedence $p ): string => HowItWorksPage::step( $p ), Precedence::cases() );
	}

	/**
	 * A <details> block.
	 *
	 * @param string $summary Summary text (escaped here).
	 * @param string $html    Content, already escaped.
	 * @param bool   $open    Whether open.
	 */
	private static function details( string $summary, string $html, bool $open = false ): string {
		return sprintf(
			'<details class="aimi-proto-details"%1$s><summary>%2$s</summary><div class="aimi-proto-details__body">%3$s</div></details>',
			$open ? ' open' : '',
			esc_html( $summary ),
			$html
		);
	}

	/**
	 * The limits as a callout (core inline notice).
	 *
	 * @param string $heading_tag h2 or h3.
	 */
	private static function limits_callout( string $heading_tag = 'h2' ): string {
		return sprintf(
			'<div class="notice notice-warning inline aimi-proto-callout"><%1$s>%2$s</%1$s><ul>%3$s</ul></div>',
			tag_escape( $heading_tag ),
			esc_html__( 'What it cannot tell', 'ai-media-inspector' ),
			self::li( HowItWorksPage::limit_items() )
		);
	}

	/**
	 * Provenance as a 2×2 matrix (IPTC yes/no × C2PA yes/no).
	 */
	private static function provenance_matrix(): string {
		$rows = HowItWorksPage::provenance_rows();
		$cell = static fn( string $key ): string => sprintf(
			'<td class="aimi-proto-matrix__%1$s"><strong>%2$s</strong><br>%3$s</td>',
			esc_attr( $key ),
			esc_html( $rows[ $key ][0] ),
			esc_html( $rows[ $key ][1] )
		);

		return sprintf(
			'<table class="aimi-proto-matrix"><caption class="screen-reader-text">%1$s</caption>'
				. '<thead><tr><td></td><th scope="col">%2$s</th><th scope="col">%3$s</th></tr></thead>'
				. '<tbody><tr><th scope="row">%4$s</th>%6$s%7$s</tr><tr><th scope="row">%5$s</th>%8$s%9$s</tr></tbody></table>',
			esc_html__( 'Provenance combinations', 'ai-media-inspector' ),
			esc_html__( 'C2PA: yes', 'ai-media-inspector' ),
			esc_html__( 'C2PA: no', 'ai-media-inspector' ),
			esc_html__( 'IPTC: yes', 'ai-media-inspector' ),
			esc_html__( 'IPTC: no', 'ai-media-inspector' ),
			$cell( 'both' ),
			$cell( 'iptc' ),
			$cell( 'c2pa' ),
			$cell( 'neither' )
		);
	}

	/**
	 * Provenance lead, as on main.
	 */
	private static function provenance_lead(): string {
		return __( 'Which of the two provenance standards a file carries is a separate question from its status. It says the metadata is there, not that it declares AI: cameras and editing software write it too.', 'ai-media-inspector' );
	}

	// ---- A: Outcome-first ----

	/**
	 * Variant A.
	 */
	private static function outcome_first(): void {
		echo '<div class="aimi-proto aimi-proto--a">';
		echo '<p class="aimi-proto-lead">' . esc_html( self::intro() ) . '</p>';

		echo '<h2>' . esc_html__( 'What is read', 'ai-media-inspector' ) . '</h2>';
		echo '<p>' . esc_html( self::formats() ) . '</p>';

		$words = self::group_words();
		foreach ( self::groups() as $group => $kinds ) {
			if ( array() === $kinds ) {
				continue;
			}
			printf(
				'<section class="aimi-proto-group aimi-proto-group--%1$s"><h3>%2$s</h3><p class="description">%3$s</p><div class="aimi-proto-cards">',
				esc_attr( $group ),
				esc_html( $words[ $group ][0] ),
				esc_html( $words[ $group ][1] )
			);
			foreach ( $kinds as $kind ) {
				$rule = RuleCatalogue::rule( $kind );
				printf(
					'<article class="aimi-proto-card"><h4>%1$s</h4><p class="aimi-proto-chips">%2$s</p><p>%3$s</p>%4$s</article>',
					esc_html( Wording::kind( $kind ) ),
					self::chips( $rule ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in chips().
					esc_html( HowItWorksPage::note( $kind ) ),
					self::details( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped below.
						__( 'Where it is read and what is stored', 'ai-media-inspector' ),
						'<p><strong>' . esc_html( self::read_from( $rule ) ) . '</strong></p><p>' . esc_html( HowItWorksPage::where( $kind ) ) . '</p>'
							. '<p><strong>' . esc_html__( 'What is stored', 'ai-media-inspector' ) . ':</strong> ' . esc_html( HowItWorksPage::stored( $rule->stored ) ) . '</p>'
					)
				);
			}
			echo '</div></section>';
		}

		echo '<h2>' . esc_html__( 'When there are several Markers', 'ai-media-inspector' ) . '</h2>';
		echo '<p>' . esc_html__( 'The highest step decides the status, from the first:', 'ai-media-inspector' ) . '</p>';
		echo '<ol class="aimi-proto-ladder-compact">' . self::li( self::steps() ) . '</ol>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::details( __( 'How the steps are applied', 'ai-media-inspector' ), '<ul>' . self::li( HowItWorksPage::precedence_rules() ) . '</ul>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::details( __( 'What gives Needs review rather than Generated or Edited with AI', 'ai-media-inspector' ), '<ul>' . self::li( HowItWorksPage::review_cases() ) . '</ul>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<h2>' . esc_html__( 'Provenance combinations', 'ai-media-inspector' ) . '</h2>';
		echo '<p>' . esc_html( self::provenance_lead() ) . '</p>';
		echo self::provenance_matrix(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::details( __( 'When IPTC and C2PA count', 'ai-media-inspector' ), '<ul>' . self::li( HowItWorksPage::provenance_counts() ) . '</ul>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo self::limits_callout(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo self::version(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	// ---- B: Questions ----

	/**
	 * Variant B.
	 */
	private static function questions(): void {
		$limits = HowItWorksPage::limit_items();
		$groups = self::groups();

		// What does the plugin read?
		$read = '<p>' . esc_html( self::formats() ) . '</p><dl class="aimi-proto-dl">';
		foreach ( SignalKind::cases() as $kind ) {
			$rule  = RuleCatalogue::rule( $kind );
			$read .= '<dt>' . esc_html( Wording::kind( $kind ) ) . '</dt><dd>' . esc_html( self::read_from( $rule ) ) . ' '
				. self::details( __( 'In detail', 'ai-media-inspector' ), '<p>' . esc_html( HowItWorksPage::where( $kind ) ) . '</p>' ) . '</dd>';
		}
		$read .= '</dl><p>' . esc_html( $limits[0] ) . '</p>';

		// What makes an image Generated or Edited with AI?
		$confirm = '<p>' . esc_html(
			sprintf(
				/* translators: %s: list of Signal kinds. */
				__( 'Only these Markers can confirm AI on their own: %s.', 'ai-media-inspector' ),
				self::kind_list( $groups['confirm'] )
			)
		) . '</p><ul class="aimi-proto-plain">';
		foreach ( $groups['confirm'] as $kind ) {
			$rule     = RuleCatalogue::rule( $kind );
			$confirm .= '<li><strong>' . esc_html( Wording::kind( $kind ) ) . '</strong> <span class="aimi-proto-chips">' . self::chips( $rule ) . '</span><br>' . esc_html( HowItWorksPage::note( $kind ) ) . '</li>';
		}
		$confirm .= '</ul>';

		// Why is my image Needs review?
		$review = '<p>' . esc_html__( 'Because a Marker hints at AI without confirming it, or because the Markers cannot be trusted as they are. A person should look at the image and, if needed, make a Manual choice.', 'ai-media-inspector' ) . '</p><ul>'
			. self::li( HowItWorksPage::review_cases() ) . '</ul>';

		// What if several Markers disagree?
		$ladder = '<p>' . esc_html__( 'The highest step decides the status, from the first:', 'ai-media-inspector' ) . '</p><ol>' . self::li( self::steps() ) . '</ol><ul>' . self::li( HowItWorksPage::precedence_rules() ) . '</ul>';

		// Does No marker found mean not AI?
		$no_marker = '<p class="aimi-proto-answer"><strong>' . esc_html__( 'No.', 'ai-media-inspector' ) . '</strong> ' . esc_html( $limits[2] ) . '</p><ul>' . self::li( array( $limits[1], $limits[3] ) ) . '</ul>';

		// What is stored about my images?
		$stored = '<p>' . esc_html__( 'Only what a Signal needs, never a prompt and never the image itself:', 'ai-media-inspector' ) . '</p><dl class="aimi-proto-dl">';
		foreach ( SignalKind::cases() as $kind ) {
			$stored .= '<dt>' . esc_html( Wording::kind( $kind ) ) . '</dt><dd>' . esc_html( HowItWorksPage::stored( RuleCatalogue::rule( $kind )->stored ) ) . '</dd>';
		}
		$stored .= '</dl>';

		// What do IPTC and C2PA mean here?
		$provenance = '<p>' . esc_html( self::provenance_lead() ) . '</p>' . self::provenance_matrix() . '<ul>' . self::li( HowItWorksPage::provenance_counts() ) . '</ul>';

		// Is my site compliant if I use the plugin?
		$compliance = '<p>' . esc_html( $limits[5] ) . '</p><p>' . esc_html( $limits[4] ) . '</p>';

		$faq = array(
			'read'       => array( __( 'What does the plugin read?', 'ai-media-inspector' ), $read ),
			'confirm'    => array( __( 'What makes an image Generated or Edited with AI?', 'ai-media-inspector' ), $confirm ),
			'review'     => array( __( 'Why is my image Needs review?', 'ai-media-inspector' ), $review ),
			'ladder'     => array( __( 'What if several Markers disagree?', 'ai-media-inspector' ), $ladder ),
			'no-marker'  => array( __( 'Does “No marker found” mean the image is not AI?', 'ai-media-inspector' ), $no_marker ),
			'stored'     => array( __( 'What is stored about my images?', 'ai-media-inspector' ), $stored ),
			'provenance' => array( __( 'What do IPTC and C2PA mean here?', 'ai-media-inspector' ), $provenance ),
			'compliance' => array( __( 'Does the plugin make my site compliant?', 'ai-media-inspector' ), $compliance ),
		);

		echo '<div class="aimi-proto aimi-proto--b">';
		echo '<p class="aimi-proto-lead">' . esc_html( self::intro() ) . '</p>';
		echo '<nav class="aimi-proto-qindex" aria-label="' . esc_attr__( 'Questions', 'ai-media-inspector' ) . '"><ul>';
		foreach ( $faq as $id => $qa ) {
			printf( '<li><a href="#aimi-q-%1$s">%2$s</a></li>', esc_attr( $id ), esc_html( $qa[0] ) );
		}
		echo '</ul></nav>';
		foreach ( $faq as $id => $qa ) {
			printf(
				'<section class="aimi-proto-qa" aria-labelledby="aimi-q-%1$s"><h2 id="aimi-q-%1$s">%2$s</h2>%3$s</section>',
				esc_attr( $id ),
				esc_html( $qa[0] ),
				$qa[1] // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			);
		}
		echo self::version(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	// ---- C: Docs layout ----

	/**
	 * Variant C.
	 */
	private static function docs_layout(): void {
		$sections = array(
			'markers'    => __( 'What is read', 'ai-media-inspector' ),
			'ladder'     => __( 'When there are several Markers', 'ai-media-inspector' ),
			'review'     => __( 'What gives Needs review', 'ai-media-inspector' ),
			'provenance' => __( 'Provenance combinations', 'ai-media-inspector' ),
			'limits'     => __( 'What it cannot tell', 'ai-media-inspector' ),
		);

		echo '<div class="aimi-proto aimi-proto--c"><nav class="aimi-proto-toc" aria-label="' . esc_attr__( 'On this page', 'ai-media-inspector' ) . '">';
		echo '<p class="aimi-proto-toc__title">' . esc_html__( 'On this page', 'ai-media-inspector' ) . '</p><ol>';
		foreach ( $sections as $id => $label ) {
			printf( '<li><a href="#aimi-c-%1$s">%2$s</a></li>', esc_attr( $id ), esc_html( $label ) );
		}
		echo '</ol>' . self::version() . '</nav><div class="aimi-proto-doc">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<p class="aimi-proto-lead">' . esc_html( self::intro() ) . '</p>';

		// Markers.
		printf( '<section id="aimi-c-markers"><h2>%1$s</h2><p class="aimi-proto-lead">%2$s</p>', esc_html( $sections['markers'] ), esc_html( self::formats() ) );
		foreach ( SignalKind::cases() as $kind ) {
			$rule = RuleCatalogue::rule( $kind );
			printf(
				'<div class="aimi-proto-entry"><h3>%1$s</h3><p class="aimi-proto-chips">%2$s</p><p>%3$s</p><dl class="aimi-proto-dl aimi-proto-dl--inline"><dt>%4$s</dt><dd>%5$s %6$s</dd><dt>%7$s</dt><dd>%8$s</dd></dl></div>',
				esc_html( Wording::kind( $kind ) ),
				self::chips( $rule ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in chips().
				esc_html( HowItWorksPage::note( $kind ) ),
				esc_html__( 'Where it is read', 'ai-media-inspector' ),
				esc_html( self::read_from( $rule ) ),
				esc_html( HowItWorksPage::where( $kind ) ),
				esc_html__( 'What is stored', 'ai-media-inspector' ),
				esc_html( HowItWorksPage::stored( $rule->stored ) )
			);
		}
		echo '</section>';

		// Ladder as a vertical stepper.
		printf(
			'<section id="aimi-c-ladder"><h2>%1$s</h2><p class="aimi-proto-lead">%2$s</p><ol class="aimi-proto-stepper">',
			esc_html( $sections['ladder'] ),
			esc_html__( 'The highest step decides the status, from the first:', 'ai-media-inspector' )
		);
		foreach ( self::steps() as $i => $step ) {
			printf(
				'<li><span class="aimi-proto-stepper__n" aria-hidden="true">%1$d</span><span class="aimi-proto-stepper__text">%2$s</span></li>',
				(int) $i + 1,
				esc_html( $step )
			);
		}
		echo '</ol><ul>' . self::li( HowItWorksPage::precedence_rules() ) . '</ul></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		printf(
			'<section id="aimi-c-review"><h2>%1$s</h2><p class="aimi-proto-lead">%2$s</p><ul>%3$s</ul></section>',
			esc_html( $sections['review'] ),
			esc_html__( 'What gives Needs review rather than Generated or Edited with AI', 'ai-media-inspector' ),
			self::li( HowItWorksPage::review_cases() ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);

		printf(
			'<section id="aimi-c-provenance"><h2>%1$s</h2><p class="aimi-proto-lead">%2$s</p>%3$s<ul>%4$s</ul></section>',
			esc_html( $sections['provenance'] ),
			esc_html( self::provenance_lead() ),
			self::provenance_matrix(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			self::li( HowItWorksPage::provenance_counts() ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);

		printf(
			'<section id="aimi-c-limits"><h2>%1$s</h2><ul>%2$s</ul></section>',
			esc_html( $sections['limits'] ),
			self::li( HowItWorksPage::limit_items() ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);

		echo '</div></div>';
	}

	// ---- D: Summary + deep dive ----

	/**
	 * Variant D.
	 */
	private static function summary(): void {
		$limits = HowItWorksPage::limit_items();
		$groups = self::groups();

		$takeaways = array(
			$limits[0],
			sprintf(
				/* translators: %s: list of Signal kinds. */
				__( 'Only these Markers can confirm AI on their own: %s.', 'ai-media-inspector' ),
				self::kind_list( $groups['confirm'] )
			),
			sprintf(
				/* translators: %s: list of Signal kinds. */
				__( 'These give Needs review at most, for a person to check: %s.', 'ai-media-inspector' ),
				self::kind_list( $groups['review'] )
			),
			$limits[2] . ' ' . $limits[3],
			$limits[5],
		);

		echo '<div class="aimi-proto aimi-proto--d">';
		printf(
			'<section class="aimi-proto-inshort" aria-labelledby="aimi-d-inshort"><h2 id="aimi-d-inshort">%1$s</h2><ul>%2$s</ul></section>',
			esc_html__( 'In short', 'ai-media-inspector' ),
			self::li( $takeaways ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);

		echo '<h2>' . esc_html__( 'What each Signal kind leads to', 'ai-media-inspector' ) . '</h2>';
		echo '<table class="widefat striped aimi-proto-compact"><thead><tr><th scope="col">' . esc_html__( 'Signal kind', 'ai-media-inspector' ) . '</th><th scope="col">' . esc_html__( 'What it leads to', 'ai-media-inspector' ) . '</th></tr></thead><tbody>';
		foreach ( SignalKind::cases() as $kind ) {
			printf(
				'<tr><th scope="row">%1$s</th><td class="aimi-proto-chips">%2$s</td></tr>',
				esc_html( Wording::kind( $kind ) ),
				self::chips( RuleCatalogue::rule( $kind ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in chips().
			);
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'In detail', 'ai-media-inspector' ) . '</h2>';
		echo '<p>' . esc_html( self::intro() ) . '</p>';

		$where = '<p>' . esc_html( self::formats() ) . '</p><dl class="aimi-proto-dl">';
		$store = '<dl class="aimi-proto-dl">';
		foreach ( SignalKind::cases() as $kind ) {
			$rule   = RuleCatalogue::rule( $kind );
			$where .= '<dt>' . esc_html( Wording::kind( $kind ) ) . '</dt><dd><p><strong>' . esc_html( self::read_from( $rule ) ) . '</strong> ' . esc_html( HowItWorksPage::where( $kind ) ) . '</p><p>' . esc_html( HowItWorksPage::note( $kind ) ) . '</p></dd>';
			$store .= '<dt>' . esc_html( Wording::kind( $kind ) ) . '</dt><dd>' . esc_html( HowItWorksPage::stored( $rule->stored ) ) . '</dd>';
		}
		$where .= '</dl>';
		$store .= '</dl>';

		$blocks = array(
			array( __( 'Where it is read', 'ai-media-inspector' ), $where ),
			array( __( 'What is stored', 'ai-media-inspector' ), $store ),
			array( __( 'When there are several Markers', 'ai-media-inspector' ), '<p>' . esc_html__( 'The highest step decides the status, from the first:', 'ai-media-inspector' ) . '</p><ol>' . self::li( self::steps() ) . '</ol><ul>' . self::li( HowItWorksPage::precedence_rules() ) . '</ul>' ),
			array( __( 'What gives Needs review rather than Generated or Edited with AI', 'ai-media-inspector' ), '<ul>' . self::li( HowItWorksPage::review_cases() ) . '</ul>' ),
			array( __( 'Provenance combinations', 'ai-media-inspector' ), '<p>' . esc_html( self::provenance_lead() ) . '</p>' . self::provenance_matrix() . '<ul>' . self::li( HowItWorksPage::provenance_counts() ) . '</ul>' ),
			array( __( 'What it cannot tell', 'ai-media-inspector' ), '<ul>' . self::li( $limits ) . '</ul>' ),
		);

		echo '<p class="aimi-proto-toggle-all"><button type="button" class="button-link" data-aimi-toggle-all data-expand="' . esc_attr__( 'Expand all', 'ai-media-inspector' ) . '" data-collapse="' . esc_attr__( 'Collapse all', 'ai-media-inspector' ) . '">' . esc_html__( 'Expand all', 'ai-media-inspector' ) . '</button></p>';
		foreach ( $blocks as $block ) {
			echo self::details( $block[0], $block[1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo self::version(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}
}
