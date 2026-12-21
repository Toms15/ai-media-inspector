<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\AiMentions;
use PHPUnit\Framework\TestCase;

/**
 * Which names and phrases count as an AI mention in free text.
 */
final class AiMentionsTest extends TestCase {

	/**
	 * Each case: free text, the entries of the built-in lists found in it.
	 *
	 * @return array<string, array{string, list<string>}>
	 */
	public static function texts(): array {
		return array(
			// Names, as whole words, in any case.
			'every built-in name'        => array( 'midjourney, STABLE DIFFUSION, DALL-E, DALL·E 3, ChatGPT; ComfyUI/Automatic1111 InvokeAI NovelAI (Adobe Firefly) Leonardo.ai Google Gemini', AiMentions::NAMES ),
			'hyphen or spaces in a name' => array( 'made_with_stable-diffusion and adobe  firefly', array( 'Stable Diffusion', 'Adobe Firefly' ) ),
			'a name inside a word'       => array( 'Midjourneyman, xComfyUIx', array() ),
			'a name is not negated'      => array( 'Not Midjourney', array( 'Midjourney' ) ),

			// Ambiguous words.
			'imagen in Spanish'          => array( 'Una imagen del puerto', array() ),
			'names that are words'       => array( 'Gemini on the runway, by Leonardo with a Firefly', array() ),
			'ai as an Italian word'      => array( 'Vista dai monti ai laghi, generata allegria', array() ),
			'OpenAI is not AI'           => array( 'OpenAI generated headlines', array() ),
			'dalle in Italian'           => array( 'Vista dalle colline', array() ),

			'Ai as a first name'         => array( 'Installation created by Ai Weiwei. Made by Ai Weiwei, 2010', array() ),
			'Ai as a name in Italian'    => array( 'Opera creata dall’Ai Weiwei Studio', array() ),
			'Ai after with or con'       => array( 'made with Ai Art tools, generata con Ai Da Studio Rossi', array( 'made with AI', 'generata con AI' ) ),
			'Ai that is not a name'      => array( "Image made with Ai\nPhoto: Ai Generated, edited with Ai tools", array( 'made with AI', 'AI generated', 'edited with AI' ) ),

			// Phrases.
			'English'                    => array( 'This image is AI-generated.', array( 'AI generated' ) ),
			'English, other verb'        => array( 'Image Created With AI', array( 'created with AI' ) ),
			'Italian, curly apostrophe'  => array( 'Foto generata dall’IA', array( "generata dall'IA" ) ),
			'Italian, every verb'        => array( "creata con AI; creato con l'intelligenza artificiale; modificata con intelligenza artificiale; modificato dall'AI", array( 'creata con AI', "creato con l'intelligenza artificiale", 'modificata con intelligenza artificiale', "modificato dall'AI" ) ),
			'Italian, plurals'           => array( "Immagini generate con IA, video creati con l'IA", array( 'generate con IA', "creati con l'IA" ) ),
			'Italian, over a line break' => array( "Illustrazione generata\n con IA", array( 'generata con IA' ) ),
			'accents before and after'   => array( 'Città è generata con intelligenza artificiale, però', array( 'generata con intelligenza artificiale' ) ),

			// Immediate negation.
			'not'                        => array( 'not AI generated', array() ),
			'not, upper case and hyphen' => array( 'NOT AI-GENERATED', array() ),
			'not an'                     => array( 'This is not an AI generated image', array() ),
			'non-'                       => array( 'A non-AI-generated photo', array() ),
			'contraction'                => array( 'It isn’t AI generated, and wasn\'t made with AI', array() ),
			'without'                    => array( 'Without AI generated elements', array() ),
			'never been'                 => array( 'has never been edited with AI', array() ),
			'Italian non'                => array( 'Immagine non generata con IA', array() ),
			'Italian non è stata'        => array( 'Non è stata generata con l\'IA', array() ),

			// Not a negation of the phrase.
			'negation in another clause' => array( 'Not a photo, AI generated', array( 'AI generated' ) ),
			'negation before a dash'     => array( 'Not a photo - AI generated', array( 'AI generated' ) ),
			'negation on another line'   => array( "Retouched: no\nAI generated", array( 'AI generated' ) ),
			'not only'                   => array( 'not only AI generated', array( 'AI generated' ) ),
			'negated once, then not'     => array( 'Not AI generated? It is AI generated.', array( 'AI generated' ) ),

			// Encodings and limits.
			'Latin-1'                    => array( "Citt\xE0 con DALL\xB7E", array( 'DALL·E' ) ),
			'UTF-8 with a stray byte'    => array( "DALL·E \xE0 Roma", array( 'DALL·E' ) ),
			'UTF-8 cut inside a letter'  => array( "DALL·E perch\xC3", array( 'DALL·E' ) ),
			'past the cap'               => array( str_repeat( 'a ', AiMentions::MAX_TEXT_LENGTH / 2 ) . 'Midjourney', array() ),
			'empty'                      => array( '', array() ),
		);
	}

	/**
	 * The entries found, never the text around them.
	 *
	 * @dataProvider texts
	 *
	 * @param string   $text     Free text.
	 * @param string[] $expected Entries found.
	 */
	public function test_finds_unambiguous_names_and_phrases_that_are_not_negated( string $text, array $expected ): void {
		$found = ( new AiMentions() )->find( $text );
		sort( $found );
		sort( $expected );

		$this->assertSame( $expected, $found );
	}

	public function test_each_list_is_replaced_by_its_own_filter_result(): void {
		$mentions = AiMentions::from_filter_results( array( 'My Model (beta)', '', 42 ), array( 'erzeugt mit KI' ) );

		$this->assertSame( array( 'My Model (beta)', 'erzeugt mit KI' ), $mentions->find( 'Midjourney, AI generated: my model (beta), Erzeugt mit KI' ) );
		$this->assertSame( array(), AiMentions::from_filter_results( array(), array() )->find( 'Midjourney, AI generated' ) );
		$this->assertSame( array( 'Midjourney', 'AI generated' ), AiMentions::from_filter_results( null, 'x' )->find( 'Midjourney, AI generated' ), 'Anything but an array keeps the built-in list.' );
	}
}
