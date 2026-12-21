<?php

declare(strict_types=1);

namespace AiMediaInspector\Tests\Unit\Detection;

use AiMediaInspector\Detection\AiMentions;
use AiMediaInspector\Detection\MentionSearch;
use AiMediaInspector\Domain\Container;
use AiMediaInspector\Domain\Signal;
use AiMediaInspector\Domain\SkippedText;
use PHPUnit\Framework\TestCase;

/**
 * The caps on the free text of one file, driven with a small budget.
 */
final class MentionSearchTest extends TestCase {

	public function test_one_cap_covers_the_free_text_of_every_container(): void {
		$search = new MentionSearch( new AiMentions(), 30 );

		$search->read( Container::Xmp, 'title', 'Midjourney' );
		$search->read( Container::Exif, 'XPTitle', str_repeat( 'x', 15 ) );
		$search->read( Container::Iptc, 'Caption', 'ComfyUI' );
		$search->read( Container::Iptc, 'Caption', 'InvokeAI' );
		$search->read( Container::PngText, 'Title', 'DALL-E' );
		$search->read( Container::Iptc, 'Credit', '12345' );

		$this->assertSame( array( 'Midjourney' ), array_map( static fn( Signal $s ): string => $s->value, $search->signals() ) );
		$this->assertSame( array( 'iptc Caption', 'png_text Title' ), self::skipped( $search ), 'Each field past the cap once; what still fits is read.' );
	}

	public function test_a_skipped_field_is_noted_once_whatever_the_order(): void {
		$search = new MentionSearch( new AiMentions() );
		foreach ( array( 'XPTitle', 'XPComment', 'XPTitle', 'XPSubject', 'XPComment' ) as $field ) {
			$search->skip( Container::Exif, $field );
			$search->skip( Container::JpegComment, 'Comment' );
		}

		$this->assertSame( array( 'exif XPTitle', 'jpeg_comment Comment', 'exif XPComment', 'exif XPSubject' ), self::skipped( $search ) );
	}

	/**
	 * The skipped fields as "container field".
	 *
	 * @param MentionSearch $search Search.
	 * @return list<string>
	 */
	private static function skipped( MentionSearch $search ): array {
		return array_map( static fn( SkippedText $t ): string => $t->container->value . ' ' . $t->field, $search->skipped() );
	}
}
