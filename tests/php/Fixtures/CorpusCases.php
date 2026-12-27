<?php
/**
 * The cases of the shared fixture corpus.
 *
 * @package Imprinta
 */

declare(strict_types=1);

namespace Imprinta\Tests\Fixtures;

use Imprinta\Detection\C2paParser;
use Imprinta\Detection\JumbfStore;
use Imprinta\Tests\Fixtures\C2paFixtures as C;
use Imprinta\Tests\Fixtures\FixtureFactory as F;

/**
 * Every case of the fixture corpus in `tests/corpus` (ADR 0014): the image
 * bytes, built with the fixture builders, and the Detection result any
 * Detector on the corpus's Rules version must give. `bin/build-corpus.php`
 * writes them out; the tests read the written files, never this class.
 *
 * A case may carry `assume`, the input a Signature verifier would give
 * (Signature state, ingredient failure): the expected result is then the
 * Detection result with that check applied (ADR 0015).
 *
 * The expected results use only the stored vocabulary (`generated`, `xmp`,
 * `parent_of`...), never PHP names, so another implementation can read them.
 */
final class CorpusCases {

	private const GUID      = '0123456789ABCDEF0123456789ABCDEF';
	private const GENERATED = F::DST_URI . 'trainedAlgorithmicMedia';
	private const EDITED    = F::DST_URI . 'compositeWithTrainedAlgorithmicMedia';
	private const CAPTURE   = F::DST_URI . 'digitalCapture';
	private const REMOTE    = 'https://cai-manifests.example.com/manifests/urn-c2pa-0b6d-adobe';
	private const PHOTOSHOP = 'Adobe Photoshop 26.0';
	private const TEST_TOOL = 'Test Tool';

	/**
	 * More hex digits per line than any raw profile here holds: it compresses
	 * better than ImageMagick's lines of 72, so the large files stay small.
	 */
	private const ONE_LINE = 1 << 30;

	/**
	 * Whole PNGs written by ImageMagick 7.1.2-34 from a 1x1 image carrying the
	 * profiles of the fixture builders, in base64: `magick in.png|in.jpg -define
	 * png:exclude-chunks=date,tIME,cHRM out.png`.
	 */
	private const MAGICK_XMP       = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQMAAAAl21bKAAAAA1BMVEX/AAAZ4gk3AAABpnpUWHRSYXcgcHJvZmlsZSB0eXBlIHhtcAAAKJGdU0t2BCEI3HOKHMEGBD1OT6u7vJdljp9CO5meyWST9r32AxRFifT5/kFv8WnZSA4ZXjzZZmI3y66cjC2bW7UujbmP2+02mHFeTeMku2RtkrR5UoFvsUpafHcEZvFde1bDDEARBDHLkC6HF9m9GMKsRSrbOMXeDusuYZNGzOCiNoKF7Mvw4w4eE4jhYbJnVlV7Alm2CVRcMZLsCBw+P+4OL+424Og8ZJMaA6skjD/j3xYIZvFKwEVuL9wiQ9ivHEAAgqBctuoJnhXcOziddlTDSAb+FOKFkFe6uoJEdCmjGdcxZX5kf4JP5rSog5xC3PEaYpaSMMB7ltawrzyuBGipHkEvMkax/X4ZWAtWDYkL5EihHXdJAUmhyB+lhEI1+ilUtCPLVIMBlrM6YnDP/Ts1nbnFDfkuNa+SrUNsD7nBZArPMV/g/YSnwPcTH5TVo69qAJgqHBEy5p2phRrVRFvYsNrkuKtK/yknAJ4bhB475NFpdfJ59uuZxPn9ndLPQ80oZ/YK+nq+MfoCE5nmpQk4jfUAAABkdEVYdElwdGM0eG1wRXh0OkRpZ2l0YWxTb3VyY2VUeXBlAGh0dHA6Ly9jdi5pcHRjLm9yZy9uZXdzY29kZXMvZGlnaXRhbHNvdXJjZXR5cGUvdHJhaW5lZEFsZ29yaXRobWljTWVkaWGTzbTtAAAACklEQVQI12NgAAAAAgAB4iG8MwAAAABJRU5ErkJggg==';
	private const MAGICK_IPTC_PNG  = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQMAAAAl21bKAAAAA1BMVEX/AAAZ4gk3AAAAXnRFWHRSYXcgcHJvZmlsZSB0eXBlIGlwdGMACmlwdGMKICAgICAgMjgKMzg0MjQ5NGQwNDA0MDAwMDAwMDAwMDBmMWMwMjQxMDAwYTRkNjk2NDZhNmY3NTcyNmU2NTc5MDAK9mOJEwAAAApJREFUCNdjYAAAAAIAAeIhvDMAAAAASUVORK5CYII=';
	private const MAGICK_IPTC_JPEG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQMAAAAl21bKAAAAA1BMVEX+AAAYIGMAAAAAXnRFWHRSYXcgcHJvZmlsZSB0eXBlIDhiaW0ACjhiaW0KICAgICAgMjgKMzg0MjQ5NGQwNDA0MDAwMDAwMDAwMDBmMWMwMjQxMDAwYTRkNjk2NDZhNmY3NTcyNmU2NTc5MDAKNGgxUQAAAER0RVh0UmF3IHByb2ZpbGUgdHlwZSBpcHRjAAppcHRjCiAgICAgIDE1CjFjMDI0MTAwMGE0ZDY5NjQ2YTZmNzU3MjZlNjU3OQqkEIiFAAAACklEQVQI12NgAAAAAgAB4iG8MwAAAABJRU5ErkJggg==';

	/**
	 * Whole PNGs written by ImageMagick 7.1.2-34 from a 1x1 image whose XMP
	 * ExifTool 13.68 wrote, in base64: `magick in.png +profile xmp -define
	 * png:exclude-chunks=date,tIME,cHRM out.png`. The profile is gone and each
	 * simple property has a chunk of its own.
	 */
	private const MAGICK_PROPERTY_DST = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAAAmJLR0QA/4ePzL8AAABkdEVYdElwdGM0eG1wRXh0OkRpZ2l0YWxTb3VyY2VUeXBlAGh0dHA6Ly9jdi5pcHRjLm9yZy9uZXdzY29kZXMvZGlnaXRhbHNvdXJjZXR5cGUvdHJhaW5lZEFsZ29yaXRobWljTWVkaWGTzbTtAAAACklEQVQI12OoAwAAgAB/zkuMpAAAAABJRU5ErkJggg==';
	private const MAGICK_PROPERTIES   = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAAAmJLR0QA/4ePzL8AAAAvdEVYdElwdGM0eG1wRXh0OkFJUHJvbXB0SW5mb3JtYXRpb24AYSBzZWNyZXQgcHJvbXB0JSgxqQAAACp0RVh0SXB0YzR4bXBFeHQ6QUlQcm9tcHRXcml0ZXJOYW1lAEphbmUgV3JpdGVywjQ5MQAAADR0RVh0SXB0YzR4bXBFeHQ6QUlTeXN0ZW1Vc2VkAENoYXRHUFQgZm9yIGEgc2VjcmV0IGNsaWVudI/q1SkAAAAjdEVYdElwdGM0eG1wRXh0OkFJU3lzdGVtVmVyc2lvblVzZWQAMi4xEnplogAAACNpVFh0cGhvdG9zaG9wOkNyZWRpdAAAAAAAQ2Fmw6ksIERBTEzCt0VCRHWwAAAAJ3RFWHRwaG90b3Nob3A6SGVhZGxpbmUAQUkgZ2VuZXJhdGVkIGhhcmJvdXIyHzoiAAAAKHRFWHRwaG90b3Nob3A6SW5zdHJ1Y3Rpb25zAE1hZGUgd2l0aCBDb21meVVJrEDImgAAABd0RVh0dGlmZjpTb2Z0d2FyZQBUZXN0IFRvb2ytk84UAAAAHXRFWHR4bXA6Q3JlYXRvclRvb2wATWlkam91cm5leSB2Nm5txwUAAAAKSURBVAjXY6gDAACAAH/OS4ykAAAAAElFTkSuQmCC';

	/**
	 * Every case: corpus path of the image => description, bytes, expected result.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	public static function all(): array {
		return array_merge( self::xmp(), self::generators(), self::png_text(), self::raw_profiles(), self::raw_profile_damage(), self::png_properties(), self::exif_parameters(), self::iptc_ai_fields(), self::aigc_labels(), self::ai_mentions(), self::without_marker(), self::webp_layouts(), self::damage(), self::png_damage_then_xmp(), self::damage_walks_on(), self::jpeg_walk_damage(), self::c2pa(), self::c2pa_damage(), self::remote_references(), self::signatures() );
	}

	/**
	 * Digital Source Types in XMP, in every container that carries XMP.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function xmp(): array {
		$generated = F::xmp( 'trainedAlgorithmicMedia' );
		$edited    = F::xmp( 'compositeWithTrainedAlgorithmicMedia' );
		$main      = F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmpNote:HasExtendedXMP="' . self::GUID . '"', '' );
		$half      = intdiv( strlen( $edited ), 2 );
		$gen       = self::expect( 'generated', array( self::dst( self::GENERATED ) ) );
		$edit      = self::expect( 'edited', array( self::dst( self::EDITED ) ) );
		$by_ref    = F::xmp_packet( 'xmlns:note="http://ns.adobe.com/xmp/note/"', '<note:HasExtendedXMP rdf:resource="' . self::GUID . '"/>' );

		$beside = static fn( string $attributes, string $more = '' ): string => F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" ' . $attributes, $more . '<Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ) ) );

		// A tag past the limit on attributes, wherever it is not a tag.
		$over = '<a' . str_repeat( ' a=""', 1025 ) . '>';

		$long = str_repeat( 'a', 256 * 1024 );

		$image = F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmlns:GImage="http://ns.google.com/photos/1.0/image/" GImage:Data="' . base64_encode( str_repeat( "\xFF\xD8\xFF", 66 * 1024 ) ) . '"', '<Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- How the format stores the image.
		$parts = str_split( $image, 60000 );

		// Every way to write a namespace declaration, 1021 in all beside the packet's own three, and what only looks like one.
		$declared = '<a xmlns = "u:x" b="xmlns:q=\'\'" xmlnsq="" xml:xmlns=""/><!-- <a xmlns:q=""> -->' . self::declarations( 1020 );

		// Names of 50,000 bytes, the longest libxml reads: an element's prefix and local name, an attribute and an instruction, the last in 2-byte characters.
		$name  = str_repeat( 'a', 50000 );
		$names = '<' . $name . ':' . $name . ' xmlns:' . $name . '="u:x" ' . $name . '=""/><?' . str_repeat( 'é', 25000 ) . '?>';

		// A value of 4095 bytes, white space first, then a character of 3 bytes: the limit of 4096 falls inside it.
		$cut_at = static fn( string $open, string $text, string $close ): string => F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmlns:xmp="http://ns.adobe.com/xap/1.0/"', $open . str_pad( $text, 4095, ' ', STR_PAD_LEFT ) . '€' . $close ), true ) );

		return array(
			'jpeg/xmp-generated.jpg'                  => array( 'XMP Digital Source Type trainedAlgorithmicMedia in APP1.', F::jpeg( F::jpeg_xmp( $generated ) ), $gen ),
			'jpeg/xmp-edited.jpg'                     => array( 'XMP Digital Source Type compositeWithTrainedAlgorithmicMedia in APP1.', F::jpeg( F::jpeg_xmp( $edited ) ), $edit ),
			'jpeg/xmp-namespace-uri-invalid.jpg'      => array( 'Well-formed XMP declaring a namespace URI with a space, which is not a valid URI, is read.', $beside( 'xmlns:q="http://ns.example.com/My App/1.0/"' ), $gen ),
			'jpeg/xmp-namespace-uri-space.jpg'        => array( 'Well-formed XMP declaring a namespace URI made only of a space is read.', $beside( 'xmlns:q=" "' ), $gen ),
			'jpeg/xmp-namespace-uri-invalid-100.jpg'  => array( 'Well-formed XMP with 100 invalid namespace URIs and nothing else wrong is read.', $beside( '', str_repeat( '<a xmlns:q="a b"/>', 100 ) ), $gen ),
			'jpeg/xmp-namespace-relative.jpg'         => array( 'Well-formed XMP with a relative default namespace is read.', $beside( '', '<a xmlns="foo"/>' ), $gen ),
			'jpeg/xmp-xml-space-invalid.jpg'          => array( 'Well-formed XMP with an unknown xml:space value is read.', $beside( 'xml:space="bogus"' ), $gen ),
			'jpeg/xmp-xml-id-repeated.jpg'            => array( 'Well-formed XMP with a repeated xml:id is read.', $beside( 'xml:id="i"', '<a xml:id="i"/>' ), $gen ),
			'jpeg/xmp-namespace-uri-1024.jpg'         => array( 'A namespace URI of exactly 1024 bytes once its character reference is resolved, the longest accepted, is read.', $beside( 'xmlns:q="http://ns.example.com/&#97;' . str_repeat( 'a', 1001 ) . '"' ), $gen ),
			'jpeg/xmp-attributes-1024.jpg'            => array( 'An element with exactly 1024 attributes, namespace declarations included, the most accepted, is read.', $beside( self::attributes( 1022 ) ), $gen ),
			'jpeg/xmp-attributes-not-in-a-tag.jpg'    => array( 'What looks like 1025 attributes in a comment, a CDATA section, a processing instruction, text and a quoted value is not counted, and the packet is read.', $beside( "q='>" . str_repeat( ' a=""', 1025 ) . "'", '<!-- ' . $over . ' --><![CDATA[' . $over . ']]><?q ' . $over . '?>' . substr( $over, 2 ) ), $gen ),
			'jpeg/xmp-valid-references.jpg'           => array( 'The five predefined entities and references to allowed characters in an attribute, a comment with single hyphens, a CDATA section with a bare ampersand and an instruction with a colon in its content are all valid, and the packet is read.', $beside( 'q="&amp;&lt;&gt;&quot;&apos;&#65;&#0009;&#x1F600;&#x10ffff;"', '<!-- a - b --><![CDATA[&foo; -- ]]><?q a:b?>' ), $gen ),
			'jpeg/xmp-valid-references-in-text.jpg'   => array( 'The five predefined entities and references to allowed characters in text are valid, and the packet is read.', $beside( '', '<a>&amp;&lt;&gt;&quot;&apos;&#65;&#0009;<b/>&#x1F600;&#x10ffff;</a>' ), $gen ),
			'jpeg/xmp-declarations-1024.jpg'          => array( 'Exactly 1024 namespace declarations in the whole packet, the most accepted, over several elements and beside attributes and a comment that only look like declarations: read.', $beside( '', $declared ), $gen ),
			'jpeg/xmp-reserved-instructions-1024.jpg' => array( 'Exactly 1024 processing instructions whose name starts with "xml" in any case, the most accepted, beside others whose name only holds it, is read.', $beside( '', str_repeat( '<?xmla?><?XML-b c?>', 512 ) . '<?axml?><?x xml?>' ), $gen ),
			'jpeg/xmp-instruction-name-tab.jpg'       => array( 'A processing instruction whose name is followed by a tab, with a colon and a "?" in its text, not in its name, is well-formed, and the packet is read.', $beside( '', "<?x\ty:z?z?>" ), $gen ),
			'jpeg/xmp-value-gt-1024.jpg'              => array( 'Exactly 1024 ">" characters as written in the quoted values of one element, the most accepted, over two attributes and beside "&gt;" references, which do not count, and as many again on the next element: read.', $beside( '', str_repeat( '<a b="' . str_repeat( '>', 512 ) . '" c=\'' . str_repeat( '>', 512 ) . '\' d="&gt;&#62;"/>', 2 ) ), $gen ),
			'jpeg/extended-xmp-long-value.jpg'        => array( 'Extended XMP holding a base64 image longer than 256 KiB in one attribute, as Google\'s Cardboard Camera writes it, and a Digital Source Type: a quoted value has no length limit, and the packet is read.', F::jpeg( F::jpeg_xmp( $main ), ...array_map( static fn( int $i, string $chunk ): string => F::jpeg_extended_xmp( self::GUID, strlen( $image ), 60000 * $i, $chunk ), array_keys( $parts ), $parts ) ), $gen ),
			'png/xmp-lengths-at-cap.png'              => array( 'A comment, a CDATA section and a processing instruction (name included) of exactly 256 KiB each between their delimiters, the longest accepted, are read.', F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"', '<!--' . $long . '--><![CDATA[' . $long . ']]><?q ' . substr( $long, 2 ) . '?><Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ), true ) ), $gen ),
			'png/xmp-value-cut-in-source-type.png'    => array( 'A Digital Source Type after white space, followed by a 3-byte character whose first byte is the 4096th of the value: the value is cut before that character, not inside it, then trimmed, and the URI is found.', $cut_at( '<Iptc4xmpExt:DigitalSourceType>', self::GENERATED, '</Iptc4xmpExt:DigitalSourceType>' ), $gen ),
			'png/xmp-value-cut-in-creator-tool.png'   => array( 'An xmp:CreatorTool attribute holding white space, an editor and a 3-byte character whose first byte is the 4096th of the value: the value is cut before that character, not inside it, then trimmed, and the tool is the editor alone.', $cut_at( '<rdf:Description xmp:CreatorTool="', 'Editor', '"/>' ), self::expect( 'no_marker', array(), 'Editor' ) ),
			'png/xmp-names-at-cap.png'                => array( 'Names of exactly 50,000 bytes, the longest libxml reads: the prefix and the local name of an element, each counted on its own, an attribute and a processing instruction in 2-byte characters. The packet is read.', F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"', $names . '<Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ), true ) ), $gen ),
			'jpeg/xmp-digital-capture.jpg'            => array( 'A Digital Source Type that is not a Marker is kept as a Signal and gives no_marker.', F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ) ), self::expect( 'no_marker', array( self::dst( self::CAPTURE ) ) ) ),
			'jpeg/extended-xmp.jpg'                   => array( 'The Digital Source Type sits in Extended XMP, split in two chunks written out of order.', F::jpeg( F::jpeg_xmp( $main ), F::jpeg_extended_xmp( self::GUID, strlen( $edited ), $half, substr( $edited, $half ) ), F::jpeg_extended_xmp( self::GUID, strlen( $edited ), 0, substr( $edited, 0, $half ) ) ), $edit ),
			'jpeg/extended-xmp-before-main.jpg'       => array( 'Extended XMP written before the main packet that declares it.', F::jpeg( F::jpeg_extended_xmp( self::GUID, strlen( $generated ), 0, $generated ), F::jpeg_xmp( self::main_xmp( false ) ) ), $gen ),
			'jpeg/extended-xmp-guid-as-resource.jpg'  => array( 'The Extended XMP GUID declared as an rdf:resource attribute.', F::jpeg( F::jpeg_xmp( $by_ref ), F::jpeg_extended_xmp( self::GUID, strlen( $generated ), 0, $generated ) ), $gen ),
			'jpeg/iptc-split-over-two-app13.jpg'      => array( 'Image resources split over two APP13 segments, beside an XMP Digital Source Type.', F::jpeg( F::jpeg_xmp( $generated ), ...F::jpeg_iptc_split( F::iim( 2, 65, 'Midjourney' ) ) ), self::with_tools( self::expect( 'generated', array( self::dst( self::GENERATED ), self::generator( 'Midjourney', 'iptc' ) ), 'Midjourney' ), 'Midjourney' ) ),
			'png/itxt-xmp-generated.png'              => array( 'XMP in an uncompressed iTXt chunk.', F::png( F::itxt( 'XML:com.adobe.xmp', $generated, false ) ), $gen ),
			'png/itxt-xmp-compressed-edited.png'      => array( 'XMP in a zlib-compressed iTXt chunk.', F::png( F::itxt( 'XML:com.adobe.xmp', $edited, true ) ), $edit ),
			'webp/xmp-generated.webp'                 => array( 'XMP in the WebP "XMP " chunk.', F::webp( F::riff_chunk( 'XMP ', $generated ) ), $gen ),
			'heic/xmp-item-in-idat.heic'              => array( 'XMP item stored in the meta box idat (iloc version 1).', F::heif( 'heic', array( self::item( 'mime', $generated ) ), 1 ), $gen ),
			'heic/xmp-item-after-exif.heic'           => array( 'XMP item after an Exif item naming a camera.', F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( F::tiff( 'iPhone' ) ) ), self::item( 'mime', $edited ) ) ), self::expect( 'edited', array( self::dst( self::EDITED ) ), 'iPhone' ) ),
			'avif/xmp-item.avif'                      => array( 'XMP item stored in mdat.', F::heif( 'avif', array( self::item( 'mime', $generated ) ) ), $gen ),
		);
	}

	/**
	 * $count distinct empty attributes, in both kinds of quotes.
	 *
	 * @param int $count How many.
	 */
	private static function attributes( int $count ): string {
		return implode( ' ', array_map( static fn( int $i ): string => 'a' . $i . ( 0 === $i % 2 ? '=""' : "=''" ), range( 1, $count ) ) );
	}

	/**
	 * $count namespace declarations, ten per element at most, in both kinds of
	 * quotes.
	 *
	 * @param int $count How many.
	 */
	private static function declarations( int $count ): string {
		$all = array_map( static fn( int $i ): string => ' xmlns:n' . $i . ( 0 === $i % 2 ? '="u:x"' : "='u:x'" ), range( 1, $count ) );

		return implode( '', array_map( static fn( array $some ): string => '<a' . implode( '', $some ) . '/>', array_chunk( $all, 10 ) ) );
	}

	/**
	 * A known generator name alone, in every software field.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function generators(): array {
		$program = F::iim( 2, 65, 'Midjourney' );
		$empty   = F::iim( 2, 25, '' );
		$at_cap  = str_repeat( F::image_resource( 0x03ED, '' ), 4095 ) . F::image_resource( 0x0404, $program );
		$review  = static fn( string $name, string $container, string $ai_tool ): array => self::with_tools( self::expect( 'review', array( self::generator( $name, $container ) ), $name ), $ai_tool );

		return array(
			'jpeg/exif-software-generator.jpg'     => array( 'A known generator in EXIF Software alone gives review.', F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney v6' ) ) ), $review( 'Midjourney v6', 'exif', 'Midjourney' ) ),
			'jpeg/xmp-creator-tool-generator.jpg'  => array( 'A known generator in xmp:CreatorTool alone gives review.', F::jpeg( F::jpeg_xmp( F::xmp( null, 'Adobe Firefly' ) ) ), $review( 'Adobe Firefly', 'xmp', 'Adobe Firefly' ) ),
			'jpeg/iptc-program-generator.jpg'      => array( 'A known generator in IPTC Originating Program alone gives review.', F::jpeg( F::jpeg_iptc( F::iim( 2, 65, 'DALL-E 3' ) ) ), $review( 'DALL-E 3', 'iptc', 'DALL-E' ) ),
			'jpeg/iptc-datasets-at-cap.jpg'        => array( '4096 IPTC datasets in two blocks, the most read in one file, with an Originating Program repeated in both: read as usual.', F::jpeg( F::jpeg_iptc( $program . str_repeat( $empty, 2047 ) ), F::jpeg_iptc( str_repeat( $empty, 2047 ) . $program ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/iptc-resources-at-cap.jpg'       => array( '4096 image resources, the most read in one file, the last with an Originating Program: read as usual.', F::jpeg( F::jpeg_resources( $at_cap ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/iptc-resources-at-cap-pad.jpg'   => array( '4096 image resources, then 12 zero bytes: they are padding, not one more resource.', F::jpeg( F::jpeg_resources( $at_cap . str_repeat( "\x00", 12 ) ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/iptc-resources-at-cap-cut.jpg'   => array( '4096 image resources, then a resource signature with 11 bytes in all: too few for one more resource, so ignored.', F::jpeg( F::jpeg_resources( $at_cap . substr( F::image_resource( 0x03ED, '' ), 0, 11 ) ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/iptc-resource-signatures.jpg'    => array( 'Empty image resources signed PHUT, DCSR, AgHg and MeSa before the 8BIM one with an Originating Program: all are walked, and it is read.', F::jpeg( F::jpeg_resources( F::image_resource( 0x03ED, '', 'PHUT' ) . F::image_resource( 0x03ED, '', 'DCSR' ) . F::image_resource( 0x03ED, '', 'AgHg' ) . F::image_resource( 0x03ED, '', 'MeSa' ) . F::image_resource( 0x0404, $program ) ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/iptc-resource-phut-iim.jpg'      => array( 'An Originating Program in a resource 0x0404 signed PHUT: only an 8BIM one is IPTC, so it is walked and not read.', F::jpeg( F::jpeg_resources( F::image_resource( 0x0404, $program, 'PHUT' ) ) ), self::expect( 'no_marker' ) ),
			'jpeg/iptc-iim-zero-tail.jpg'          => array( 'An IIM block ending in 5 zero bytes after its Originating Program: padding, so ignored.', F::jpeg( F::jpeg_iptc( $program . str_repeat( "\x00", 5 ) ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/iptc-iim-short-tail.jpg'         => array( 'An IIM block ending in 4 bytes that are no dataset, after its Originating Program: too few for one more, so ignored.', F::jpeg( F::jpeg_iptc( $program . 'junk' ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/iptc-iim-extended.jpg'           => array( 'An extended IPTC dataset ends the walk of its IIM block, whatever follows it: no damage, and the Originating Program before it is read.', F::jpeg( F::jpeg_iptc( $program . "\x1C\x08\x0A\x80\x04" . pack( 'N', 4 ) . 'data, junk' ) ), $review( 'Midjourney', 'iptc', 'Midjourney' ) ),
			'jpeg/exif-tool-and-date.jpg'          => array( 'Tool and creation date are read without inventing a Signal.', F::jpeg( F::jpeg_exif( F::tiff( 'GIMP 2.10', '2026:11:30 09:15:00' ) ) ), self::expect( 'no_marker', array(), 'GIMP 2.10', '2026-11-30T09:15:00+00:00' ) ),
			'jpeg/exif-software-generator-cut.jpg' => array( 'A known generator in an EXIF Software of 314 bytes: the Signal value is cut to 255 bytes and the tool to 100, never inside a UTF-8 character (each euro sign is 3 bytes).', F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney v6 ' . str_repeat( '€', 100 ) ) ) ), self::with_tools( self::expect( 'review', array( self::generator( 'Midjourney v6 ' . str_repeat( '€', 80 ), 'exif' ) ), 'Midjourney v6 ' . str_repeat( '€', 28 ) ), 'Midjourney' ) ),
			'jpeg/xmp-creator-tool-cut.jpg'        => array( 'An xmp:CreatorTool of 137 bytes: the tool is cut to 100 bytes, never inside a UTF-8 character (each euro sign is 3 bytes).', F::jpeg( F::jpeg_xmp( F::xmp( null, 'Photo Studio Pro ' . str_repeat( '€', 40 ) ) ) ), self::expect( 'no_marker', array(), 'Photo Studio Pro ' . str_repeat( '€', 27 ) ) ),
			'png/exif-chunk-generator.png'         => array( 'A known generator in a PNG eXIf chunk.', F::png( F::chunk( 'eXIf', F::tiff( 'Stable Diffusion' ) ) ), $review( 'Stable Diffusion', 'exif', 'Stable Diffusion' ) ),
			'png/software-text-generator.png'      => array( 'A known generator in a PNG Software text chunk.', F::png( F::text( 'Software', 'NovelAI' ) ), $review( 'NovelAI', 'png_text', 'NovelAI' ) ),
			'png/software-text-flux.png'           => array( 'A name added in Rules version 1.1 (FLUX) in a PNG Software text chunk gives review, matched as a whole word.', F::png( F::text( 'Software', 'FLUX.1 [dev]' ) ), $review( 'FLUX.1 [dev]', 'png_text', 'FLUX' ) ),
			'png/software-text-latin1.png'         => array( 'A PNG Software tEXt in Latin-1, its last byte an accented letter: the tool is shown in UTF-8, with that letter.', F::png( F::text( 'Software', "caf\xE9" ) ), self::expect( 'no_marker', array(), 'café' ) ),
			'png/software-ztxt-latin1.png'         => array( 'A PNG Software zTXt mixing UTF-8, Latin-1 and the Windows-1252 apostrophe: valid UTF-8 is kept and each other byte is read on its own. The known generator, its Signal and the tool come from the decoded text.', F::png( F::ztxt( 'Software', "DALL·E caf\xE9 l\x92art" ) ), $review( 'DALL·E café l’art', 'png_text', 'DALL-E' ) ),
			'png/software-itxt-latin1.png'         => array( 'A PNG Software iTXt that is not UTF-8, against the PNG specification, is read as Latin-1 too: the known generator is matched in the decoded text.', F::png( F::itxt( 'Software', "DALL\xB7E", false ) ), $review( 'DALL·E', 'png_text', 'DALL-E' ) ),
			'png/software-text-utf8.png'           => array( 'A PNG Software tEXt in UTF-8, against the PNG specification, is kept as it is, not read as Latin-1.', F::png( F::text( 'Software', 'café' ) ), self::expect( 'no_marker', array(), 'café' ) ),
			'png/software-itxt-utf8.png'           => array( 'A PNG Software iTXt in UTF-8 is kept as it is.', F::png( F::itxt( 'Software', 'café', false ) ), self::expect( 'no_marker', array(), 'café' ) ),
			'png/software-blank-then-editor.png'   => array( 'A blank PNG Software does not hide the one after it: the tool is the first value that is not blank.', F::png( F::text( 'Software', ' ' ), F::text( 'Software', 'GIMP 2.10' ) ), self::expect( 'no_marker', array(), 'GIMP 2.10' ) ),
			'png/software-blank-then-known.png'    => array( 'A blank PNG Software before a known generator: it gives no Signal of its own, and the generator is the tool.', F::png( F::text( 'Software', ' ' ), F::text( 'Software', 'Midjourney' ) ), $review( 'Midjourney', 'png_text', 'Midjourney' ) ),
			'jpeg/iptc-program-blank-first.jpg'    => array( 'A blank IPTC Originating Program does not hide the one after it.', F::jpeg( F::jpeg_iptc( F::iim( 2, 65, ' ' ) . F::iim( 2, 65, 'GIMP 2.10' ) ) ), self::expect( 'no_marker', array(), 'GIMP 2.10' ) ),
			'png/software-latin1-long.png'         => array( 'A Latin-1 PNG Software of 1200 bytes whose known generator ends at byte 1024 once decoded, the last byte matched: it is found, so the text is decoded that far.', F::png( F::ztxt( 'Software', str_repeat( 'x', 1016 ) . " DALL\xB7E" . str_repeat( ' ', 176 ) . '.' ) ), self::with_tools( self::expect( 'review', array( self::generator( str_repeat( 'x', 255 ), 'png_text' ) ), str_repeat( 'x', 100 ) ), 'DALL-E' ) ),
			'png/software-utf8-at-cut.png'         => array( 'A UTF-8 PNG Software whose known generator ends at byte 1022, followed by an emoji of 4 bytes: the emoji is not split and read as Latin-1 letters, so the name is still a whole word.', F::png( F::ztxt( 'Software', str_repeat( 'x', 1015 ) . ' OpenAI🎨' ) ), self::with_tools( self::expect( 'review', array( self::generator( str_repeat( 'x', 255 ), 'png_text' ) ), str_repeat( 'x', 100 ) ), 'OpenAI' ) ),
			'webp/exif-generator.webp'             => array( 'A known generator in the WebP EXIF chunk.', F::webp( F::riff_chunk( 'EXIF', F::tiff( 'Midjourney' ) ) ), $review( 'Midjourney', 'exif', 'Midjourney' ) ),
			'heic/exif-item-generator.heic'        => array( 'A known generator in a HEIF Exif item.', F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( F::tiff( 'ChatGPT' ) ) ) ) ), $review( 'ChatGPT', 'exif', 'ChatGPT' ) ),
		);
	}

	/**
	 * PNG generation parameters: only their presence is recorded, never the prompt.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function png_text(): array {
		$prompt = 'a secret prompt, Steps: 20, Sampler: Euler a, CFG scale: 7, Seed: 1';
		$graph  = '{"3":{"class_type":"KSampler","inputs":{"text":"a secret prompt"}}}';
		$params = static fn( string $keyword ): array => self::expect( 'generated', array( self::parameters( $keyword ) ) );

		// 31 compressed chunks that hold no parameters, under several of the tools' keywords and in both chunk types.
		$blank = str_repeat( F::ztxt( 'parameters', ' ' ), 15 ) . str_repeat( F::itxt( 'workflow', 'x', true ), 15 ) . F::ztxt( 'Dream', 'x' );
		// Chunks that do not count towards the cap on compressed ones: uncompressed, or under another keyword.
		$other = str_repeat( F::text( 'parameters', ' ' ), 33 ) . F::itxt( 'prompt', 'x', false ) . F::ztxt( 'Description', 'x' );

		return array(
			'png/parameters-text.png'                  => array( 'Stable Diffusion parameters in tEXt; the prompt is never kept.', F::png( F::text( 'parameters', $prompt ) ), $params( 'parameters' ) ),
			'png/parameters-ztxt.png'                  => array( 'Stable Diffusion parameters in zTXt.', F::png( F::ztxt( 'parameters', $prompt ) ), $params( 'parameters' ) ),
			'png/parameters-bomb.png'                  => array( 'Parameters inflating to 8 MiB: only their head is inflated, and they still count.', F::png( F::ztxt( 'parameters', str_repeat( 'a', 8 * 1024 * 1024 ) ) ), $params( 'parameters' ) ),
			'png/comfyui-prompt-ztxt.png'              => array( 'A ComfyUI prompt graph in zTXt.', F::png( F::ztxt( 'prompt', $graph ) ), $params( 'prompt' ) ),
			'png/comfyui-workflow-itxt.png'            => array( 'A ComfyUI workflow in compressed iTXt.', F::png( F::itxt( 'workflow', $graph, true ) ), $params( 'workflow' ) ),
			'png/prompt-caption-only.png'              => array( 'A "prompt" chunk that is not a ComfyUI graph is no Marker.', F::png( F::text( 'prompt', 'just a caption' ) ), self::expect( 'no_marker' ) ),
			'png/xmp-beside-parameters.png'            => array( 'XMP wins over PNG parameters; both Signals are kept.', F::png( F::text( 'parameters', 'x' ), F::itxt( 'XML:com.adobe.xmp', F::xmp( 'compositeWithTrainedAlgorithmicMedia' ), false ) ), self::expect( 'edited', array( self::dst( self::EDITED ), self::parameters( 'parameters' ) ) ) ),
			'png/parameters-compressed-32.png'         => array( 'Exactly 32 compressed chunks under generation-parameters keywords, the most inflated, beside uncompressed ones and another keyword, which do not count: the last one is read.', F::png( $other, $blank, F::ztxt( 'parameters', $prompt ) ), $params( 'parameters' ) ),
			'png/parameters-compressed-33.png'         => array( 'A 33rd compressed chunk under a generation-parameters keyword is not inflated: damage, even if it is the only one holding parameters.', F::png( $blank, F::ztxt( 'parameters', ' ' ), F::itxt( 'prompt', $graph, true ) ), self::expect( 'error', error: 'failed' ) ),
			'png/parameters-compressed-33-partial.png' => array( 'Past the 32 compressed chunks the rest of the file is still read: parameters among the first 32, uncompressed ones and XMP after the 33rd all count, as a partial read.', F::png( F::ztxt( 'parameters', $prompt ), $blank, F::ztxt( 'invokeai', $graph ), F::text( 'prompt', $graph ), F::itxt( 'XML:com.adobe.xmp', F::xmp( 'compositeWithTrainedAlgorithmicMedia' ), false ) ), self::expect( 'edited', array( self::dst( self::EDITED ), self::parameters( 'parameters' ), self::parameters( 'prompt' ) ), error: 'partial_read' ) ),
		) + self::invokeai_and_novelai();
	}

	/**
	 * InvokeAI's and NovelAI's PNG keywords (ADR 0016, research §3).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function invokeai_and_novelai(): array {
		$json     = '{"positive_prompt":"a secret prompt","seed":1,"steps":30}';
		$params   = static fn( string $keyword ): array => self::expect( 'generated', array( self::parameters( $keyword ) ) );
		$settings = '{"uc":"a secret negative prompt","steps":28,"seed":1,"sampler":"k_euler","scale":5}';
		$novelai  = self::with_tools( self::expect( 'generated', array( self::parameters( 'Comment' ), self::generator( 'NovelAI', 'png_text' ) ), 'NovelAI' ), 'NovelAI' );

		return array(
			'png/invokeai-metadata.png'                => array( 'InvokeAI 3+ metadata: its own keyword with a JSON object.', F::png( F::text( 'invokeai_metadata', $json ) ), $params( 'invokeai_metadata' ) ),
			'png/invokeai-workflow-itxt.png'           => array( 'An InvokeAI workflow in uncompressed iTXt, as Pillow writes text outside Latin-1.', F::png( F::itxt( 'invokeai_workflow', '{"name":"a secret prompt ✨"}', false ) ), $params( 'invokeai_workflow' ) ),
			'png/invokeai-graph-ztxt.png'              => array( 'An InvokeAI graph in zTXt.', F::png( F::ztxt( 'invokeai_graph', $json ) ), $params( 'invokeai_graph' ) ),
			'png/invokeai-beta.png'                    => array( 'InvokeAI 3.0 beta metadata.', F::png( F::text( 'invokeai', $json ) ), $params( 'invokeai' ) ),
			'png/invokeai-sd-metadata.png'             => array( 'InvokeAI 1.15 to 2.3.5 metadata.', F::png( F::text( 'sd-metadata', '{"app_version":"2.3.5","image":{"prompt":"a secret prompt"}}' ) ), $params( 'sd-metadata' ) ),
			'png/invokeai-dream.png'                   => array( 'A legacy InvokeAI Dream string with its -S seed switch in the first 64 bytes.', F::png( F::text( 'Dream', '"a secret prompt" -s 50 -S 42 -W 512' ) ), $params( 'Dream' ) ),
			'png/dream-caption-only.png'               => array( 'A Dream chunk without a seed switch is an ordinary word: no Marker.', F::png( F::text( 'Dream', 'A dream of the sea' ) ), self::expect( 'no_marker' ) ),
			'png/novelai.png'                          => array( 'NovelAI: Software NovelAI and a Comment holding its JSON settings; the prompt is never kept.', F::png( F::text( 'Software', 'NovelAI' ), F::text( 'Description', 'a secret prompt' ), F::text( 'Comment', $settings ) ), $novelai ),
			'png/novelai-comment-past-cap.png'         => array( 'A NovelAI Comment inflating past 64 KiB is read up to the cap, where its keys are found, and is no error.', F::png( F::ztxt( 'Comment', '{"steps":28,"seed":1,"uc":"' . str_repeat( 'a', 100 * 1024 ) . '"}' ), F::text( 'Software', 'NovelAI' ) ), $novelai ),
			'png/novelai-comment-without-software.png' => array( 'NovelAI-shaped settings in Comment without Software NovelAI: a general keyword alone is no Marker.', F::png( F::text( 'Comment', $settings ) ), self::expect( 'no_marker' ) ),
		);
	}

	/**
	 * The profiles ImageMagick keeps in PNG text when it converts an image.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function raw_profiles(): array {
		$file       = static fn( string $base64 ): string => (string) base64_decode( $base64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Real files kept as text.
		$generated  = self::expect( 'generated', array( self::dst( self::GENERATED ) ) );
		$midjourney = static fn( string $container ): array => self::with_tools( self::expect( 'review', array( self::generator( 'Midjourney', $container ) ), 'Midjourney' ), 'Midjourney' );
		$xmp        = F::xmp( 'trainedAlgorithmicMedia' );
		$exif       = "Exif\x00\x00" . F::tiff( 'Midjourney' );
		$program    = F::image_resource( 0x0404, F::iim( 2, 65, 'Midjourney' ) );
		$empty      = F::image_resource( 0x03ED, '' );

		// The most whitespace accepted: a byte for every 16 of data, and 64 more.
		$spaces = str_repeat( " \t\r\n", intdiv( intdiv( strlen( $xmp ), 16 ) + 64, 4 ) ) . str_repeat( ' ', ( intdiv( strlen( $xmp ), 16 ) + 64 ) % 4 );

		return array(
			'png/raw-profile-xmp.png'               => array( 'A PNG ImageMagick wrote from one with XMP: the packet is in a zTXt raw profile, in hex, and its Digital Source Type in a property chunk too. Both are read, each a Signal of its own container.', $file( self::MAGICK_XMP ), self::expect( 'generated', array( self::dst( self::GENERATED ), self::property_dst( self::GENERATED ) ) ) ),
			'png/raw-profile-iptc-from-png.png'     => array( 'A PNG ImageMagick wrote from a PNG: the iptc raw profile, in tEXt, holds Photoshop image resources.', $file( self::MAGICK_IPTC_PNG ), $midjourney( 'iptc' ) ),
			'png/raw-profile-iptc-from-jpeg.png'    => array( 'A PNG ImageMagick wrote from a JPEG: the 8bim raw profile holds the image resources and the iptc one the same IIM block alone.', $file( self::MAGICK_IPTC_JPEG ), $midjourney( 'iptc' ) ),
			'png/raw-profile-exif.png'              => array( 'EXIF in an exif raw profile, as ImageMagick wrote it before the eXIf chunk.', F::png( F::raw_profile( 'exif', $exif ) ), $midjourney( 'exif' ) ),
			'png/raw-profile-other-names.png'       => array( 'The keyword is matched exactly, case included, and the APP1 raw profile is not read.', F::png( F::raw_profile( 'XMP', $xmp ), F::raw_profile( 'APP1', $exif ) ), self::expect( 'no_marker' ) ),
			'png/raw-profile-whitespace-at-cap.png' => array( 'A raw profile header of exactly 64 bytes, the longest accepted, upper-case hex, and as much whitespace among the digits as is accepted, one byte for every 16 of data and 64 more: read.', F::png( F::text( 'Raw profile type xmp', "\nxmp\n" . str_pad( (string) strlen( $xmp ), 58, ' ', STR_PAD_LEFT ) . "\n" . strtoupper( substr( bin2hex( $xmp ), 0, 3 ) ) . $spaces . strtoupper( substr( bin2hex( $xmp ), 3 ) ) ) ), $generated ),
			'png/raw-profile-xmp-at-cap.png'        => array( 'An XMP raw profile of exactly 4 MiB once decoded, the largest accepted, is read.', F::png( F::raw_profile( 'xmp', str_pad( $xmp, 4 * 1024 * 1024 ) ) ), $generated ),
			'png/raw-profile-exif-at-cap.png'       => array( 'An EXIF raw profile of exactly 1 MiB once decoded, the largest accepted, is read.', F::png( F::raw_profile( 'exif', str_pad( $exif, 1024 * 1024, "\x00" ), digits: self::ONE_LINE ) ), $midjourney( 'exif' ) ),
			'png/raw-profile-256.png'               => array( '256 raw profiles, the most payloads kept from one file, the last with an Originating Program: read.', F::png( str_repeat( F::text( 'Raw profile type iptc', "\niptc\n0\n" ), 255 ), F::raw_profile( 'iptc', $program ) ), $midjourney( 'iptc' ) ),
			'png/raw-profile-resources-at-cap.png'  => array( '4096 image resources over two raw profiles, the most walked in one file, the last with an Originating Program: read.', F::png( F::raw_profile( '8bim', str_repeat( $empty, 2048 ) ), F::raw_profile( 'iptc', str_repeat( $empty, 2047 ) . $program ) ), $midjourney( 'iptc' ) ),
			'png/raw-profile-iptc-phut.png'         => array( 'An iptc raw profile starting with a resource signed PHUT is read as image resources: the 8BIM one after it has an Originating Program.', F::png( F::raw_profile( 'iptc', F::image_resource( 0x03ED, '', 'PHUT' ) . $program ) ), $midjourney( 'iptc' ) ),
			'png/raw-profile-iptc-zeros.png'        => array( 'An iptc raw profile of only zero bytes is ignored: no damage.', F::png( F::raw_profile( 'iptc', str_repeat( "\x00", 8 ) ) ), self::expect( 'no_marker' ) ),
		);
	}

	/**
	 * Raw profiles that are damaged or over a cap: each spoils only itself,
	 * and the walk goes on (ADR 0008).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function raw_profile_damage(): array {
		$xmp       = F::xmp( 'trainedAlgorithmicMedia' );
		$size      = strlen( $xmp );
		$exif      = "Exif\x00\x00" . F::tiff( 'Midjourney' );
		$program   = F::image_resource( 0x0404, F::iim( 2, 65, 'Midjourney' ) );
		$empty     = F::image_resource( 0x03ED, '' );
		$failed    = self::expect( 'error', error: 'failed' );
		$review    = self::with_tools( self::expect( 'review', array( self::generator( 'Midjourney', 'iptc' ) ), 'Midjourney', error: 'partial_read' ), 'Midjourney' );
		$generated = self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' );
		$itxt      = F::itxt( 'XML:com.adobe.xmp', $xmp, false );
		$text      = static fn( string $text ): string => F::png( F::text( 'Raw profile type xmp', $text ) );
		$spaces    = str_repeat( ' ', intdiv( $size, 16 ) + 65 );

		// Compressed profiles whose damage is found only once inflated: 16 MiB of digits and one that is not, then as many as fill 32 MiB of text with the XMP profile, or pass it by one byte.
		$mib     = 1024 * 1024;
		$bad     = static fn( int $length, int $text ): string => F::ztxt( 'Raw profile type iptc', str_pad( "\niptc\n" . $length . "\n", $text - 1, '0' ) . 'g' );
		$last    = F::raw_profile( 'xmp', $xmp );
		$left    = 16 * $mib - strlen( F::raw_profile_text( 'xmp', $xmp ) );
		$tiny    = F::ztxt( 'Raw profile type iptc', "\niptc\n1\n" );
		$partial = self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' );

		// 8 MiB of image resources, the last with an Originating Program.
		$large = 8 * 1024 * 1024 - strlen( $program );
		$large = F::image_resource( 0x03ED, str_repeat( "\x00", $large - 12 ) ) . $program;

		return array(
			'png/raw-profile-huge-length.png'         => array( 'A raw profile declaring 8 MiB but holding one byte is damage and uses up nothing: the XMP after it is still read, with a partial read.', F::png( F::raw_profile( 'iptc', 'x', 8 * $mib ), $itxt ), $partial ),
			'png/raw-profile-corrupt-huge-length.png' => array( 'Four small raw profiles declaring 4 MiB whose zlib checksum is wrong do not use up what may be inflated: the sound raw profile after them is read, with a partial read.', F::png( str_repeat( F::chunk( 'zTXt', "Raw profile type xmp\x00\x00" . substr( (string) gzcompress( F::raw_profile_text( 'xmp', $xmp, 4 * $mib ), 9 ), 0, -4 ) . 'xxxx' ), 4 ), $last ), $partial ),
			'png/raw-profile-damaged-255.png'         => array( '255 damaged compressed raw profiles, then a sound one, the 256th and last inflated: it is read, with a partial read.', F::png( str_repeat( $tiny, 255 ), $last ), $partial ),
			'png/raw-profile-damaged-256.png'         => array( '256 damaged compressed raw profiles, then a sound one, which is not inflated: damage.', F::png( str_repeat( $tiny, 256 ), $last ), $failed ),
			'png/raw-profile-damaged-256-itxt.png'    => array( 'Past the 256 compressed raw profiles inflated, the XMP in an iTXt chunk is still read, with a partial read.', F::png( str_repeat( $tiny, 257 ), $itxt ), $partial ),
			'png/raw-profile-inflated-at-cap.png'     => array( 'Two damaged raw profiles and a sound one inflating to exactly 32 MiB of text, the most inflated from the raw profiles of one file: the sound one is read, with a partial read.', F::png( $bad( 8 * $mib, 16 * $mib ), $bad( 8 * $mib, $left ), $last ), $partial ),
			'png/raw-profile-inflated-over-cap.png'   => array( 'The same one byte over 32 MiB of text: the sound raw profile is not read, and is damage.', F::png( $bad( 8 * $mib, 16 * $mib ), $bad( 8 * $mib, $left + 1 ), $last ), $failed ),
			'png/raw-profile-invalid-hex.png'         => array( 'A raw profile with a character that is not a hex digit is damage; the XMP after it is still read, with a partial read.', F::png( F::text( 'Raw profile type exif', substr_replace( F::raw_profile_text( 'exif', $exif ), 'g', 40, 1 ) ), $itxt ), $generated ),
			'png/raw-profile-odd-digits.png'          => array( 'A raw profile with one hex digit more than its length needs: damage.', $text( F::raw_profile_text( 'xmp', $xmp ) . '0' ), $failed ),
			'png/raw-profile-length-short.png'        => array( 'A raw profile declaring one byte less than it holds: damage.', F::png( F::raw_profile( 'xmp', $xmp, $size - 1 ) ), $failed ),
			'png/raw-profile-length-long.png'         => array( 'A raw profile declaring one byte more than it holds: damage.', F::png( F::raw_profile( 'xmp', $xmp, $size + 1 ) ), $failed ),
			'png/raw-profile-no-length.png'           => array( 'A raw profile without a length in its header: damage.', $text( "\nxmp\n" . bin2hex( $xmp ) ), $failed ),
			'png/raw-profile-truncated-stream.png'    => array( 'A raw profile whose zlib stream stops before its end: damage.', F::png( F::chunk( 'zTXt', "Raw profile type xmp\x00\x00" . substr( (string) gzcompress( F::raw_profile_text( 'xmp', $xmp ), 9 ), 0, -6 ) ) ), $failed ),
			'png/raw-profile-header-over-cap.png'     => array( 'A raw profile header of 65 bytes, one more than is accepted: damage.', $text( "\nxmp\n" . str_pad( (string) $size, 59, ' ', STR_PAD_LEFT ) . "\n" . bin2hex( $xmp ) ), $failed ),
			'png/raw-profile-whitespace-over-cap.png' => array( 'One byte of whitespace more than is accepted among the digits of a raw profile: damage.', $text( "\nxmp\n" . $size . "\n" . $spaces . bin2hex( $xmp ) ), $failed ),
			'png/raw-profile-xmp-over-cap.png'        => array( 'An XMP raw profile one byte over 4 MiB once decoded: damage.', F::png( F::raw_profile( 'xmp', str_pad( $xmp, 4 * 1024 * 1024 + 1 ), digits: self::ONE_LINE ) ), $failed ),
			'png/raw-profile-exif-over-cap.png'       => array( 'An EXIF raw profile one byte over 1 MiB once decoded: damage.', F::png( F::raw_profile( 'exif', str_pad( $exif, 1024 * 1024 + 1, "\x00" ), digits: self::ONE_LINE ) ), $failed ),
			'png/raw-profile-total-over-cap.png'      => array( 'An iptc raw profile of exactly 8 MiB once decoded, the most metadata kept from one file, is read; one more byte in a second profile is past the total and is not, with a partial read.', F::png( F::raw_profile( 'iptc', $large, digits: self::ONE_LINE ), F::raw_profile( 'iptc', 'x' ) ), $review ),
			'png/raw-profile-257.png'                 => array( '257 raw profiles, one more than the payloads kept from one file: the last is not read, and is damage.', F::png( str_repeat( F::text( 'Raw profile type iptc', "\niptc\n0\n" ), 256 ), F::raw_profile( 'iptc', $program ) ), $failed ),
			'png/raw-profile-false-resource.png'      => array( 'An 8bim raw profile with a false resource size spoils only itself: the iptc one is read, with a partial read.', F::png( F::raw_profile( '8bim', '8BIM' . pack( 'n', 0x0404 ) . "\x00\x00" . pack( 'N', 5000 ) . 'abc' ), F::raw_profile( 'iptc', F::iim( 2, 65, 'Midjourney' ) ) ), $review ),
			'png/raw-profile-unknown-resource.png'    => array( 'An 8bim raw profile with an unknown resource signature after a sound resource spoils only itself: the iptc one is read, with a partial read.', F::png( F::raw_profile( '8bim', F::image_resource( 0x0404, F::iim( 2, 65, 'DALL-E 3' ) ) . F::image_resource( 0x03ED, '', 'XXXX' ) ), F::raw_profile( 'iptc', F::iim( 2, 65, 'Midjourney' ) ) ), $review ),
			'png/raw-profile-unknown-start.png'       => array( 'An iptc raw profile starting with an unknown resource signature, before the resource with an Originating Program: damage, never no_marker.', F::png( F::raw_profile( 'iptc', F::image_resource( 0x03ED, '', 'XXXX' ) . $program ) ), $failed ),
			'png/raw-profile-unknown-start-xmp.png'   => array( 'The same beside an XMP Digital Source Type, which stands with a partial read.', F::png( F::raw_profile( 'iptc', F::image_resource( 0x03ED, '', 'XXXX' ) . $program ), $itxt ), $generated ),
			'png/raw-profile-photoshop-header.png'    => array( 'An 8bim raw profile starting with a Photoshop 3.0 header, which is not read there, spoils only itself: the iptc one is read, with a partial read.', F::png( F::raw_profile( '8bim', "Photoshop 3.0\x00" . F::image_resource( 0x0404, F::iim( 2, 65, 'DALL-E 3' ) ) ), F::raw_profile( 'iptc', F::iim( 2, 65, 'Midjourney' ) ) ), $review ),
			'png/raw-profile-zeros-then-iim.png'      => array( 'An iptc raw profile starting with 5 zero bytes, then an Originating Program: not only zeros, so damage.', F::png( F::raw_profile( 'iptc', str_repeat( "\x00", 5 ) . F::iim( 2, 65, 'Midjourney' ) ) ), $failed ),
			'png/raw-profile-short-start.png'         => array( 'An iptc raw profile of one byte that starts neither a resource nor a dataset: damage, however short.', F::png( F::raw_profile( 'iptc', 'x' ) ), $failed ),
			'png/raw-profile-resources-over-cap.png'  => array( '4097 image resources over two raw profiles, neither past the cap alone: the whole IPTC container is damage, the Originating Program in the first included, and the XMP stands with a partial read.', F::png( F::raw_profile( 'iptc', $program . str_repeat( $empty, 2048 ) ), F::raw_profile( '8bim', str_repeat( $empty, 2048 ) ), $itxt ), $generated ),
		);
	}

	/**
	 * Generation parameters in EXIF: the A1111 infotext in `UserComment`, in
	 * each character code the research names, NovelAI's settings in WebP, and
	 * ComfyUI's JSON in IFD0 (ADR 0016, research §4). Only the field is kept.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function exif_parameters(): array {
		$infotext = "a secret prompt, café\nNegative prompt: blurry\nSteps: 20, Sampler: Euler a, CFG scale: 7, Seed: 1234, Size: 512x512";
		$comment  = static fn( string $code, string $text ): array => array( 0x9286 => array( 7, $code . $text ) );
		$utf16    = static fn( string $text, string $order ): string => (string) mb_convert_encoding( $text, 'UTF-16' . $order, 'UTF-8' );
		$field    = static fn( string ...$fields ): array => self::expect( 'generated', array_map( static fn( string $f ): array => self::parameters( $f, 'exif' ), array_values( $fields ) ) );
		$graph    = '{"3":{"class_type":"KSampler","inputs":{"text":"a secret prompt"}}}';

		return array(
			'jpeg/exif-usercomment-a1111.jpg'     => array( 'A1111 infotext in UserComment, UNICODE in UTF-16BE in a big-endian TIFF, as the Stable Diffusion web UIs write it.', F::jpeg( F::jpeg_exif( F::tiff_entries( array(), $comment( "UNICODE\x00", $utf16( $infotext, 'BE' ) ) ) ) ), $field( 'UserComment' ) ),
			'jpeg/exif-usercomment-bom.jpg'       => array( 'UNICODE UserComment in UTF-16LE behind a byte order mark, in a big-endian TIFF: the mark wins over the file\'s byte order.', F::jpeg( F::jpeg_exif( F::tiff_entries( array(), $comment( "UNICODE\x00", "\xFF\xFE" . $utf16( 'Steps: 20, Seed: 1', 'LE' ) ) ) ) ), $field( 'UserComment' ) ),
			'jpeg/exif-usercomment-utf16le.jpg'   => array( 'UNICODE UserComment in UTF-16LE without a byte order mark in a big-endian TIFF: the file\'s byte order fails, the other one is read.', F::jpeg( F::jpeg_exif( F::tiff_entries( array(), $comment( "UNICODE\x00", $utf16( $infotext, 'LE' ) ) ) ) ), $field( 'UserComment' ) ),
			'jpeg/exif-usercomment-jis.jpg'       => array( 'JIS UserComment: the infotext line is ASCII.', F::jpeg( F::jpeg_exif( F::tiff_entries( array(), $comment( "JIS\x00\x00\x00\x00\x00", 'a secret prompt' . "\n" . 'Steps: 20, Seed: 1' ) ) ) ), $field( 'UserComment' ) ),
			'jpeg/exif-usercomment-undefined.jpg' => array( 'UserComment with an undefined character code, read as UTF-8.', F::jpeg( F::jpeg_exif( F::tiff_entries( array(), $comment( str_repeat( "\x00", 8 ), $infotext . "\x00" ) ) ) ), $field( 'UserComment' ) ),
			'jpeg/exif-ordinary-comment.jpg'      => array( 'An ordinary UserComment and ImageDescription, even with "Steps:" or "prompt:", give no Marker.', F::jpeg( F::jpeg_exif( F::tiff_entries( array( 0x010E => array( 2, "prompt: a cat on a sofa\x00" ) ), $comment( "ASCII\x00\x00\x00", 'Steps: 120 to the lighthouse, a walk by the sea.' ) ) ) ), self::expect( 'no_marker' ) ),
			'webp/exif-comfyui.webp'              => array(
				'ComfyUI WebP: prompt: JSON in Model and workflow: JSON in Make.',
				F::webp(
					F::riff_chunk(
						'EXIF',
						F::tiff_entries(
							array(
								0x0110 => array( 2, 'prompt:' . $graph . "\x00" ),
								0x010F => array( 2, 'workflow:{"nodes":[]}' . "\x00" ),
							)
						)
					)
				),
				$field( 'Model', 'Make' ),
			),
			'webp/exif-comfyui-past-cap.webp'     => array( 'A ComfyUI prompt longer than 64 KiB is read up to the cap: prompt:{ and "class_type" in the bytes read count, and it is no error.', F::webp( F::riff_chunk( 'EXIF', F::tiff_entries( array( 0x0110 => array( 2, 'prompt:{"3":{"class_type":"KSampler","inputs":{"text":"' . str_repeat( 'a', 70 * 1024 ) . "\"}}}\x00" ) ) ) ) ), $field( 'Model' ) ),
			'webp/exif-usercomment-novelai.webp'  => array( 'NovelAI WebP: its JSON settings in an ASCII UserComment.', F::webp( F::riff_chunk( 'EXIF', F::tiff_entries( array(), $comment( "ASCII\x00\x00\x00", '{"uc":"a secret negative prompt","steps":28,"seed":1}' ) ) ) ), $field( 'UserComment' ) ),
		);
	}

	/**
	 * Files without a Marker, and a format the detector does not read.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function without_marker(): array {
		$bad_crc = static fn( string $chunk ): string => substr( $chunk, 0, -4 ) . 'XXXX';
		$skipped = static fn( array ...$fields ): array => self::expect( 'no_marker' ) + array(
			'skipped_text' => array_map(
				static fn( array $field ): array => array(
					'container' => $field[0],
					'field'     => $field[1],
				),
				array_values( $fields )
			),
		);
		$xmp     = F::xmp( 'trainedAlgorithmicMedia' );
		$iim     = F::iim( 2, 65, 'Midjourney' );
		$others  = array(
			F::chunk( 'eXIf', F::tiff( 'Midjourney' ) ),
			F::raw_profile( 'xmp', $xmp ),
			F::raw_profile( 'exif', "Exif\x00\x00" . F::tiff( 'Midjourney' ) ),
			F::raw_profile( 'iptc', $iim ),
			F::raw_profile( '8bim', F::image_resource( 0x0404, $iim ) ),
		);

		return array(
			'jpeg/no-metadata.jpg'              => array( 'No metadata: no_marker, never "not AI".', F::jpeg(), self::expect( 'no_marker' ) ),
			'png/no-metadata.png'               => array( 'No metadata.', F::png(), self::expect( 'no_marker' ) ),
			'png/text-bad-crc.png'              => array( 'A Software text chunk with a bad CRC is skipped and noted: no error.', F::png( substr( F::text( 'Software', 'Midjourney' ), 0, -1 ) . 'X' ), $skipped( array( 'png_text', 'Software' ) ) ),
			'png/xmp-bad-crc.png'               => array( 'png/itxt-xmp-generated with a bad CRC on its XMP chunk: the packet is skipped and noted, so its Digital Source Type is not read; no error.', F::png( $bad_crc( F::itxt( 'XML:com.adobe.xmp', $xmp, false ) ) ), $skipped( array( 'xmp', 'XML:com.adobe.xmp' ) ) ),
			'png/exif-and-profiles-bad-crc.png' => array( 'An eXIf chunk and the xmp, exif, iptc and 8bim raw profiles, each twice and with a bad CRC, are skipped and each noted once, in the container it would have held: no error.', F::png( ...array_map( $bad_crc, array_merge( $others, $others ) ) ), $skipped( array( 'exif', 'eXIf' ), array( 'xmp', 'Raw profile type xmp' ), array( 'exif', 'Raw profile type exif' ), array( 'iptc', 'Raw profile type iptc' ), array( 'iptc', 'Raw profile type 8bim' ) ) ),
			'webp/no-metadata.webp'             => array( 'No metadata.', F::webp(), self::expect( 'no_marker' ) ),
			'heic/no-items.heic'                => array( 'A meta box with no items.', F::heif( 'heic', array() ), self::expect( 'no_marker' ) ),
			'other/gif.gif'                     => array( 'A format the detector does not read.', "GIF89a\x01\x00\x01\x00\x00\x00\x00;", self::expect( 'unsupported' ) ),
		);
	}

	/**
	 * The WebP layouts that Marker writing starts from and those it writes
	 * (ADR 0018): simple and extended, lossy and lossless, still and animated.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function webp_layouts(): array {
		$none      = self::expect( 'no_marker' );
		$generated = self::expect( 'generated', array( self::dst( self::GENERATED ) ) );
		$xmp       = F::riff_chunk( 'XMP ', F::xmp( 'trainedAlgorithmicMedia' ) );
		$frames    = F::anmf( 0, 0, 4, 4, F::vp8l( 4, 4 ) ) . F::anmf( 2, 2, 2, 2, F::vp8( 2, 2 ) );

		return array(
			'webp/simple-vp8.webp'          => array( 'Simple format, lossy: one "VP8 " chunk of odd length and its padding, no metadata. 36 bytes.', F::webp_of( F::vp8( 4, 3 ) ), $none ),
			'webp/simple-vp8l.webp'         => array( 'Simple format, lossless: one VP8L chunk, no metadata. 26 bytes.', F::webp_of( F::vp8l( 4, 3 ) ), $none ),
			'webp/extended-vp8-xmp.webp'    => array( 'Extended format, lossy, with the XMP flag and the XMP after the image data: what writing into a simple file gives. 0.5 KB.', F::webp_of( F::vp8x( 0x04, 4, 3 ), F::vp8( 4, 3 ), $xmp ), $generated ),
			'webp/extended-all-chunks.webp' => array( 'Extended format with every chunk of a still image in the order of the specification: ICCP, ALPH, "VP8 ", EXIF, "XMP ", then an unknown chunk. 0.6 KB.', F::webp_of( F::vp8x( 0x3C, 4, 3 ), F::riff_chunk( 'ICCP', 'icc' ), F::riff_chunk( 'ALPH', "\x00abc" ), F::vp8( 4, 3 ), F::riff_chunk( 'EXIF', F::tiff( null ) ), $xmp, F::riff_chunk( 'ABCD', 'unknown' ) ), $generated ),
			'webp/animated.webp'            => array( 'Animated: ANIM and two ANMF frames, no metadata. 0.1 KB.', F::webp_of( F::vp8x( 0x02, 4, 4 ), F::anim(), $frames ), $none ),
			'webp/animated-xmp.webp'        => array( 'Animated, with the XMP after the last frame. 0.6 KB.', F::webp_of( F::vp8x( 0x06, 4, 4 ), F::anim(), $frames, $xmp ), $generated ),
			'webp/xmp-after-riff.webp'      => array( 'An "XMP " chunk after the end of the RIFF is no part of the image and is not read. 0.5 KB.', F::webp_of( F::vp8( 4, 3 ) ) . $xmp, $none ),
		);
	}

	/**
	 * False lengths, truncated structures, caps and bombs (ADR 0008).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function damage(): array {
		$png    = F::png( F::text( 'Software', 'x' ) );
		$tiff   = F::tiff( 'Midjourney' );
		$xmp    = F::xmp( 'trainedAlgorithmicMedia' );
		$bomb   = str_repeat( ' ', 6 * 1024 * 1024 );
		$long   = str_repeat( 'a', 256 * 1024 + 1 );
		$failed = self::expect( 'error', error: 'failed' );
		$dated  = F::tiff( null, '2026:11:30 09:15:00' );
		$gimp   = F::tiff( 'GIMP' );
		$iptc   = F::image_resource( 0x0404, F::iim( 2, 65, 'Midjourney' ) );
		$empty  = F::image_resource( 0x03ED, '' );
		$name   = str_repeat( 'a', 50001 );
		$named  = static fn( string $markup ): string => F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', $markup . '</rdf:Description>', $xmp ), true ) );
		$break  = static fn( string $t ): string => substr( $t, 0, 18 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $t, 22 );

		return array(
			'other/empty.bin'                         => array( 'An empty file.', '', $failed ),
			'jpeg/segment-longer-than-file.jpg'       => array( 'A segment length past the end of the file.', "\xFF\xD8\xFF\xE1\xFF\xF0Exif\x00\x00", $failed ),
			'jpeg/segment-length-below-2.jpg'         => array( 'A segment length below 2.', "\xFF\xD8\xFF\xE1\x00\x01" . str_repeat( "\x00", 16 ), $failed ),
			'jpeg/truncated-before-scan.jpg'          => array( 'Truncated inside the XMP segment.', substr( F::jpeg( F::jpeg_xmp( $xmp ) ), 0, 40 ), $failed ),
			'jpeg/exif-ifd-offset-past-end.jpg'       => array( 'An EXIF IFD offset past the end.', F::jpeg( F::jpeg_exif( substr( $tiff, 0, 4 ) . pack( 'N', 0x7FFFFFFF ) ) ), $failed ),
			'jpeg/exif-value-offset-past-end.jpg'     => array( 'An EXIF value offset past the end.', F::jpeg( F::jpeg_exif( substr( $tiff, 0, 18 ) . pack( 'N', 9999 ) . substr( $tiff, 22 ) ) ), $failed ),
			'jpeg/iptc-size-past-segment.jpg'         => array( 'An IPTC resource size past its segment.', F::jpeg( F::segment( 0xED, "Photoshop 3.0\x00" . '8BIM' . pack( 'n', 0x0404 ) . "\x00\x00" . pack( 'N', 5000 ) . 'abc' ) ), $failed ),
			'jpeg/extended-xmp-out-of-range.jpg'      => array( 'An Extended XMP chunk outside its declared length.', F::jpeg( F::jpeg_xmp( self::main_xmp( false ) ), F::jpeg_extended_xmp( self::GUID, 10, 8, 'abcdef' ) ), $failed ),
			'jpeg/extended-xmp-missing.jpg'           => array( 'Declared Extended XMP that is not in the file.', F::jpeg( F::jpeg_xmp( self::main_xmp( false ) ) ), $failed ),
			'jpeg/xmp-external-entity.jpg'            => array( 'XMP with a DTD and an external entity is never resolved.', F::jpeg( F::jpeg_xmp( '<!DOCTYPE x [<!ENTITY e SYSTEM "http://example.com/">]><x>&e;</x>' ) ), $failed ),
			'jpeg/xmp-not-well-formed.jpg'            => array( 'XMP that is not well-formed, with mismatched tags after its Digital Source Type, is damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:RDF>', '', $xmp ) ) ), $failed ),
			'jpeg/xmp-text-after-root.jpg'            => array( 'XMP with an invalid namespace URI and stray text after its root element is not well-formed: damage.', F::jpeg( F::jpeg_xmp( str_replace( array( ' xmlns:xmp=', '</x:xmpmeta>' ), array( ' xmlns:q="a b" xmlns:xmp=', '</x:xmpmeta>stray' ), $xmp ) ) ), $failed ),
			'jpeg/xmp-forged-end-marker.jpg'          => array( 'XMP with an invalid namespace URI, then a processing instruction named like a parser\'s own end marker and stray text after the root element: damage.', F::jpeg( F::jpeg_xmp( str_replace( array( ' xmlns:xmp=', '<?xpacket end="w"?>' ), array( ' xmlns:q="a b" xmlns:xmp=', '<?imprinta-end?>stray' ), $xmp ) ) ), $failed ),
			'jpeg/xmp-cut-in-root.jpg'                => array( 'XMP cut after a complete tag, before the end of its root element, which stays open: damage.', F::jpeg( F::jpeg_xmp( (string) strstr( $xmp, '</x:xmpmeta>', true ) ) ), $failed ),
			'jpeg/xmp-cut-in-instruction.jpg'         => array( 'XMP cut inside a processing instruction after the root element: damage.', F::jpeg( F::jpeg_xmp( str_replace( '<?xpacket end="w"?>', '<?imprinta-end x', $xmp ) ) ), $failed ),
			'jpeg/xmp-instruction-name-invalid.jpg'   => array( 'A processing instruction after the root element whose name is followed by "?" instead of a space or "?>", beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '<?xpacket end="w"?>', '<?x?acket end="w"?>', $xmp ) ) ), $failed ),
			'jpeg/xmp-prefix-undeclared.jpg'          => array( 'An element with an undeclared prefix beside a valid Digital Source Type: XMP that is not namespace-well-formed is damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<q:b/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-dst-prefix-undeclared.jpg'      => array( 'A Digital Source Type whose own prefix is undeclared: damage, never no_marker.', F::jpeg( F::jpeg_xmp( str_replace( ' xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"', '', $xmp ) ) ), $failed ),
			'jpeg/xmp-prefix-undeclared-late.jpg'     => array( 'An undeclared prefix after 100 invalid namespace URIs is still damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', str_repeat( '<a xmlns:q="a b"/>', 100 ) . '<q:b/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-attribute-twice-late.jpg'       => array( 'Two attributes with the same namespace URI and local name, after 100 invalid namespace URIs, are still damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', str_repeat( '<a xmlns:q="a b"/>', 100 ) . '<b xmlns:p="u:x" xmlns:q="u:x" p:c="1" q:c="2"/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-namespace-uri-1025.jpg'         => array( 'A namespace URI of 1025 bytes that no name uses, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( ' xmlns:xmp=', ' xmlns:q="http://ns.example.com/' . str_repeat( 'a', 1003 ) . '" xmlns:xmp=', $xmp ) ) ), $failed ),
			'jpeg/xmp-namespace-uri-in-value.jpg'     => array( 'A default namespace URI of 1026 bytes but 524 characters, declared inside the value of a property that is read: damage, since the limit counts UTF-8 bytes.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<dc:title xmlns:dc="http://purl.org/dc/elements/1.1/"><rdf:Alt><rdf:li><a xmlns="http://ns.example.com/' . str_repeat( 'é', 502 ) . '"/></rdf:li></rdf:Alt></dc:title></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-attributes-1025.jpg'            => array( 'An element with 1025 attributes, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a ' . self::attributes( 1025 ) . '/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-attributes-1025-xmlns.jpg'      => array( 'An element with 1024 attributes and one namespace declaration: damage, since declarations count.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a xmlns:q="u:x" ' . self::attributes( 1024 ) . '/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-declarations-1025.jpg'          => array( '1025 namespace declarations in the whole packet, ten per element at most, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', self::declarations( 1025 - substr_count( $xmp, ' xmlns:' ) ) . '</rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-declarations-1025-spaces.jpg'   => array( '1025 namespace declarations in the whole packet, three of them with a space, a tab or a line break around the "=", beside a valid Digital Source Type: damage, since those three count too.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', self::declarations( 1022 - substr_count( $xmp, ' xmlns:' ) ) . "<a xmlns = \"u:x\"/><a xmlns\t=\t\"u:x\"/><a xmlns\n=\n\"u:x\"/></rdf:Description>", $xmp ) ) ), $failed ),
			'jpeg/xmp-reserved-instructions-1025.jpg' => array( '1025 processing instructions whose name starts with "xml", in any case, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', str_repeat( '<?xmla?>', 1024 ) . '<?XmL-b?></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-bad-reference-in-text.jpg'      => array( 'A bare ampersand in text, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a>b & c</a></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-value-gt-1025.jpg'              => array( '1025 ">" characters in the quoted values of one element, 512 in one attribute and 513 in another, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a b="' . str_repeat( '>', 512 ) . '" c=\'' . str_repeat( '>', 513 ) . '\'/></rdf:Description>', $xmp ) ) ), $failed ),
			'png/xmp-comment-over-cap.png'            => array( 'A comment one byte over 256 KiB, beside a valid Digital Source Type: damage.', F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', '<!--' . $long . '--></rdf:Description>', $xmp ), true ) ), $failed ),
			'png/xmp-cdata-over-cap.png'              => array( 'A CDATA section one byte over 256 KiB, beside a valid Digital Source Type: damage.', F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', '<![CDATA[' . $long . ']]></rdf:Description>', $xmp ), true ) ), $failed ),
			'png/xmp-instruction-over-cap.png'        => array( 'A processing instruction one byte over 256 KiB, name included, beside a valid Digital Source Type: damage.', F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', '<?q ' . substr( $long, 2 ) . '?></rdf:Description>', $xmp ), true ) ), $failed ),
			'png/xmp-element-name-over-cap.png'       => array( 'An element name of 50,001 bytes, one more than libxml reads, beside a valid Digital Source Type: damage.', $named( '<' . $name . '/>' ), $failed ),
			'png/xmp-attribute-name-over-cap.png'     => array( 'An attribute name of 50,001 bytes, one more than libxml reads, beside a valid Digital Source Type: damage.', $named( '<a ' . $name . '=""/>' ), $failed ),
			'png/xmp-instruction-name-over-cap.png'   => array( 'A processing instruction name of 50,001 bytes but 25,001 characters, beside a valid Digital Source Type: damage, since the limit of libxml counts UTF-8 bytes.', $named( '<?' . str_repeat( 'é', 25000 ) . 'a?>' ), $failed ),
			'jpeg/xmp-version-1-1.jpg'                => array( 'XMP declaring XML version 1.1: only 1.0 is read.', F::jpeg( F::jpeg_xmp( '<?xml version="1.1"?>' . $xmp ) ), $failed ),
			'jpeg/partial-read-xmp-kept.jpg'          => array( 'Damaged EXIF beside intact XMP: the AI Signal stands, with a partial read.', F::jpeg( F::jpeg_xmp( $xmp ), F::jpeg_exif( $break( $dated ) ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' ) ),
			'jpeg/iptc-datasets-over-cap.jpg'         => array( '4097 IPTC datasets in two blocks, one more than is read in one file though neither block is past the cap alone: the whole IPTC container is damage, its Originating Program included, and the XMP Digital Source Type stands with a partial read.', F::jpeg( F::jpeg_xmp( $xmp ), F::jpeg_iptc( F::iim( 2, 65, 'Midjourney' ) . str_repeat( F::iim( 2, 25, '' ), 2047 ) ), F::jpeg_iptc( str_repeat( F::iim( 2, 25, '' ), 2049 ) ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' ) ),
			'jpeg/iptc-resources-over-cap.jpg'        => array( '4097 image resources, one more than is read in one file, the last with an Originating Program: damage, never no_marker.', F::jpeg( F::jpeg_resources( str_repeat( $empty, 4096 ) . $iptc ) ), $failed ),
			'jpeg/iptc-resources-over-cap-split.jpg'  => array( '4097 image resources over two APP13 segments, neither past the cap alone, the first resource with an Originating Program: the whole IPTC container is damage, that block included, and the XMP Digital Source Type stands with a partial read.', F::jpeg( F::jpeg_xmp( $xmp ), F::jpeg_resources( $iptc . str_repeat( $empty, 2048 ) ), F::jpeg_resources( str_repeat( $empty, 2048 ) ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' ) ),
			'jpeg/iptc-resources-over-cap-phut.jpg'   => array( '4096 image resources, the first with an Originating Program, then one signed PHUT: one more than is read in one file, so damage.', F::jpeg( F::jpeg_resources( $iptc . str_repeat( $empty, 4095 ) . F::image_resource( 0x03ED, '', 'PHUT' ) ) ), $failed ),
			'jpeg/iptc-unknown-signature.jpg'         => array( 'An image resource with an unknown signature before the one with an Originating Program: damage, never no_marker.', F::jpeg( F::jpeg_resources( F::image_resource( 0x03ED, '', 'XXXX' ) . $iptc ) ), $failed ),
			'jpeg/iptc-unknown-tail.jpg'              => array( 'Image resources ending in 13 bytes, twelve zeros and one that is not: not padding, so the whole IPTC container is damage, the Originating Program before them included, and the XMP Digital Source Type stands with a partial read.', F::jpeg( F::jpeg_xmp( $xmp ), F::jpeg_resources( $iptc . str_repeat( "\x00", 12 ) . 'x' ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' ) ),
			'jpeg/iptc-iim-junk.jpg'                  => array( 'An IIM block with 5 bytes that are no dataset before its Originating Program: damage, never no_marker.', F::jpeg( F::jpeg_iptc( F::iim( 2, 25, '' ) . 'junk!' . F::iim( 2, 65, 'Midjourney' ) ) ), $failed ),
			'jpeg/iptc-iim-tail.jpg'                  => array( 'An IIM block with an Originating Program ending in 5 bytes, four zeros and one that is not: not padding, so that block is damage, and the one after it is still read, with a partial read.', F::jpeg( F::jpeg_iptc( F::iim( 2, 65, 'DALL-E 3' ) . "\x00\x00\x00\x00x" ), F::jpeg_iptc( F::iim( 2, 65, 'Midjourney' ) ) ), self::with_tools( self::expect( 'review', array( self::generator( 'Midjourney', 'iptc' ) ), 'Midjourney', error: 'partial_read' ), 'Midjourney' ) ),
			'jpeg/damage-without-ai-signal.jpg'       => array( 'Damaged EXIF and no AI Signal: error, never no_marker.', F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ), F::jpeg_exif( $break( $gimp ) ) ), self::expect( 'error', array( self::dst( self::CAPTURE ) ), error: 'failed' ) ),
			'png/chunk-longer-than-file.png'          => array( 'A chunk length past the end of the file.', substr( $png, 0, 33 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $png, 37 ), $failed ),
			'png/truncated-in-chunk.png'              => array( 'Truncated inside a chunk; the Software chunk read before it gives the tool.', substr( $png, 0, -20 ), self::expect( 'error', array(), 'x', error: 'failed' ) ),
			'png/ztxt-truncated-stream.png'           => array( 'A zTXt chunk with a truncated zlib stream.', F::png( F::chunk( 'zTXt', "Software\x00\x00" . substr( (string) gzcompress( 'Midjourney' ), 0, -6 ) ) ), $failed ),
			'png/compressed-xmp-bomb.png'             => array( 'Compressed XMP inflating past the cap.', F::png( F::itxt( 'XML:com.adobe.xmp', $bomb, true ) ), $failed ),
			'png/ztxt-bomb.png'                       => array( 'A zTXt chunk inflating past the cap.', F::png( F::ztxt( 'Software', $bomb ) ), $failed ),
			'webp/walk-cap.webp'                      => array( 'More chunks than the walk reads.', F::webp( str_repeat( F::riff_chunk( 'ANMF', '' ), 16385 ), F::riff_chunk( 'XMP ', $xmp ) ), $failed ),
			'webp/chunk-longer-than-riff.webp'        => array( 'A chunk length past the RIFF.', F::webp( 'EXIF' . pack( 'V', 0x00FFFFFF ) . 'MM' ), $failed ),
			'heic/walk-cap.heic'                      => array( '1025 top-level boxes, one more than are walked, and no AI Signal: an error, never no marker. 8.3 KB.', F::heif( 'heic', array() ) . str_repeat( F::box( 'free', '' ), 1022 ), $failed ),
			'heic/box-longer-than-file.heic'          => array( 'A box length past the end of the file.', F::ftyp( 'heic', array( 'mif1' ) ) . pack( 'N', 0x00FFFFFF ) . 'meta', $failed ),
			'heic/extent-past-end.heic'               => array( 'An item extent past the end of the file.', substr( F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( $tiff ) ) ) ), 0, -10 ), $failed ),
			'avif/iloc-unknown-version.avif'          => array( 'An iloc box of an unknown version.', str_replace( 'iloc' . chr( 0 ), 'iloc' . chr( 3 ), F::heif( 'avif', array( self::item( 'mime', $xmp ) ) ) ), $failed ),
		);
	}

	/**
	 * PNG damage inside a chunk: it spoils only that container, and the XMP
	 * after it is still read (ADR 0008).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function png_damage_then_xmp(): array {
		$mib     = 1024 * 1024;
		$xmp     = F::xmp( 'trainedAlgorithmicMedia' );
		$plain   = F::xmp( null );
		$itxt    = F::itxt( 'XML:com.adobe.xmp', $xmp, false );
		$last    = F::itxt( 'XML:com.adobe.xmp', $xmp, true );
		$dst     = array( self::dst( self::GENERATED ) );
		$partial = self::expect( 'generated', $dst, error: 'partial_read' );
		$failed  = self::expect( 'error', error: 'failed' );
		$lost    = self::expect( 'generated', $dst, c2pa: 'embedded', readable: false, error: 'partial_read' );
		$zlib    = static fn( string $text ): string => (string) gzcompress( $text, 9 );
		$ztxt    = static fn( string $keyword, string $stream ): string => F::chunk( 'zTXt', $keyword . "\x00\x00" . $stream );
		$itxt_z  = static fn( string $stream ): string => F::chunk( 'iTXt', "XML:com.adobe.xmp\x00\x01\x00\x00\x00" . $stream );
		$padded  = static fn( int $length ): string => F::itxt( 'XML:com.adobe.xmp', str_pad( $plain, $length ), true );

		// Two XMP packets that leave exactly $free bytes of the 8 MiB kept from one file.
		$fill  = static fn( int $free ): string => $padded( 4 * $mib ) . $padded( 4 * $mib - $free );
		$large = F::tiff( str_repeat( 'x', strlen( $xmp ) ) );
		$store = C::store_with( self::GENERATED );
		$none  = str_repeat( F::text( 'Raw profile type iptc', "\niptc\n0\n" ), 253 );

		// Compressed chunks whose damage is found only once inflated.
		$tiny = $ztxt( 'Software', substr( $zlib( 'x' ), 0, -4 ) );
		$over = str_repeat( F::itxt( 'XML:com.adobe.xmp', str_repeat( ' ', 4 * $mib + 1 ), true ), 7 );

		return array(
			'png/damage-parameters-corrupt.png'         => array( 'Compressed generation parameters whose zlib stream is corrupt: damage of that chunk only, and the XMP after it is read.', F::png( $ztxt( 'parameters', 'not a zlib stream' ), $itxt ), $partial ),
			'png/damage-parameters-truncated.png'       => array( 'Compressed generation parameters whose zlib stream stops within the first 64 bytes of text: what was read still counts, the chunk is damage, and the XMP after it is read.', F::png( $ztxt( 'parameters', substr( $zlib( 'a secret prompt' ), 0, -6 ) ), $itxt ), self::expect( 'generated', array( ...$dst, self::parameters( 'parameters' ) ), error: 'partial_read' ) ),
			'png/damage-parameters-truncated-alone.png' => array( 'Compressed generation parameters whose zlib stream stops before any text: damage, never no_marker.', F::png( $ztxt( 'parameters', substr( $zlib( 'a secret prompt' ), 0, 2 ) ) ), $failed ),
			'png/damage-parameters-header.png'          => array( 'Generation parameters in an iTXt chunk that ends inside its header fields: damage of that chunk only, and the XMP after it is read.', F::png( F::chunk( 'iTXt', "workflow\x00\x01\x00en" ), $itxt ), $partial ),
			'png/damage-software-corrupt.png'           => array( 'A Software text whose zlib stream is corrupt: damage of that chunk only, and the XMP after it is read.', F::png( $ztxt( 'Software', 'not a zlib stream' ), $itxt ), $partial ),
			'png/damage-software-truncated.png'         => array( 'A Software text whose zlib stream stops before its end: damage of that chunk only, and the XMP after it is read.', F::png( $ztxt( 'Software', substr( $zlib( 'Midjourney' ), 0, -6 ) ), $itxt ), $partial ),
			'png/damage-software-over-cap.png'          => array( 'A Software text inflating to one byte over 64 KiB: damage of that chunk only, and the XMP after it is read.', F::png( F::ztxt( 'Software', str_repeat( 'a', 64 * 1024 + 1 ) ), $itxt ), $partial ),
			'png/damage-xmp-itxt-corrupt.png'           => array( 'XMP in iTXt whose zlib stream is corrupt: damage of that chunk only, and the XMP after it is read.', F::png( $itxt_z( 'not a zlib stream' ), $itxt ), $partial ),
			'png/damage-xmp-itxt-truncated.png'         => array( 'XMP in iTXt whose zlib stream stops before its end: damage of that chunk only, and the XMP after it is read.', F::png( $itxt_z( substr( $zlib( $plain ), 0, -6 ) ), $itxt ), $partial ),
			'png/damage-xmp-itxt-over-cap.png'          => array( 'XMP in iTXt inflating to one byte over 4 MiB: damage of that chunk only, and the XMP after it is read.', F::png( $padded( 4 * $mib + 1 ), $itxt ), $partial ),
			'png/damage-xmp-ztxt-corrupt.png'           => array( 'XMP in zTXt whose zlib stream is corrupt: damage of that chunk only, and the XMP after it is read.', F::png( $ztxt( 'XML:com.adobe.xmp', 'not a zlib stream' ), $itxt ), $partial ),
			'png/damage-exif-past-total.png'            => array( 'An eXIf chunk that would pass the 8 MiB of metadata kept from one file is damage and is not counted: the XMP after it fills those 8 MiB exactly and is read.', F::png( $fill( strlen( $xmp ) ), F::chunk( 'eXIf', $large ), $itxt ), $partial ),
			'png/damage-refused-not-a-payload.png'      => array( 'An eXIf chunk refused for the 8 MiB does not count towards the 256 payloads either: with 255 kept, the XMP after it is the 256th and is read.', F::png( $fill( strlen( $xmp ) ), $none, F::chunk( 'eXIf', $large ), $itxt ), $partial ),
			'png/damage-c2pa-past-total.png'            => array( 'A caBX chunk that would pass the 8 MiB of metadata kept from one file: the store is embedded but not readable, and the XMP after it is read.', F::png( $fill( strlen( $xmp ) ), F::chunk( 'caBX', str_pad( $store, strlen( $xmp ) + 1, "\x00" ) ), $itxt ), $lost ),
			'png/damage-c2pa-refused-then-sound.png'    => array( 'A caBX chunk refused for the 8 MiB, then a sound one that fits: two manifest stores, so none counts, though only one could be kept.', F::png( $fill( strlen( $store ) ), F::chunk( 'caBX', $store . "\x00" ), F::chunk( 'caBX', $store ) ), self::expect( 'error', c2pa: 'embedded', readable: false, error: 'failed' ) ),
			'png/damage-c2pa-sound-then-refused.png'    => array( 'A sound caBX chunk, then one refused for the 8 MiB: two manifest stores, so none counts, not even the one that declares AI and was kept.', F::png( $fill( strlen( $store ) ), F::chunk( 'caBX', $store ), F::chunk( 'caBX', $store ) ), self::expect( 'error', c2pa: 'embedded', readable: false, error: 'failed' ) ),
			'png/damage-inflated-255.png'               => array( '255 damaged compressed Software texts, then compressed XMP, the 256th and last inflated of the two: it is read, with a partial read.', F::png( str_repeat( $tiny, 255 ), $last ), $partial ),
			'png/damage-inflated-256.png'               => array( '256 damaged compressed Software texts, then compressed XMP, which is not inflated: damage.', F::png( str_repeat( $tiny, 256 ), $last ), $failed ),
			'png/damage-inflated-256-others.png'        => array( 'Past the 256 compressed Software and XMP texts inflated, a compressed raw profile and uncompressed parameters are still read, with a partial read.', F::png( str_repeat( $tiny, 257 ), F::raw_profile( 'xmp', $xmp ), F::text( 'parameters', 'a secret prompt' ) ), self::expect( 'generated', array( ...$dst, self::parameters( 'parameters' ) ), error: 'partial_read' ) ),
			'png/damage-inflated-at-cap.png'            => array( 'Seven compressed XMP packets over their cap, each counted as the 4 MiB inflated, and two sound ones that make exactly 32 MiB, the most inflated from the Software and XMP of one file: the last is read, with a partial read.', F::png( $over, $padded( 4 * $mib - strlen( $xmp ) ), $last ), $partial ),
			'png/damage-inflated-over-cap.png'          => array( 'The same one byte over 32 MiB: the last packet is not read, and is damage.', F::png( $over, $padded( 4 * $mib - strlen( $xmp ) + 1 ), $last ), $failed ),
		);
	}

	/**
	 * Damage inside a JPEG segment, a WebP chunk or an ISOBMFF box or item:
	 * it spoils only that container, and the walk goes on to what follows
	 * (ADR 0008). The JPEG and WebP payloads are refused by the 256 payloads
	 * kept from one file, the one cap a small file can reach.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function damage_walks_on(): array {
		$xmp     = F::xmp( 'trainedAlgorithmicMedia' );
		$dst     = array( self::dst( self::GENERATED ) );
		$partial = self::expect( 'generated', $dst, error: 'partial_read' );
		$exif    = F::tiff( null );
		$store   = C::store_with( self::GENERATED );
		$iptc    = F::jpeg_resources( F::image_resource( 0x0404, F::iim( 2, 65, 'Midjourney' ) ) );

		// A truncated C2PA uuid box: its purpose, but not the 8 bytes that follow it.
		$truncated = F::box( 'uuid', "\xD8\xFE\xC3\xD6\x1B\x0E\x48\x3C\x92\x97\x58\x28\x87\x7E\xC4\x81\x00\x00\x00\x00manifest\x00" );
		$ftyp      = F::ftyp( 'heic', array( 'mif1', 'miaf' ) );

		// The first extent offset of the first iloc entry (version 0, no base offset), moved past the end of the file.
		$far = static fn( string $heif ): string => substr_replace( $heif, pack( 'N', 0x7FFFFFF0 ), (int) strpos( $heif, 'iloc' ) + 18, 4 );

		// $length bytes from $at split into $count extents in order.
		$pieces = static fn( int $at, int $length, int $count ): array => array_map( static fn( int $i ): array => array( $at + intdiv( $i * $length, $count ), intdiv( ( $i + 1 ) * $length, $count ) - intdiv( $i * $length, $count ) ), range( 0, $count - 1 ) );

		// A sound Exif item naming Midjourney in 65 extents, one more than an item may have, then an XMP item, both in idat: a higher cap would add its Signal.
		$named  = F::heif_exif( str_pad( F::tiff( 'Midjourney' ), 80, "\x00" ) );
		$spread = self::heif_iloc( static fn(): array => array( array( 'Exif', 1, $pieces( 0, strlen( $named ), 65 ) ), array( 'mime', 1, array( array( strlen( $named ), strlen( $xmp ) ) ) ) ), $named . $xmp );

		// The XMP in 64 extents of idat, the most an item may have.
		$split = self::heif_iloc( static fn(): array => array( array( 'mime', 1, $pieces( 0, strlen( $xmp ), 64 ) ) ), $xmp );

		// 26 XMP items of 63 sound extents of 8 KiB each, more than the 12 MiB read from one file in all, and a last extent one byte past the end of the file; then a sound XMP item longer than one extent, so what those reads would leave of the 12 MiB cannot hold it.
		$region = 8 * 1024;
		$long   = str_pad( $xmp, $region + 1 );
		$false  = self::heif_iloc(
			static function ( int $mdat ) use ( $region, $long ): array {
				$end     = $mdat + $region + strlen( $long );
				$damaged = array( 'mime', 0, array( ...array_fill( 0, 63, array( $mdat, $region ) ), array( $end - 1, 2 ) ) );
				return array( ...array_fill( 0, 26, $damaged ), array( 'mime', 0, array( array( $mdat + $region, strlen( $long ) ) ) ) );
			},
			'',
			str_repeat( "\x00", $region ) . $long
		);

		// XMP (1 extent), then meta boxes of zero-size extents, then one with an Exif item naming Midjourney: 16384 extents, the most walked in a file.
		$near  = F::heif( 'heic', array( self::item( 'mime', $xmp ) ), 1 ) . self::empty_extents( 16381 );
		$brand = strlen( $ftyp );
		$midj  = F::heif_exif( F::tiff( 'Midjourney' ) );
		$exact = $near . self::empty_extents( 1 ) . substr( F::heif( 'heic', array( self::item( 'Exif', $midj ) ), 1 ), $brand );

		// Past the cap: the second item has two extents, the 16384th and the 16385th; the meta box after it has one.
		$whole    = array( 0, strlen( $midj ) );
		$overflow = substr( self::heif_iloc( static fn(): array => array( array( 'Exif', 1, array( $whole ) ), array( 'Exif', 1, array( $whole, $whole ) ) ), $midj ), $brand );
		$later    = substr( F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( F::tiff( 'DALL-E' ) ) ) ), 1 ), $brand );

		// The entries of the file, iinf and iloc together: 2 for the XMP, 4 x 4095 in meta boxes of items with no extents, 2 for an Exif item naming Midjourney. 16384, the most walked in a file.
		$listed = F::heif( 'heic', array( self::item( 'mime', $xmp ) ), 1 );
		$full   = $listed . str_repeat( self::empty_extents( 0, items: 4094 ), 4 ) . substr( F::heif( 'heic', array( self::item( 'Exif', $midj ) ), 1 ), $brand );

		// Past the cap: 2 entries, 3 x 4095, 4094 with an item of 65 extents, then a meta box of two items whose second iloc item is the 16385th; the meta box after it has 2.
		$passed = $listed . str_repeat( self::empty_extents( 0, items: 4094 ), 3 ) . self::empty_extents( 65, 65, 4093 ) . $overflow . $later;

		// The same count in iinf alone, beside an empty iloc: a box that is not an infe, an infe of version 2 that is not wanted and 14 of version 0, over and over.
		$other = F::box( 'free', "\x00" ) . F::full_box( 'infe', 2, pack( 'nn', 1, 0 ) . 'hvc1' ) . str_repeat( F::box( 'infe', "\x00" ), 14 );
		$iinf  = static fn( string $entries, int $count ): string => F::full_box( 'meta', 0, F::full_box( 'iinf', 0, pack( 'n', $count ) . $entries ) . F::full_box( 'iloc', 0, "\x00\x00\x00\x00" ) );
		$types = $ftyp . str_repeat( $iinf( str_repeat( $other, 256 ), 4096 ), 4 ) . $iinf( F::box( 'infe', "\x00" ), 1 );

		// The child boxes of the file: 4 in the meta box of the XMP, 3 x 1024 (the most in one box) and 1016 empty ones, 4 in the meta box of an Exif item naming Midjourney. 4096, the most walked in a file.
		$parent = static fn( int $count ): string => F::full_box( 'meta', 0, F::box( 'iref', '' ) . str_repeat( F::box( 'free', '' ), $count - 1 ) );
		$filled = $listed . str_repeat( $parent( 1024 ), 3 ) . $parent( 1016 );
		$last   = substr( F::heif( 'heic', array( self::item( 'Exif', $midj ) ), 1 ), $brand );

		// Past the cap: an empty box after everything the Exif item needs is the 4097th; the meta box after it has 4.
		$crowded = $filled . F::box( 'meta', substr( $last, 8 ) . F::box( 'free', '' ) ) . $later;

		// One meta box past its own cap, far from that of the file: the 4 child boxes of an Exif item naming Midjourney and 1021 empty ones, 1025.
		$packed = F::box( 'meta', substr( $last, 8 ) . str_repeat( F::box( 'free', '' ), 1021 ) );

		return array(
			'jpeg/damage-payload-count-then-comment.jpg' => array( '256 EXIF segments, then one more, refused by the 256 payloads kept from one file: the walk goes on, and the comment after it gives an AI mention, with a partial read. 6.2 KB.', F::jpeg( str_repeat( F::jpeg_exif( $exif ), 257 ), F::segment( 0xFE, 'Made with Midjourney' ) ), self::with_tools( self::expect( 'review', array( self::mention( 'Midjourney', 'Comment', 'jpeg_comment' ) ), error: 'partial_read' ), 'Midjourney' ) ),
			'jpeg/damage-app13-refused.jpg'              => array( 'XMP, an APP13 segment naming Midjourney, 254 EXIF segments, then a second APP13 segment refused by the 256 payloads: the image resources are joined from every APP13 segment, so the whole IPTC container is lost, and the XMP Digital Source Type stands with a partial read. 6.7 KB.', F::jpeg( F::jpeg_xmp( $xmp ), $iptc, str_repeat( F::jpeg_exif( $exif ), 254 ), $iptc ), $partial ),
			'webp/damage-payload-count-then-c2pa.webp'   => array( 'XMP, 255 EXIF chunks, then one more refused by the 256 payloads kept from one file: the walk goes on to the C2PA chunk after it, so the store is embedded, though refused too and not readable, and the XMP Digital Source Type stands with a partial read. 6.7 KB.', F::webp( F::riff_chunk( 'XMP ', $xmp ), str_repeat( F::riff_chunk( 'EXIF', $exif ), 256 ), F::riff_chunk( 'C2PA', $store ) ), self::expect( 'generated', $dst, c2pa: 'embedded', readable: false, error: 'partial_read' ) ),
			'heic/damage-item-then-xmp.heic'             => array( 'An Exif item whose extent lies past the end of the file, then an XMP item in the same meta box: the damaged item spoils only itself, and the XMP is read, with a partial read. 0.7 KB.', $far( F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( F::tiff( 'Midjourney' ) ) ), self::item( 'mime', $xmp ) ) ) ), $partial ),
			'heic/damage-extents-then-xmp.heic'          => array( 'A sound Exif item naming Midjourney, split into 65 extents, one more than an item may have, then an XMP item in the same meta box: the item is damage and gives no Signal, and the XMP is read, with a partial read. 1.3 KB.', $spread, $partial ),
			'heic/xmp-item-64-extents.heic'              => array( 'An XMP item split into 64 extents of idat, the most an item may have: the pieces are joined and read. 1.1 KB.', $split, self::expect( 'generated', $dst ) ),
			'heic/damage-false-extent-after-sound-ones.heic' => array( '26 XMP items whose 63 sound extents add up to more than the 12 MiB read from one file and whose last extent ends one byte past the end of the file, then a sound XMP item: every extent is checked before any is read, so the damaged items use up nothing and the last one is read, with a partial read. 31 KB.', $false, $partial ),
			'heic/iloc-extents-at-cap.heic'              => array( 'An XMP item, two meta boxes whose iloc fields all have size 0, then an Exif item naming Midjourney: 16384 extents over the whole file, the most walked, so both items are read and nothing is damage. 2.5 KB.', $exact, self::with_tools( self::expect( 'generated', array( self::dst( self::GENERATED ), self::generator( 'Midjourney', 'exif' ) ), 'Midjourney' ), 'Midjourney' ) ),
			'heic/damage-item-extents-then-cap.heic'     => array( 'A meta box with one item of 65 extents, one more than an item may have, then the 16384 extents of iloc-extents-at-cap: the item is damage, but its extents are not walked and do not count towards the 16384, so both items after it are read, with a partial read. 2.6 KB.', $ftyp . self::empty_extents( 65, 65 ) . substr( $exact, $brand ), self::with_tools( self::expect( 'generated', array( self::dst( self::GENERATED ), self::generator( 'Midjourney', 'exif' ) ), 'Midjourney', error: 'partial_read' ), 'Midjourney' ) ),
			'heic/damage-iloc-extents-then-later-meta.heic' => array( 'An XMP item, a meta box whose iloc fields all have size 0, a meta box whose second item takes the file to 16385 extents, one more than are walked, then one with a single extent: neither the item naming Midjourney before the cap nor the one naming DALL-E in the later meta box is read, and the XMP stands with a partial read. 2.6 KB.', $near . $overflow . $later, $partial ),
			'heic/iloc-extents-over-cap.heic'            => array( 'One meta box whose iloc fields all have size 0, with 16385 extents, one more than are walked, and no AI Signal elsewhere: an error, never no marker. 1.6 KB.', $ftyp . self::empty_extents( 16385 ), self::expect( 'error', error: 'failed' ) ),
			'heic/items-at-cap.heic'                     => array( 'An XMP item, four meta boxes of items with no extents, then an Exif item naming Midjourney: 16384 entries in the iinf and iloc boxes of the whole file, the most walked, so both items are read and nothing is damage. 99 KB.', $full, self::with_tools( self::expect( 'generated', array( self::dst( self::GENERATED ), self::generator( 'Midjourney', 'exif' ) ), 'Midjourney' ), 'Midjourney' ) ),
			'heic/damage-items-then-later-meta.heic'     => array( 'An XMP item, four meta boxes of items with no extents, but for one of 65, a meta box whose second iloc item takes the file to 16385 iinf and iloc entries, one more than are walked, then one with a single item: neither the item naming Midjourney before the cap nor the one naming DALL-E in the later meta box is read, and the XMP stands with a partial read. 99 KB.', $passed, $partial ),
			'heic/iinf-items-over-cap.heic'              => array( 'Five meta boxes with an empty iloc and 16385 iinf entries in all, one more than are walked, none of them an Exif or XMP item (boxes that are not infe, infe of version 0 and of version 2), and no AI Signal elsewhere: an error, never no marker. 159 KB.', $types, self::expect( 'error', error: 'failed' ) ),
			'heic/children-at-cap.heic'                  => array( 'An XMP item, four meta boxes of empty child boxes, three of them with 1024, the most in one box, then an Exif item naming Midjourney: 4096 child boxes in the meta boxes of the whole file, the most walked, so both items are read and nothing is damage. 34 KB.', $filled . $last, self::with_tools( self::expect( 'generated', array( self::dst( self::GENERATED ), self::generator( 'Midjourney', 'exif' ) ), 'Midjourney' ), 'Midjourney' ) ),
			'heic/damage-children-then-later-meta.heic'  => array( 'An XMP item, four meta boxes of empty child boxes, a meta box whose last child box, an empty one, takes the file to 4097, one more than are walked, then one with a single item: neither the item naming Midjourney before the cap nor the one naming DALL-E in the later meta box is read, and the XMP stands with a partial read. 34 KB.', $crowded, $partial ),
			'heic/children-over-cap.heic'                => array( 'Five meta boxes of empty child boxes, 4097 in all, one more than are walked, and no AI Signal elsewhere: an error, never no marker. 33 KB.', $ftyp . str_repeat( $parent( 1024 ), 4 ) . $parent( 1 ), self::expect( 'error', error: 'failed' ) ),
			'heic/damage-meta-children-then-xmp.heic'    => array( 'A meta box with an Exif item naming Midjourney and 1025 child boxes, one more than are walked in one box, then a meta box with an XMP item: the first box spoils only itself, so its item is not read, and the XMP is read, with a partial read. 9.0 KB.', $ftyp . $packed . substr( $listed, $brand ), $partial ),
			'heic/boxes-at-cap.heic'                     => array( '1024 top-level boxes, the most walked, the last a meta box with an XMP item: it is read and nothing is damage. 8.8 KB.', $ftyp . str_repeat( F::box( 'free', '' ), 1022 ) . substr( $listed, $brand ), self::expect( 'generated', $dst ) ),
			'avif/damage-meta-then-c2pa.avif'            => array( 'A meta box whose iloc has an unknown version, then a C2PA uuid box: the meta box spoils only itself, and the store after it is read, with a partial read. 1.1 KB.', str_replace( 'iloc' . chr( 0 ), 'iloc' . chr( 3 ), F::heif( 'avif', array( self::item( 'mime', F::xmp( null ) ) ) ) ) . C::bmff_box( $store ), self::expect( 'generated', array( self::dst( self::GENERATED, 'c2pa' ) ), self::TEST_TOOL, c2pa: 'embedded', error: 'partial_read' ) ),
			'heic/damage-c2pa-truncated-then-xmp.heic'   => array( 'A truncated C2PA uuid box, then a meta box with an XMP item: the box spoils only itself, so the store is embedded but not readable, and the XMP after it is read, with a partial read. 0.7 KB.', $ftyp . $truncated . substr( F::heif( 'heic', array( self::item( 'mime', $xmp ) ), 1 ), strlen( $ftyp ) ), self::expect( 'generated', $dst, c2pa: 'embedded', readable: false, error: 'partial_read' ) ),
		);
	}

	/**
	 * A HEIC whose `iloc` (version 1, 4-byte offsets and lengths) is written
	 * by hand, beside an `idat` and, after the `meta` box, an `mdat`.
	 *
	 * @param callable $items Given the file offset of the `mdat` content, the items: type ("Exif" or "mime"), construction method, extents (offset, length).
	 * @param string   $idat  Content of the `idat`.
	 * @param string   $mdat  Content of the `mdat`; none when empty.
	 */
	private static function heif_iloc( callable $items, string $idat, string $mdat = '' ): string {
		$ftyp = F::ftyp( 'heic', array( 'mif1', 'miaf' ) );
		$meta = static function ( int $start ) use ( $items, $idat ): string {
			$list    = $items( $start );
			$infes   = '';
			$entries = '';
			foreach ( $list as $i => [ $type, $method, $extents ] ) {
				$infes   .= F::full_box( 'infe', 2, pack( 'nn', $i + 1, 0 ) . $type . "\x00" . ( 'mime' === $type ? "application/rdf+xml\x00" : '' ) );
				$entries .= pack( 'nnnn', $i + 1, $method, 0, count( $extents ) );
				foreach ( $extents as [ $offset, $length ] ) {
					$entries .= pack( 'NN', $offset, $length );
				}
			}
			return F::full_box( 'meta', 0, F::full_box( 'hdlr', 0, "\x00\x00\x00\x00pict" . str_repeat( "\x00", 13 ) ) . F::full_box( 'iinf', 0, pack( 'n', count( $list ) ) . $infes ) . F::full_box( 'iloc', 1, "\x44\x00" . pack( 'n', count( $list ) ) . $entries ) . F::box( 'idat', $idat ) );
		};

		// The meta box's length does not depend on the offsets, so build it twice.
		$start = strlen( $ftyp ) + strlen( $meta( 0 ) ) + 8;

		return $ftyp . $meta( $start ) . ( '' === $mdat ? '' : F::box( 'mdat', $mdat ) );
	}

	/**
	 * A `meta` box listing one Exif item, whose `iloc` (version 0) gives every
	 * field size 0, so an extent takes no bytes: $extents in all, at most
	 * $per_item for each item, then items with no extents up to $items.
	 *
	 * @param int $extents  Extents in all.
	 * @param int $per_item Most extents of one item.
	 * @param int $items    Fewest items in the `iloc`.
	 */
	private static function empty_extents( int $extents, int $per_item = 64, int $items = 0 ): string {
		$counts  = array_pad( array( ...array_fill( 0, intdiv( $extents, $per_item ), $per_item ), $extents % $per_item ), $items, 0 );
		$entries = '';
		foreach ( $counts as $i => $count ) {
			$entries .= pack( 'nnn', $i + 1, 0, $count );
		}

		return F::full_box( 'meta', 0, F::full_box( 'iinf', 0, pack( 'n', 1 ) . F::full_box( 'infe', 2, pack( 'nn', 1, 0 ) . "Exif\x00" ) ) . F::full_box( 'iloc', 0, "\x00\x00" . pack( 'n', count( $counts ) ) . $entries ) );
	}

	/**
	 * JPEG damage that comes after, or beside, what the reader joins at the
	 * end of its walk: Extended XMP, image resources and the C2PA store (ADR 0008).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function jpeg_walk_damage(): array {
		$generated = F::xmp( 'trainedAlgorithmicMedia' );
		$half      = intdiv( strlen( $generated ), 2 );
		$main      = F::jpeg_xmp( self::main_xmp( false ) );
		$extended  = $main . F::jpeg_extended_xmp( self::GUID, strlen( $generated ), 0, $generated );
		$halves    = $main . F::jpeg_extended_xmp( self::GUID, strlen( $generated ), 0, substr( $generated, 0, $half ) ) . F::jpeg_extended_xmp( self::GUID, strlen( $generated ), $half, substr( $generated, $half ) );
		$bad_iptc  = F::segment( 0xED, "Photoshop 3.0\x00" . '8BIM' . pack( 'n', 0x0404 ) . "\x00\x00" . pack( 'N', 0xFFFFFFFF ) . 'abc' );
		$partial   = self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' );

		$segments = C::jpeg_segments( C::store_with( self::GENERATED ), 100 );
		$store    = implode( '', $segments );
		$remote   = F::jpeg_xmp( self::provenance_xmp( self::REMOTE ) );
		$embedded = self::expect( 'generated', array( self::dst( self::GENERATED, 'c2pa' ) ), self::TEST_TOOL, c2pa: 'embedded', error: 'partial_read' );
		$unread   = self::expect( 'error', array(), self::PHOTOSHOP, c2pa: 'embedded', readable: false, error: 'failed' );

		// A file that ends where its scan should start.
		$cut = static fn( string $segments ): string => "\xFF\xD8" . $segments;

		return array(
			'jpeg/extended-xmp-beside-false-iptc.jpg'    => array( 'An IPTC resource with a false size spoils only the IPTC container: the Extended XMP is still read, with a partial read.', F::jpeg( $extended, $bad_iptc ), $partial ),
			'jpeg/extended-xmp-cut-before-scan.jpg'      => array( 'A file cut before its scan, after the whole Extended XMP: it is read, with a partial read.', $cut( $halves ), $partial ),
			'jpeg/extended-xmp-before-false-segment.jpg' => array( 'A segment with a false length after the whole Extended XMP: it is read, with a partial read.', $cut( $extended . "\xFF\xE0\xFF\xF0abc" ), $partial ),
			'jpeg/extended-xmp-1023-segments.jpg'        => array( '1023 segments before the scan, the most the walk allows with the scan, the Extended XMP among the first: the file is read in full.', F::jpeg( $extended, str_repeat( F::segment( 0xE0, '' ), 1021 ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ) ) ),
			'jpeg/extended-xmp-too-many-segments.jpg'    => array( '1024 segments before the scan, one more than the walk allows with the scan, the Extended XMP among the first: it is read, with a partial read.', F::jpeg( $extended, str_repeat( F::segment( 0xE0, '' ), 1022 ) ), $partial ),
			'jpeg/extended-xmp-cut-in-last-chunk.jpg'    => array( 'A file cut inside the last chunk of the Extended XMP: the extension does not join up and is not read.', $cut( substr( $halves, 0, -10 ) ), self::expect( 'error', error: 'failed' ) ),
			'jpeg/iptc-cut-before-scan.jpg'              => array( 'A file cut before its scan, after a whole IPTC container: it is read, with a partial read.', $cut( F::jpeg_iptc( F::iim( 2, 65, 'Midjourney' ) ) ), self::with_tools( self::expect( 'review', array( self::generator( 'Midjourney', 'iptc' ) ), 'Midjourney', error: 'partial_read' ), 'Midjourney' ) ),
			'jpeg/c2pa-cut-before-scan.jpg'              => array( 'A file cut before its scan, after the whole C2PA store: it is read, with a partial read.', $cut( $store ), $embedded ),
			'jpeg/remote-reference-store-cut-before-scan.jpg' => array( 'A file cut before its scan, after a Remote manifest reference and a whole C2PA store: the embedded store is read and wins.', $cut( $remote . $store ), $embedded ),
			'jpeg/remote-reference-store-cut-short.jpg'  => array( 'A file cut after the first segment of a C2PA store: the partial store still wins over a Remote manifest reference.', $cut( $remote . $segments[0] ), $unread ),
			'jpeg/remote-reference-store-cut-in-first-segment.jpg' => array( 'A file cut inside the first segment of a C2PA store, after its description box: the partial store still wins over a Remote manifest reference.', $cut( $remote . substr( $segments[0], 0, -10 ) ), $unread ),
		);
	}

	/**
	 * C2PA manifest stores: every embedding, active manifest and ingredients (ADRs 0007, 0009).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function c2pa(): array {
		$store    = C::store_with( self::GENERATED );
		$embedded = static fn( string $status, array $signals, ?string $tool = self::TEST_TOOL, bool $readable = true ): array => self::expect( $status, $signals, $tool, c2pa: 'embedded', readable: $readable );
		$active   = $embedded( 'generated', array( self::dst( self::GENERATED, 'c2pa' ) ) );
		$parent   = C::manifest( 'urn:c2pa:parent', array( C::actions( self::GENERATED ) ) );
		$opened   = static fn( string ...$more ): array => array_merge( array( C::actions( null, 'c2pa.opened' ) ), $more );
		$capture  = C::manifest( 'urn:c2pa:capture', array( C::actions( self::CAPTURE ) ) );
		$middle   = C::manifest( 'urn:c2pa:middle', $opened( C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) );
		$loop     = C::manifest( 'urn:c2pa:loop', $opened( C::ingredient( 'parentOf', 'urn:c2pa:active' ) ) );
		$png      = static fn( string $s ): string => F::png( F::chunk( 'caBX', $s ) );
		$from     = self::dst( self::GENERATED, 'c2pa', 'parent_of' );
		$template = C::actions(
			null,
			'c2pa.edited',
			array(
				array(
					'action'            => '*',
					'digitalSourceType' => self::EDITED,
				),
			)
		);
		$editor   = array(
			'claim_generator_info' => array(
				'name'    => 'Photo Editor',
				'version' => '2.0',
			),
		);
		$disclose = C::assertion(
			'c2pa.ai-disclosure',
			array(
				'modelType'           => 'diffusion',
				'humanOversightLevel' => 'reviewed',
			)
		);
		$repeated = array_merge(
			array(
				C::assertion(
					'c2pa.actions.v2',
					array(
						'actions' => array_fill(
							0,
							C2paParser::MAX_SIGNALS + 1,
							array(
								'action'            => 'c2pa.created',
								'digitalSourceType' => self::GENERATED,
							)
						),
					)
				),
			),
			array_map( static fn( int $i ): string => C::assertion( 'c2pa.ai-disclosure__' . $i, array( 'modelType' => 'diffusion' ) ), range( 0, C2paParser::MAX_SIGNALS ) )
		);
		$bad_crc  = F::chunk( 'caBX', $store );
		$bad_crc  = substr( $bad_crc, 0, -1 ) . ( "\x00" === substr( $bad_crc, -1 ) ? "\x01" : "\x00" );
		$firefly  = array( 'claim_generator_info' => array( 'name' => 'Adobe Firefly' ) );
		$openai   = array( 'claim_generator_info' => array( 'name' => 'OpenAI Media Service API' ) );
		$other    = C::superbox( 'json', 'not c2pa', C::box( 'json', '{}' ) );
		$agents   = static fn( array $values, string $label = 'c2pa.actions.v2', array $more = array() ): string => C::assertion(
			$label,
			array(
				'actions' => array_map(
					static fn( mixed $agent ): array => array(
						'action'        => 'c2pa.created',
						'softwareAgent' => $agent,
					) + $more,
					$values
				),
			)
		);
		$binding  = static fn( mixed $alg, string $suffix = '' ): string => C::assertion(
			'c2pa.soft-binding' . $suffix,
			array(
				'alg'    => $alg,
				'blocks' => array(
					array(
						'scope' => array( 'region' => array( 'region' => array( array( 'type' => 'spatial' ) ) ) ),
						'value' => 'payload',
					),
				),
			)
		);
		$damaged  = C::superbox( 'cbor', 'c2pa.soft-binding__1', C::box( 'cbor', "\xBF\x61a\xFF" ) );
		$inserted = static fn( string $action ): string => C::actions( null, $action );
		$source   = array( 'digitalSourceType' => self::GENERATED );
		$gpt      = array(
			'name'    => 'gpt-image',
			'version' => '2.0',
		);
		$cbor     = static fn( string $actions ): string => C::store( C::manifest( 'urn:c2pa:a', array( C::superbox( 'cbor', 'c2pa.actions.v2', C::box( 'cbor', $actions ) ) ) ) );
		$chunks   = static fn( string ...$parts ): string => "\x7F" . implode( '', array_map( array( C::class, 'cbor' ), $parts ) ) . "\xFF";
		$forms    = "\xBF" . C::cbor( 'actions' ) . "\x9F\xBF" . C::cbor( 'action' ) . C::cbor( 'c2pa.created' ) . C::cbor( 'pad' ) . "\x5F\x42\x00\x00\x40\xFF"
			. $chunks( 'digital', 'SourceType' ) . $chunks( F::DST_URI, '', 'trainedAlgorithmic', 'Media' ) . "\xFF\xFF\xFF";
		$adobe    = array(
			'claim_generator_info' => array(
				new \ArrayObject(
					array(
						'name'    => 'Adobe Photoshop',
						'version' => '26.1.0',
					)
				),
			),
		);
		$capped   = array( 7, array( 'version' => '1.0' ), array( 'name' => 7 ), ...array_fill( 0, C2paParser::MAX_AGENT_ACTIONS - 4, 'x' ), 'DALL-E', 'Midjourney' );

		return array(
			'jpeg/c2pa-app11-segments.jpg'                => array( 'A store split over several APP11 segments; the signature is never verified.', F::jpeg( F::jpeg_xmp( F::xmp( null ) ), ...C::jpeg_segments( $store ) ), $active ),
			'jpeg/c2pa-camera-capture.jpg'                => array( 'A camera-signed manifest without AI: C2PA presence alone changes no status.', F::jpeg( ...C::jpeg_segments( C::store( C::manifest( 'urn:c2pa:cam', array( C::actions( self::CAPTURE ) ), array( 'claim_generator' => 'Camera Firmware 1.4' ) ) ), 60 ) ), $embedded( 'no_marker', array( self::dst( self::CAPTURE, 'c2pa' ) ), 'Camera Firmware 1.4' ) ),
			'jpeg/app11-other-jumbf.jpg'                  => array( 'APP11 segments of a JUMBF box that is not C2PA are ignored.', F::jpeg( ...C::jpeg_segments( $other, 200, 7 ) ), self::expect( 'no_marker' ) ),
			'png/c2pa-cabx.png'                           => array( 'A store in the PNG caBX chunk.', $png( $store ), $active ),
			'png/c2pa-cabx-bad-crc.png'                   => array( 'A caBX chunk with a bad CRC: present, unreadable, no error.', F::png( $bad_crc ), $embedded( 'no_marker', array(), null, false ) ),
			'png/c2pa-template-edited.png'                => array( 'Edited via an action template; the claim generator is the tool.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $template ), $editor ) ) ), $embedded( 'edited', array( self::dst( self::EDITED, 'c2pa' ) ), 'Photo Editor 2.0' ) ),
			'png/c2pa-known-claim-generator.png'          => array( 'A known claim generator alone gives review.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( null ) ), $firefly ) ) ), self::with_tools( $embedded( 'review', array( self::generator( 'Adobe Firefly', 'c2pa' ) ), 'Adobe Firefly' ), 'Adobe Firefly' ) ),
			'png/c2pa-claim-generator-map-key-0.png'      => array( 'A claim_generator_info that is a map with the text key "0" is not a list: the name inside it is not read.', $png( str_replace( "\x61z", "\x610", C::store( C::manifest( 'urn:c2pa:a', array( C::actions( null ) ), array( 'claim_generator_info' => array( 'z' => array( 'name' => 'ChatGPT' ) ) ) ) ) ) ), $embedded( 'no_marker', array(), null ) ),
			'png/c2pa-claim-generator-json-map-key-0.png' => array( 'The same map in a claim written in JSON: not a list either.', $png( C::store( C::superbox( 'c2ma', 'urn:c2pa:a', C::superbox( 'c2as', 'c2pa.assertions', C::actions( null ) ), C::superbox( 'c2cl', 'c2pa.claim.v2', C::box( 'json', '{"claim_generator_info":{"0":{"name":"ChatGPT"}}}' ) ) ) ) ), $embedded( 'no_marker', array(), null ) ),
			'png/c2pa-claim-generator-json-map-key-escaped.png' => array( 'The same map in a JSON claim, its key "0" written as an escape: not a list either.', $png( C::store( C::superbox( 'c2ma', 'urn:c2pa:a', C::superbox( 'c2as', 'c2pa.assertions', C::actions( null ) ), C::superbox( 'c2cl', 'c2pa.claim.v2', C::box( 'json', '{"claim_generator_info":{"\u0030":{"name":"ChatGPT"}}}' ) ) ) ) ), $embedded( 'no_marker', array(), null ) ),
			'png/c2pa-openai-claim-generator.png'         => array( 'The claim generator of ChatGPT images names OpenAI, not the product: review, and the AI tool OpenAI.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( null ) ), $openai ) ) ), self::with_tools( $embedded( 'review', array( self::generator( 'OpenAI Media Service API', 'c2pa' ) ), 'OpenAI Media Service API' ), 'OpenAI' ) ),
			'png/c2pa-software-agent-openai.png'          => array( 'A ChatGPT image: the softwareAgent object (v2) of c2pa.created is a software field beside the claim generator; both name OpenAI, one AI tool, and the Digital Source Type decides.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $agents( array( $gpt ), 'c2pa.actions.v2', $source ) ), $openai ) ) ), self::with_tools( $embedded( 'generated', array( self::dst( self::GENERATED, 'c2pa' ), self::generator( 'OpenAI Media Service API', 'c2pa' ), self::generator( 'gpt-image 2.0', 'c2pa' ) ), 'OpenAI Media Service API' ), 'OpenAI' ) ),
			'png/c2pa-software-agent-firefly-v1.png'      => array( 'A Firefly image with v1 actions: the softwareAgent is a string.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $agents( array( 'Adobe Firefly' ), 'c2pa.actions', $source ) ), array( 'claim_generator' => 'Adobe_Firefly' ) ) ) ), self::with_tools( $embedded( 'generated', array( self::dst( self::GENERATED, 'c2pa' ), self::generator( 'Adobe_Firefly', 'c2pa' ), self::generator( 'Adobe Firefly', 'c2pa' ) ), 'Adobe_Firefly' ), 'Adobe Firefly' ) ),
			'png/c2pa-software-agent-alone.png'           => array( 'A softwareAgent without a Digital Source Type gives review, never generated; it names the vendor and the product, and only the product is the AI tool.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $agents( array( 'Azure OpenAI DALL-E' ) ) ) ) ) ), self::with_tools( $embedded( 'review', array( self::generator( 'Azure OpenAI DALL-E', 'c2pa' ) ) ), 'DALL-E' ) ),
			'png/c2pa-software-agent-cut.png'             => array( 'A softwareAgent of 311 bytes: the Signal value is cut to 255.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $agents( array( 'Midjourney ' . str_repeat( 'x', 300 ) ) ) ) ) ) ), self::with_tools( $embedded( 'review', array( self::generator( 'Midjourney ' . str_repeat( 'x', 244 ), 'c2pa' ) ) ), 'Midjourney' ) ),
			'png/c2pa-software-agent-ignored.png'         => array( 'An editor as softwareAgent gives nothing, and the softwareAgent of an ingredient is not read.', $png( C::store( C::manifest( 'urn:c2pa:parent', array( $agents( array( 'Midjourney' ) ) ) ), C::manifest( 'urn:c2pa:active', array( $agents( array( self::PHOTOSHOP, array( 'name' => 'Adobe Lightroom' ) ) ), C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) ) ) ), $embedded( 'no_marker', array() ) ),
			'png/c2pa-software-agent-past-cap.png'        => array( 'A softwareAgent of the wrong type is skipped, and only the first 64 actions of the active manifest are read for one: the known generator in the 64th gives review, the one in the 65th gives nothing.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $agents( $capped ) ) ) ) ), self::with_tools( $embedded( 'review', array( self::generator( 'DALL-E', 'c2pa' ) ) ), 'DALL-E' ) ),
			'png/c2pa-indefinite-length-cbor.png'         => array( 'CBOR of indefinite length is read: an actions assertion that is such a map, and holds no action.', $png( $cbor( "\xBF\x61a\x01\xFF" ) ), $embedded( 'no_marker', array() ) ),
			'png/c2pa-indefinite-length-forms.png'        => array( 'Each form of CBOR of indefinite length: maps, a list, text strings as a key and as the Digital Source Type, whose chunks are joined, and a byte string with an empty chunk.', $png( $cbor( $forms ) ), $active ),
			'png/c2pa-indefinite-length-photoshop.png'    => array( 'Shaped like a Photoshop 26.1 file: the claim_generator_info of an intact claim is a list with one map of indefinite length.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( self::EDITED, 'c2pa.edited' ) ), $adobe ) ) ), $embedded( 'edited', array( self::dst( self::EDITED, 'c2pa' ) ), 'Adobe Photoshop 26.1.0' ) ),
			'png/c2pa-cbor-chunks-at-cap.png'             => array( 'Exactly 65,536 CBOR items, each chunk of a string of indefinite length counting as one.', $png( $cbor( self::padded_actions( "\x7F" . str_repeat( "\x60", 65526 ) . "\xFF" ) ) ), $active ),
			'png/c2pa-cbor-indefinite-at-cap.png'         => array( 'CBOR lists of indefinite length nested to the cap of 16 levels.', $png( $cbor( self::padded_actions( str_repeat( "\x9F", 15 ) . "\x00" . str_repeat( "\xFF", 15 ) ) ) ), $active ),
			'png/c2pa-json-items-at-cap.png'              => array( 'A claim whose JSON holds exactly 65,536 items: each "[", "{" and "," outside strings counts as one, in the bytes as they are in the file. It is read.', $png( self::json_claim_store( '0' ) ), $active ),
			'png/c2pa-ai-disclosure.png'                  => array( 'A c2pa.ai-disclosure assertion is kept for the details and decides nothing.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( self::CAPTURE ), $disclose ) ) ) ), $embedded( 'no_marker', array( self::dst( self::CAPTURE, 'c2pa' ), self::disclosure( 'modelType: diffusion; humanOversightLevel: reviewed' ) ) ) ),
			'png/c2pa-watermark-trustmark.png'            => array( 'A camera photo whose active manifest declares an invisible watermark (c2pa.watermarked.bound and the soft binding of Adobe TrustMark) and no AI: the watermark is information only, the status stays no_marker, and the fingerprint beside it is not a watermark.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( self::CAPTURE ), C::assertion( 'c2pa.actions.v2__1', array( 'actions' => array( array( 'action' => 'c2pa.watermarked.bound' ) ) ) ), $binding( 'com.adobe.icn.dense' ), $binding( 'com.adobe.trustmark.P', '__1' ) ) ) ) ), $embedded( 'no_marker', array( self::dst( self::CAPTURE, 'c2pa' ), self::watermark( 'com.adobe.trustmark.P' ) ) ) ),
			'png/c2pa-watermark-soft-binding-alone.png'   => array( 'A soft binding whose algorithm the C2PA list calls a watermark declares it without an action, as before C2PA 2.0.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( null ), $binding( 'com.adobe.trustmark.Q' ) ) ) ) ), $embedded( 'no_marker', array( self::watermark( 'com.adobe.trustmark.Q' ) ) ) ),
			'png/c2pa-watermark-unlisted-cut.png'         => array( 'c2pa.watermarked beside one soft binding whose algorithm is not in the C2PA list: its name is kept, cut to 100 bytes.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $inserted( 'c2pa.watermarked' ), $binding( 'com.example.' . str_repeat( 'x', 120 ) ) ) ) ) ), $embedded( 'no_marker', array( self::watermark( 'com.example.' . str_repeat( 'x', 88 ) ) ) ) ),
			'png/c2pa-watermark-ambiguous.png'            => array( 'c2pa.watermarked beside two soft bindings of unlisted algorithms, one of them free text: which one is the watermark cannot be told, so none is named.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $inserted( 'c2pa.watermarked' ), $binding( 'com.example.one' ), $binding( 'free text, not a name', '__1' ) ) ) ) ), $embedded( 'no_marker', array( self::watermark( '' ) ) ) ),
			'png/c2pa-watermark-damaged-beside.png'       => array( 'c2pa.watermarked.bound beside an unlisted algorithm and a damaged soft binding, which could be the one of the watermark: no name.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $inserted( 'c2pa.watermarked.bound' ), $binding( 'com.example.one' ), $damaged ) ) ) ), $embedded( 'no_marker', array( self::watermark( '' ) ) ) ),
			'png/c2pa-watermark-no-text-alg-beside.png'   => array( 'c2pa.watermarked.bound beside an unlisted algorithm and a soft binding whose alg is a number: no name.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $inserted( 'c2pa.watermarked.bound' ), $binding( 'com.example.one' ), $binding( 7, '__1' ) ) ) ) ), $embedded( 'no_marker', array( self::watermark( '' ) ) ) ),
			'png/c2pa-watermark-past-cap.png'             => array( 'c2pa.watermarked.bound beside an unlisted algorithm, 15 fingerprints and Adobe TrustMark as the 17th soft binding, which is not read: the unlisted algorithm is not named in its place.', $png( C::store( C::manifest( 'urn:c2pa:a', array_merge( array( $inserted( 'c2pa.watermarked.bound' ), $binding( 'com.example.one' ) ), array_map( static fn( int $i ): string => $binding( 'com.adobe.icn.dense', '__' . $i ), range( 1, C2paParser::MAX_SOFT_BINDINGS - 1 ) ), array( $binding( 'com.adobe.trustmark.P', '__' . C2paParser::MAX_SOFT_BINDINGS ) ) ) ) ) ), $embedded( 'no_marker', array( self::watermark( '' ) ) ) ),
			'png/c2pa-watermark-listed-named.png'         => array( 'A listed watermark algorithm is still named beside a damaged soft binding.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $inserted( 'c2pa.watermarked.bound' ), $binding( 'com.adobe.trustmark.P' ), $damaged ) ) ) ), $embedded( 'no_marker', array( self::watermark( 'com.adobe.trustmark.P' ) ) ) ),
			'png/c2pa-watermark-unbound.png'              => array( 'c2pa.watermarked.unbound names no algorithm; a damaged soft binding is skipped and is no error.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $inserted( 'c2pa.watermarked.unbound' ), C::superbox( 'cbor', 'c2pa.soft-binding', C::box( 'cbor', "\xBF\x61a\xFF" ) ) ) ) ) ), $embedded( 'no_marker', array( self::watermark( '' ) ) ) ),
			'png/c2pa-watermark-ignored.png'              => array( 'Without an action, a fingerprint, an unlisted algorithm and one of the wrong type declare no watermark; one declared in an ingredient is not read, and neither is the 17th soft binding.', $png( C::store( C::manifest( 'urn:c2pa:parent', array( $inserted( 'c2pa.watermarked.bound' ), $binding( 'com.adobe.trustmark.P' ) ) ), C::manifest( 'urn:c2pa:active', array_merge( array( C::actions( null ), C::ingredient( 'parentOf', 'urn:c2pa:parent' ), $binding( 'com.example.one' ), $binding( 7, '__1' ) ), array_map( static fn( int $i ): string => $binding( 'com.adobe.icn.dense', '__' . $i ), range( 2, C2paParser::MAX_SOFT_BINDINGS - 1 ) ), array( $binding( 'com.adobe.trustmark.P', '__' . C2paParser::MAX_SOFT_BINDINGS ) ) ) ) ) ), $embedded( 'no_marker', array() ) ),
			'png/c2pa-repeated-signals.png'               => array( 'A Signal repeated across the store is kept once per scope.', $png( C::store( C::manifest( 'urn:c2pa:a', $repeated ), C::manifest( 'urn:c2pa:b', $repeated ) ) ), $embedded( 'generated', array( self::dst( self::GENERATED, 'c2pa' ), self::dst( self::GENERATED, 'c2pa', 'ingredient' ), self::disclosure( 'modelType: diffusion' ), self::disclosure( 'modelType: diffusion', 'ingredient' ) ) ) ),
			'png/c2pa-ingredient-parent-of.png'           => array( 'An AI parentOf ingredient gives `generated`; its Signal keeps scope `parent_of`.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) ) ) ), $embedded( 'generated', array( $from ) ) ),
			'png/c2pa-ingredient-parent-of-parent-of.png' => array( 'A parentOf of a parentOf is followed.', $png( C::store( $parent, $middle, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', 'urn:c2pa:middle' ) ) ) ) ), $embedded( 'generated', array( $from ) ) ),
			'png/c2pa-update-manifest.png'                => array( 'An update manifest (c2um) is the active manifest.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ), array(), 'c2um' ) ) ), $embedded( 'generated', array( $from ) ) ),
			'png/c2pa-ingredient-component-of.png'        => array( 'An AI componentOf ingredient gives edited.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::actions( self::CAPTURE ), C::ingredient( 'componentOf', 'urn:c2pa:parent', null, 'c2pa.ingredient.v3__1' ) ) ) ) ), $embedded( 'edited', array( self::dst( self::CAPTURE, 'c2pa' ), self::dst( self::GENERATED, 'c2pa', 'component_of' ) ) ) ),
			'png/c2pa-ingredient-input-to.png'            => array( 'An inputTo ingredient: relationship cannot be told, review.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'inputTo', 'urn:c2pa:parent' ) ) ) ) ), $embedded( 'review', array( self::dst( self::GENERATED, 'c2pa', 'ingredient' ) ) ) ),
			'png/c2pa-orphan-manifest.png'                => array( 'A manifest no ingredient points to: review.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened() ) ) ), $embedded( 'review', array( self::dst( self::GENERATED, 'c2pa', 'ingredient' ) ) ) ),
			'png/c2pa-ingredient-own-dst.png'             => array( 'A v3 ingredient carrying its own Digital Source Type.', $png( C::store( C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', null, C::C2PA_DST . 'trainedAlgorithmicData' ) ) ) ) ), $embedded( 'generated', array( self::dst( C::C2PA_DST . 'trainedAlgorithmicData', 'c2pa', 'parent_of' ) ) ) ),
			'png/c2pa-ingredient-v1-json.png'             => array( 'A v1 JSON ingredient.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', $opened( C::superbox( 'json', 'c2pa.ingredient', C::box( 'json', '{"relationship":"parentOf","c2pa_manifest":{"url":"self#jumbf=c2pa/urn:c2pa:parent"}}' ) ) ) ) ) ), $embedded( 'generated', array( $from ) ) ),
			'png/c2pa-active-wins-over-ingredient.png'    => array( 'The active manifest wins over its ingredient.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::actions( self::EDITED ), C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) ) ) ), $embedded( 'edited', array( self::dst( self::EDITED, 'c2pa' ), $from ) ) ),
			'png/c2pa-reference-loop.png'                 => array( 'An ingredient reference loop ends.', $png( C::store( $capture, $loop, C::manifest( 'urn:c2pa:active', $opened( C::ingredient( 'parentOf', 'urn:c2pa:loop' ) ) ) ) ), $embedded( 'no_marker', array( self::dst( self::CAPTURE, 'c2pa', 'ingredient' ) ) ) ),
			'png/c2pa-compressed-ingredient.png'          => array( 'A Brotli-compressed ingredient makes the store unreadable; the active manifest still decides.', $png( C::store( C::compressed( 'urn:c2pa:z' ), C::manifest( 'urn:c2pa:active', array( C::actions( self::GENERATED ), C::ingredient( 'parentOf', 'urn:c2pa:z' ) ) ) ) ), $embedded( 'generated', array( self::dst( self::GENERATED, 'c2pa' ) ), self::TEST_TOOL, false ) ),
			'webp/c2pa-chunk.webp'                        => array( 'A store in the WebP C2PA chunk.', F::webp( F::riff_chunk( 'C2PA', $store ) ), $active ),
			'webp/c2pa-brotli-alone.webp'                 => array( 'A Brotli-compressed manifest: present, unreadable, changes nothing.', F::webp( F::riff_chunk( 'C2PA', C::store( C::compressed( 'urn:c2pa:z' ) ) ) ), $embedded( 'no_marker', array(), null, false ) ),
			'webp/c2pa-brotli-beside-xmp.webp'            => array( 'A Brotli-compressed manifest beside an XMP Digital Source Type.', F::webp( F::riff_chunk( 'XMP ', F::xmp( 'trainedAlgorithmicMedia' ) ), F::riff_chunk( 'C2PA', C::store( C::compressed( 'urn:c2pa:z' ) ) ) ), $embedded( 'generated', array( self::dst( self::GENERATED ) ), null, false ) ),
			'heic/c2pa-uuid-box.heic'                     => array( 'A store in the ISOBMFF C2PA uuid box.', F::heif( 'heic', array() ) . C::bmff_box( $store ), $active ),
			'avif/c2pa-update-box-wins.avif'              => array( 'An update uuid box wins over the original one.', F::heif( 'avif', array() ) . C::bmff_box( C::store_with( self::CAPTURE ), 'original' ) . C::bmff_box( $store, 'update' ), $active ),
		);
	}

	/**
	 * Damaged C2PA stores: present, unreadable, and error without another AI Signal (ADR 0009).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function c2pa_damage(): array {
		$store    = C::store_with( self::GENERATED );
		$segments = C::jpeg_segments( $store, 100 );
		$broken   = static fn( string $assertion ): string => F::png( F::chunk( 'caBX', C::store( C::manifest( 'urn:c2pa:a', array( C::superbox( 'cbor', 'c2pa.actions.v2', C::box( 'cbor', $assertion ) ) ) ) ) ) );
		$distinct = array_map(
			static fn( int $i ): array => array(
				'action'            => 'c2pa.created',
				'digitalSourceType' => 'x' . $i,
			),
			range( 0, C2paParser::MAX_SIGNALS )
		);
		$many     = C::store( C::manifest( 'urn:c2pa:a', array( C::assertion( 'c2pa.actions.v2', array( 'actions' => $distinct ) ) ) ) );
		$failed   = self::expect( 'error', c2pa: 'embedded', readable: false, error: 'failed' );
		$capture  = C::jpeg_segments( C::store_with( self::CAPTURE ), 100 );

		return array(
			'jpeg/c2pa-segment-missing.jpg'         => array( 'An APP11 segment of the store is missing.', F::jpeg( $segments[0], ...array_slice( $segments, 2 ) ), $failed ),
			'jpeg/c2pa-segment-repeated.jpg'        => array( 'An APP11 segment of the store is repeated.', F::jpeg( $segments[0], $segments[1], $segments[1], ...array_slice( $segments, 2 ) ), $failed ),
			'jpeg/c2pa-last-segment-cut.jpg'        => array( 'The last APP11 segment of the store is missing.', F::jpeg( ...array_slice( $segments, 0, -1 ) ), $failed ),
			'jpeg/c2pa-store-over-cap.jpg'          => array( 'A store declaring more bytes than the cap.', F::jpeg( C::jpeg_segments( pack( 'N', JumbfStore::MAX_STORE_LENGTH + 1 ) . substr( $store, 4 ) )[0] ), $failed ),
			'jpeg/c2pa-damaged-store-xmp-after.jpg' => array( 'A damaged store keeps the XMP read after it: partial read.', F::jpeg( $capture[0], F::jpeg_xmp( F::xmp( 'trainedAlgorithmicMedia' ) ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), c2pa: 'embedded', readable: false, error: 'partial_read' ) ),
			'png/c2pa-truncated-jumbf.png'          => array( 'A truncated JUMBF store.', F::png( F::chunk( 'caBX', substr( $store, 0, -30 ) ) ), $failed ),
			'png/c2pa-two-stores.png'               => array( 'Two manifest stores: none counts.', F::png( F::chunk( 'caBX', $store ), F::chunk( 'caBX', $store ) ), $failed ),
			'png/c2pa-cbor-nested-past-cap.png'     => array( 'CBOR nested past the depth cap.', $broken( str_repeat( "\x81", 40 ) . "\x00" ), $failed ),
			'png/c2pa-cbor-break-outside.png'       => array( 'A CBOR break code in a list of definite length.', $broken( "\x81\xFF" ), $failed ),
			'png/c2pa-cbor-break-missing.png'       => array( 'A CBOR map of indefinite length with no break code.', $broken( "\xBF\x61a\x01" ), $failed ),
			'png/c2pa-cbor-chunk-other-type.png'    => array( 'A byte string chunk in a CBOR text string of indefinite length.', $broken( "\x7F\x41a\xFF" ), $failed ),
			'png/c2pa-cbor-chunk-indefinite.png'    => array( 'A chunk that is itself of indefinite length in a CBOR text string of indefinite length.', $broken( "\x7F\x7F\x61a\xFF\xFF" ), $failed ),
			'png/c2pa-cbor-map-odd-items.png'       => array( 'A CBOR map of indefinite length whose last key has no value.', $broken( "\xBF\x61a\x01\x61b\xFF" ), $failed ),
			'png/c2pa-cbor-chunks-past-cap.png'     => array( 'One more CBOR item than the cap of 65,536, each chunk of a string of indefinite length counting as one.', $broken( self::padded_actions( "\x7F" . str_repeat( "\x60", 65527 ) . "\xFF" ) ), $failed ),
			'png/c2pa-cbor-indefinite-past-cap.png' => array( 'CBOR lists of indefinite length nested one level past the cap of 16.', $broken( self::padded_actions( str_repeat( "\x9F", 16 ) . "\x00" . str_repeat( "\xFF", 16 ) ) ), $failed ),
			'png/c2pa-cbor-array-past-data.png'     => array( 'A CBOR array longer than its data.', $broken( "\x9B\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xFF" ), $failed ),
			'png/c2pa-json-items-past-cap.png'      => array( 'The same JSON claim with one more item, an empty list in place of a number: the store is damage, and the XMP after it is read.', F::png( F::chunk( 'caBX', self::json_claim_store( '[]' ) ), F::itxt( 'XML:com.adobe.xmp', F::xmp( 'trainedAlgorithmicMedia' ), false ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), c2pa: 'embedded', readable: false, error: 'partial_read' ) ),
			'png/c2pa-json-actions-past-cap.png'    => array( 'An actions assertion declaring AI whose JSON holds 65,537 items: the cap is on every JSON box, not only on the claim.', F::png( F::chunk( 'caBX', C::store( C::manifest( 'urn:c2pa:a', array( C::superbox( 'json', 'c2pa.actions', C::box( 'json', self::padded_json( '"actions":[{"action":"c2pa.created","digitalSourceType":"' . self::GENERATED . '"}]', '[]' ) ) ) ) ) ) ) ), $failed ),
			'png/c2pa-signals-over-cap.png'         => array( 'More distinct Signals than the cap.', F::png( F::chunk( 'caBX', $many ) ), $failed ),
			'webp/c2pa-box-past-parent.webp'        => array( 'A JUMBF box length past its parent.', F::webp( F::riff_chunk( 'C2PA', substr( $store, 0, 8 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $store, 12 ) ) ), $failed ),
		);
	}

	/**
	 * The CBOR of an actions assertion declaring AI, 10 items with $pad, which
	 * comes last and is one level deep.
	 *
	 * @param string $pad CBOR item.
	 */
	private static function padded_actions( string $pad ): string {
		$action = array(
			'action'            => 'c2pa.created',
			'digitalSourceType' => self::GENERATED,
		);

		return C::head( 5, 2 ) . C::cbor( 'actions' ) . C::cbor( array( $action ) ) . C::cbor( 'pad' ) . $pad;
	}

	/**
	 * A store that declares AI, with a claim in JSON of 65,536 items when $last
	 * is a number. The brackets, commas and escaped quotes in its string do not
	 * count, and its map with the key "0" is one a reader may have to mark.
	 *
	 * @param string $last Last JSON value of the padding.
	 */
	private static function json_claim_store( string $last ): string {
		$claim = self::padded_json( '"claim_generator":"' . self::TEST_TOOL . '","note":"[{,\\"[{,\\\\","map":{"0":0}', $last );

		return C::store( C::superbox( 'c2ma', 'urn:c2pa:a', C::superbox( 'c2as', 'c2pa.assertions', C::actions( self::GENERATED ) ), C::superbox( 'c2cl', 'c2pa.claim.v2', C::box( 'json', $claim ) ) ) );
	}

	/**
	 * A JSON object with $members, which must hold 3 items, then a list of
	 * 32,765 empty lists and $last: 65,536 items when $last is a number. They
	 * are the object, the comma before the list, the list, and for each empty
	 * list its bracket and the comma after it.
	 *
	 * @param string $members Members of the object.
	 * @param string $last    Last JSON value of the list.
	 */
	private static function padded_json( string $members, string $last ): string {
		return '{' . $members . ',"pad":[' . str_repeat( '[],', 32765 ) . $last . ']}';
	}

	/**
	 * Remote manifest references (ADR 0010).
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function remote_references(): array {
		$xmp     = self::provenance_xmp( self::REMOTE );
		$remote  = self::expect( 'no_marker', array(), self::PHOTOSHOP, c2pa: 'remote_reference', uri: self::REMOTE );
		$ignored = self::expect( 'no_marker', array(), self::PHOTOSHOP );
		$beside  = static fn( string $store ): string => F::png( F::itxt( 'XML:com.adobe.xmp', $xmp, false ), F::chunk( 'caBX', $store ) );
		$store   = C::store_with( self::GENERATED );

		return array(
			'jpeg/remote-reference.jpg'             => array( 'A Remote manifest reference is kept as information and changes no status.', F::jpeg( F::jpeg_xmp( $xmp ) ), $remote ),
			'jpeg/remote-reference-first-valid.jpg' => array( 'The first valid of several references is kept.', F::jpeg( F::jpeg_xmp( self::provenance_xmp( 'http://example.com/1', self::REMOTE, 'https://other.example.com/manifests/2' ) ) ), $remote ),
			'jpeg/provenance-free-text.jpg'         => array( 'A dcterms:provenance that is free text is no reference.', F::jpeg( F::jpeg_xmp( self::provenance_xmp( 'Made by our studio' ) ) ), $ignored ),
			'jpeg/provenance-http.jpg'              => array( 'An http dcterms:provenance is no reference.', F::jpeg( F::jpeg_xmp( self::provenance_xmp( 'http://cai-manifests.example.com/manifests/urn-c2pa-1' ) ) ), $ignored ),
			'jpeg/provenance-too-long.jpg'          => array( 'An https dcterms:provenance of 256 bytes is no reference.', F::jpeg( F::jpeg_xmp( self::provenance_xmp( 'https://example.com/' . str_repeat( 'a', 236 ) ) ) ), $ignored ),
			'png/remote-reference.png'              => array( 'A Remote manifest reference in iTXt XMP.', F::png( F::itxt( 'XML:com.adobe.xmp', $xmp, false ) ), $remote ),
			'png/remote-reference-beside-store.png' => array( 'An embedded store wins over a Remote manifest reference.', $beside( $store ), self::expect( 'generated', array( self::dst( self::GENERATED, 'c2pa' ) ), self::TEST_TOOL, c2pa: 'embedded' ) ),
			'png/remote-reference-beside-damaged-store.png' => array( 'A damaged embedded store still wins over a Remote manifest reference.', $beside( substr( $store, 0, -30 ) ), self::expect( 'error', array(), self::PHOTOSHOP, c2pa: 'embedded', readable: false, error: 'failed' ) ),
			'png/remote-reference-beside-compressed-store.png' => array( 'A compressed embedded store still wins over a Remote manifest reference.', $beside( C::store( C::compressed( 'urn:c2pa:z' ) ) ), self::expect( 'no_marker', array(), self::PHOTOSHOP, c2pa: 'embedded', readable: false ) ),
			'webp/remote-reference.webp'            => array( 'A Remote manifest reference in the WebP XMP chunk.', F::webp( F::riff_chunk( 'XMP ', $xmp ) ), $remote ),
		);
	}

	/**
	 * A Signature state assumed as input, as a Signature verifier would set
	 * it (ADR 0007, ADR 0015). The rules are the same, so the Rules version
	 * stays.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function signatures(): array {
		$png      = static fn( string $s ): string => F::png( F::chunk( 'caBX', $s ) );
		$parent   = C::manifest( 'urn:c2pa:parent', array( C::actions( self::GENERATED ) ) );
		$from     = self::dst( self::GENERATED, 'c2pa', 'parent_of' );
		$camera   = C::store( C::manifest( 'urn:c2pa:cam', array( C::actions( self::CAPTURE ) ), array( 'claim_generator' => 'Camera Firmware 1.4' ) ) );
		$verified = static fn( array $expected, string $state, bool $ingredient_failure = false ): array => array_merge(
			array(
				'assume' => array(
					'signature_state'    => $state,
					'ingredient_failure' => $ingredient_failure,
				),
			),
			$expected,
			array(
				'signature_state'    => $state,
				'ingredient_failure' => $ingredient_failure,
			)
		);
		$embedded = static fn( string $status, array $signals, ?string $tool = self::TEST_TOOL ): array => self::expect( $status, $signals, $tool, c2pa: 'embedded' );

		return array(
			'png/signature-untrusted.png'                 => array( 'A valid signature from an issuer that could not be verified: C2PA still wins.', $png( C::store_with( self::GENERATED ) ), $verified( $embedded( 'generated', array( self::dst( self::GENERATED, 'c2pa' ) ) ), 'untrusted' ) ),
			'png/signature-invalid.png'                   => array( 'An invalid signature: C2PA Signals are kept but decide nothing, so review.', $png( C::store_with( self::GENERATED ) ), $verified( $embedded( 'review', array( self::dst( self::GENERATED, 'c2pa' ) ) ), 'invalid' ) ),
			'png/signature-invalid-xmp-edited.png'        => array( 'An invalid signature beside an XMP Digital Source Type: the source outside C2PA stands.', F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp( 'compositeWithTrainedAlgorithmicMedia' ), false ), F::chunk( 'caBX', C::store_with( self::GENERATED ) ) ), $verified( $embedded( 'edited', array( self::dst( self::GENERATED, 'c2pa' ), self::dst( self::EDITED ) ) ), 'invalid' ) ),
			'jpeg/signature-invalid-camera-capture.jpg'   => array( 'An invalid signature on a camera manifest without AI: review, never no_marker.', F::jpeg( ...C::jpeg_segments( $camera, 60 ) ), $verified( $embedded( 'review', array( self::dst( self::CAPTURE, 'c2pa' ) ), 'Camera Firmware 1.4' ), 'invalid' ) ),
			'png/signature-ingredient-failure.png'        => array( 'An ingredient failure with a valid active manifest: the parentOf ingredient gives review at most.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::actions( null, 'c2pa.opened' ), C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) ) ) ), $verified( $embedded( 'review', array( $from ) ), 'valid', true ) ),
			'png/signature-ingredient-failure-active.png' => array( 'An ingredient failure leaves the active manifest\'s own Signal deciding.', $png( C::store( $parent, C::manifest( 'urn:c2pa:active', array( C::actions( self::EDITED ), C::ingredient( 'parentOf', 'urn:c2pa:parent' ) ) ) ) ), $verified( $embedded( 'edited', array( self::dst( self::EDITED, 'c2pa' ), $from ) ), 'untrusted', true ) ),
		);
	}

	/**
	 * An expected Detection result, in the corpus JSON format (see tests/corpus/README.md).
	 *
	 * @param string                            $status   Detected status.
	 * @param array<int, array<string, string>> $signals Signals, in any order.
	 * @param string|null                       $tool     Tool.
	 * @param string|null                       $date     Creation date, ISO 8601.
	 * @param string                            $c2pa     C2PA presence.
	 * @param bool                              $readable Whether an embedded store was readable.
	 * @param string|null                       $uri      Remote manifest reference.
	 * @param string|null                       $error    Error kind: failed, partial_read or null.
	 * @return array<string, mixed>
	 */
	private static function expect( string $status, array $signals = array(), ?string $tool = null, ?string $date = null, string $c2pa = 'none', bool $readable = true, ?string $uri = null, ?string $error = null ): array {
		return array(
			'status'             => $status,
			'signals'            => $signals,
			'tool'               => $tool,
			'creation_date'      => $date,
			'c2pa'               => array(
				'presence'            => $c2pa,
				'readable'            => $readable,
				'remote_manifest_uri' => $uri,
			),
			'signature_state'    => 'none' === $c2pa ? 'unsigned' : 'not_verified',
			'ingredient_failure' => false,
			'error'              => $error,
		);
	}

	/**
	 * XMP properties in PNG text chunks of their own, as ImageMagick writes them.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function png_properties(): array {
		$file    = static fn( string $base64 ): string => (string) base64_decode( $base64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Real files kept as text.
		$dst     = 'Iptc4xmpExt:DigitalSourceType';
		$bad_crc = substr( F::text( $dst, self::GENERATED ), 0, -4 ) . 'XXXX';
		$unknown = F::DST_URI . 'unknownCode';
		$skipped = static fn( string ...$fields ): array => array(
			'skipped_text' => array_map(
				static fn( string $field ): array => array(
					'container' => 'png_property',
					'field'     => $field,
				),
				array_values( $fields )
			),
		);
		$field   = static fn( string $name, bool $claims = true ): array => self::iptc_ai( $name, $claims, 'png_property' );
		$mention = static fn( string $value, string $name ): array => self::mention( $value, $name, 'png_property' );

		$fields = array(
			$field( 'AISystemUsed' ),
			$field( 'AIPromptInformation' ),
			$field( 'AISystemVersionUsed', false ),
			$field( 'AIPromptWriterName', false ),
			self::generator( 'Midjourney v6', 'png_property' ),
			$mention( 'AI generated', 'Headline' ),
			$mention( 'ComfyUI', 'Instructions' ),
			$mention( 'DALL·E', 'Credit' ),
		);

		return array(
			'png/property-source-type.png'     => array( 'A PNG ImageMagick wrote without the XMP profile: the Digital Source Type is left in a tEXt property chunk alone, and gives generated.', $file( self::MAGICK_PROPERTY_DST ), self::expect( 'generated', array( self::property_dst( self::GENERATED ) ) ) ),
			'png/property-fields.png'          => array( 'A PNG ImageMagick wrote without the XMP profile, with a chunk for each other property read, the credit in iTXt: each follows the rule of its XMP property, and the prompt, the names and the text around a mention are not kept.', $file( self::MAGICK_PROPERTIES ), self::with_tools( self::expect( 'review', $fields, self::TEST_TOOL ), 'Midjourney', 'ChatGPT', 'ComfyUI', 'DALL-E' ) ),
			'png/property-software-latin1.png' => array( 'An exif:Software property chunk in zTXt that is not UTF-8 is read as Latin-1, as PNG Software: the known generator gives review.', F::png( F::ztxt( 'exif:Software', "DALL\xB7E" ) ), self::with_tools( self::expect( 'review', array( self::generator( 'DALL·E', 'png_property' ) ), 'DALL·E' ), 'DALL-E' ) ),
			'png/property-damaged.png'         => array( 'A property chunk with a bad CRC, one whose zlib stream is truncated and one whose data is not zlib are skipped and noted: no error.', F::png( $bad_crc, F::chunk( 'zTXt', "xmp:CreatorTool\x00\x00" . substr( (string) gzcompress( 'Midjourney' ), 0, -6 ) ), F::chunk( 'iTXt', "photoshop:Credit\x00\x01\x00\x00\x00not zlib" ) ), self::expect( 'no_marker' ) + $skipped( 'DigitalSourceType', 'CreatorTool', 'Credit' ) ),
			'png/property-other-names.png'     => array( 'Property keywords are matched exactly: another letter case, no prefix, another prefix and a property that is not listed are ignored.', F::png( F::text( 'iptc4xmpExt:DigitalSourceType', self::GENERATED ), F::text( 'Iptc4xmpExt:digitalSourceType', self::GENERATED ), F::text( 'DigitalSourceType', self::GENERATED ), F::text( 'xap:CreatorTool', 'Midjourney' ), F::text( 'dc:description', 'AI generated' ) ), self::expect( 'no_marker' ) ),
			'png/property-no-value.png'        => array( 'Blank property chunks declare nothing; a Digital Source Type of no known code is kept for the details, as in XMP, and is no Marker.', F::png( F::text( $dst, ' ' ), F::text( 'Iptc4xmpExt:AISystemUsed', " \n" ), F::text( 'tiff:Software', ' ' ), F::text( $dst, $unknown ) ), self::expect( 'no_marker', array( self::property_dst( $unknown ) ) ) ),
			'png/property-text-cap.png'        => array( 'Property chunks are read up to 64 KiB: a mention ending on byte 65536 counts, one ending a byte later is not read, and it is no error.', F::png( F::ztxt( 'photoshop:Headline', str_repeat( ' ', 65536 - 10 ) . 'Midjourney' ), F::ztxt( 'photoshop:Credit', str_repeat( ' ', 65537 - 10 ) . 'Midjourney' ) ), self::with_tools( self::expect( 'review', array( $mention( 'Midjourney', 'Headline' ) ) ), 'Midjourney' ) ),
			'png/property-text-budget.png'     => array(
				'32 property chunks of 64 KiB use up the 2 MiB of text searched in one file: the credit in the XMP after them is skipped and noted.',
				F::png( str_repeat( F::ztxt( 'photoshop:Credit', str_repeat( 'a', 65536 ) ), 32 ), F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( 'xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/" photoshop:Credit="Midjourney"', '' ), false ) ),
				self::expect( 'no_marker' ) + array(
					'skipped_text' => array(
						array(
							'container' => 'xmp',
							'field'     => 'Credit',
						),
					),
				),
			),
			'png/property-repeated.png'        => array( 'A Digital Source Type repeated in property chunks gives one Signal, so it cannot push others out of the technical details.', F::png( F::text( $dst, self::CAPTURE ), F::text( $dst, self::CAPTURE ), F::text( 'parameters', 'x' ) ), self::expect( 'generated', array( self::property_dst( self::CAPTURE ), self::parameters( 'parameters' ) ) ) ),
			'png/property-count-cap.png'       => array( 'Property chunks count towards the 32 PNG text chunks read in a file, blank ones and free text included: the 32nd is read, the 33rd is skipped and noted.', F::png( str_repeat( F::text( 'Title', ' ' ), 15 ), str_repeat( F::text( 'photoshop:Credit', ' ' ), 16 ), F::text( 'xmp:CreatorTool', 'Midjourney' ), F::text( $dst, self::GENERATED ) ), self::with_tools( self::expect( 'review', array( self::generator( 'Midjourney', 'png_property' ) ), 'Midjourney' ), 'Midjourney' ) + $skipped( 'DigitalSourceType' ) ),
		);
	}

	/**
	 * IPTC 2025.1 AI fields in XMP: only which fields are filled in is kept,
	 * never their text.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function iptc_ai_fields(): array {
		$ns     = 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"';
		$field  = static fn( string $name, string $text ): string => '<Iptc4xmpExt:' . $name . '>' . $text . '</Iptc4xmpExt:' . $name . '>';
		$system = $field( 'AISystemUsed', 'IPTC AI Generator251' );
		$prompt = $field( 'AIPromptInformation', 'a secret prompt, a cat on a sofa' );
		$writer = $field( 'AIPromptWriterName', 'Jane Writer' );
		$xmp    = static fn( string $content ): string => F::jpeg( F::jpeg_xmp( F::xmp_packet( $ns, $content ) ) );

		return array(
			'jpeg/iptc-ai-system.jpg'                  => array( 'IPTC AI System Used filled in, as the IPTC 2025.1 reference image writes it, gives review; the system\'s name is not kept.', $xmp( $system ), self::expect( 'review', array( self::iptc_ai( 'AISystemUsed' ) ) ) ),
			'jpeg/iptc-ai-system-tool.jpg'             => array( 'IPTC AI System Used is matched against the known generators, names that are ordinary words included; only the names matched are kept as AI tools, never the text.', $xmp( $field( 'AISystemUsed', 'ChatGPT DALL·E, then Gemini, for a secret client' ) ), self::with_tools( self::expect( 'review', array( self::iptc_ai( 'AISystemUsed' ) ) ), 'ChatGPT', 'DALL-E', 'Google Gemini' ) ),
			'jpeg/iptc-ai-prompt.jpg'                  => array( 'IPTC AI Prompt Information in an rdf:Alt gives review; only its presence is kept, never the prompt.', $xmp( '<Iptc4xmpExt:AIPromptInformation><rdf:Alt><rdf:li xml:lang="x-default">a secret prompt, a cat on a sofa</rdf:li></rdf:Alt></Iptc4xmpExt:AIPromptInformation>' ), self::expect( 'review', array( self::iptc_ai( 'AIPromptInformation' ) ) ) ),
			'jpeg/iptc-ai-prompt-writer.jpg'           => array( 'IPTC AI Prompt Writer Name alone is information only: no Marker, and the name is not kept.', $xmp( $writer ), self::expect( 'no_marker', array( self::iptc_ai( 'AIPromptWriterName', false ) ) ) ),
			'jpeg/iptc-ai-system-version.jpg'          => array( 'IPTC AI System Version Used alone, as an attribute, is information only: it names a version, not a system.', F::jpeg( F::jpeg_xmp( F::xmp_packet( $ns . ' Iptc4xmpExt:AISystemVersionUsed="2.1"', '' ) ) ), self::expect( 'no_marker', array( self::iptc_ai( 'AISystemVersionUsed', false ) ) ) ),
			'jpeg/iptc-ai-blank-or-misspelt.jpg'       => array( 'A blank AISystemUsed, and AIPromptInformation spelt with a lower-case "ai", are not IPTC AI fields filled in.', $xmp( $field( 'AISystemUsed', '  ' ) . $field( 'aIPromptInformation', 'a secret prompt' ) ), self::expect( 'no_marker' ) ),
			'jpeg/iptc-ai-system-beside-capture.jpg'   => array( 'digitalCapture beside a filled-in AI System Used gives review: only Signals that indicate AI compete.', $xmp( $field( 'DigitalSourceType', self::CAPTURE ) . $system ), self::expect( 'review', array( self::dst( self::CAPTURE ), self::iptc_ai( 'AISystemUsed' ) ) ) ),
			'jpeg/iptc-ai-fields-beside-generated.jpg' => array( 'An AI Digital Source Type still decides beside every IPTC AI field.', $xmp( $field( 'DigitalSourceType', self::GENERATED ) . $system . $field( 'AISystemVersionUsed', '2.1' ) . $prompt . $writer ), self::expect( 'generated', array( self::dst( self::GENERATED ), self::iptc_ai( 'AISystemUsed' ), self::iptc_ai( 'AIPromptInformation' ), self::iptc_ai( 'AISystemVersionUsed', false ), self::iptc_ai( 'AIPromptWriterName', false ) ) ) ),
			'png/iptc-ai-system-beside-parameters.png' => array( 'Generation parameters outrank a filled-in AI System Used.', F::png( F::text( 'parameters', 'x' ), F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( $ns, $system ), false ) ), self::expect( 'generated', array( self::iptc_ai( 'AISystemUsed' ), self::parameters( 'parameters' ) ) ) ),
		);
	}

	/**
	 * AIGC labels (GB 45438-2025, research §1) in each container, with the
	 * certain, uncertain and unreadable outcomes: only what the label says is
	 * kept. The shapes of its JSON are left to AigcParserTest.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function aigc_labels(): array {
		$ns      = 'xmlns:TC260="http://www.tc260.org.cn/ns/AIGC/1.0/"';
		$label   = static fn( string $value, string $reserved = '' ): string => '{"Label":"' . $value . '","ContentProducer":"001191350100M000100Y4300000","ProduceID":"secret-id-1","ReservedCode1":"' . $reserved . '","ContentPropagator":"","PropagateID":"","ReservedCode2":""}';
		$wrapped = static fn( string $value ): string => '{"AIGC":' . $label( $value ) . '}';
		$xmp     = static fn( string $json ): string => F::xmp_packet( $ns, '<TC260:AIGC>' . htmlspecialchars( $json, ENT_NOQUOTES | ENT_XML1 ) . '</TC260:AIGC>' );
		$comment = static fn( string $json ): string => F::tiff_entries( array(), array( 0x9286 => array( 7, "ASCII\x00\x00\x00" . $json ) ) );
		$says    = static fn( string $says, string $container ): array => self::expect( 'generated' === $says ? 'generated' : 'review', array( self::aigc( $says, $container ) ) );
		$long    = str_repeat( 'a', 70 * 1024 );

		return array(
			'jpeg/aigc-xmp-generated.jpg'              => array( 'An AIGC label in XMP whose Label is 1 states generated content: generated, medium confidence; its codes are not kept.', F::jpeg( F::jpeg_xmp( $xmp( $label( '1' ) ) ) ), $says( 'generated', 'xmp' ) ),
			'jpeg/aigc-xmp-attribute-number.jpg'       => array( 'The AIGC property written as an attribute, with Label as a number.', F::jpeg( F::jpeg_xmp( F::xmp_packet( $ns . " TC260:AIGC='{\"Label\":1}'", '' ) ) ), $says( 'generated', 'xmp' ) ),
			'jpeg/aigc-xmp-other-value.jpg'            => array( 'A Label other than 1 is uncertain: review.', F::jpeg( F::jpeg_xmp( $xmp( $label( '2' ) ) ) ), $says( 'uncertain', 'xmp' ) ),
			'jpeg/aigc-xmp-unreadable.jpg'             => array( 'An AIGC property that is not JSON is an unreadable label: review, no error.', F::jpeg( F::jpeg_xmp( $xmp( '{"Label":"1"' ) ) ), $says( 'uncertain', 'xmp' ) ),
			'jpeg/aigc-xmp-blank.jpg'                  => array( 'A blank AIGC property is no label.', F::jpeg( F::jpeg_xmp( $xmp( ' ' ) ) ), self::expect( 'no_marker' ) ),
			'jpeg/aigc-beside-digital-source.jpg'      => array( 'A Digital Source Type in XMP outranks a certain AIGC label; both Signals are kept.', F::jpeg( F::jpeg_xmp( F::xmp( 'compositeWithTrainedAlgorithmicMedia' ) ), F::jpeg_exif( $comment( $wrapped( '1' ) ) ) ), self::expect( 'edited', array( self::dst( self::EDITED ), self::aigc( 'generated', 'exif' ) ) ) ),
			'jpeg/aigc-usercomment.jpg'                => array( 'The label in EXIF UserComment, wrapped under the key AIGC.', F::jpeg( F::jpeg_exif( $comment( $wrapped( '1' ) ) ) ), $says( 'generated', 'exif' ) ),
			'jpeg/aigc-usercomment-unwrapped.jpg'      => array( 'A UserComment holding JSON without the key AIGC is a general field, not a label.', F::jpeg( F::jpeg_exif( $comment( '{"Label":"1"}' ) ) ), self::expect( 'no_marker' ) ),
			'webp/aigc-usercomment-utf16.webp'         => array( 'The label in a UNICODE UserComment of a WebP, with another Label value.', F::webp( F::riff_chunk( 'EXIF', F::tiff_entries( array(), array( 0x9286 => array( 7, "UNICODE\x00" . (string) mb_convert_encoding( $wrapped( '3' ), 'UTF-16BE', 'UTF-8' ) ) ) ) ) ), $says( 'uncertain', 'exif' ) ),
			'webp/aigc-xmp.webp'                       => array( 'The label in the WebP "XMP " chunk.', F::webp( F::riff_chunk( 'XMP ', $xmp( $label( '1' ) ) ) ), $says( 'generated', 'xmp' ) ),
			'heic/aigc-xmp-and-usercomment.heic'       => array( 'The label in the XMP and Exif items of a HEIC: one Signal per container.', F::heif( 'heic', array( self::item( 'mime', $xmp( $label( '1' ) ) ), self::item( 'Exif', F::heif_exif( $comment( $wrapped( '1' ) ) ) ) ) ), self::expect( 'generated', array( self::aigc( 'generated', 'xmp' ), self::aigc( 'generated', 'exif' ) ) ) ),
			'png/aigc-xmp.png'                         => array( 'The label in the XMP of a PNG.', F::png( F::itxt( 'XML:com.adobe.xmp', $xmp( $label( '1' ) ), false ) ), $says( 'generated', 'xmp' ) ),
			'png/aigc-xmp-past-cap.png'                => array( 'A label longer than 64 KiB, in compressed XMP, is read up to the cap, where its Label is found.', F::png( F::itxt( 'XML:com.adobe.xmp', $xmp( $label( '1', $long ) ), true ) ), $says( 'generated', 'xmp' ) ),
			'png/aigc-text.png'                        => array( 'The label in a tEXt chunk with the keyword AIGC.', F::png( F::text( 'AIGC', $wrapped( '1' ) ) ), $says( 'generated', 'png_text' ) ),
			'png/aigc-text-past-cap.png'               => array( 'An AIGC chunk longer than 64 KiB whose Label comes after the cap is uncertain, and no error.', F::png( F::ztxt( 'AIGC', '{"AIGC":{"ReservedCode1":"' . $long . '","Label":"1"}}' ) ), $says( 'uncertain', 'png_text' ) ),
			'png/aigc-text-damaged.png'                => array( 'An AIGC chunk with a bad CRC is an unreadable label: review, no error.', F::png( substr( F::text( 'AIGC', $wrapped( '1' ) ), 0, -4 ) . 'XXXX' ), $says( 'uncertain', 'png_text' ) ),
			'png/aigc-itxt.png'                        => array( 'The label in an iTXt chunk, as writers do for text outside Latin-1.', F::png( F::itxt( 'AIGC', '{"AIGC":{"Label":"1","ContentProducer":"示例"}}', false ) ), $says( 'generated', 'png_text' ) ),
			'png/aigc-ztxt-truncated.png'              => array( 'An AIGC zTXt chunk whose zlib stream stops before its end is an unreadable label: review, no error.', F::png( F::chunk( 'zTXt', "AIGC\x00\x00" . substr( (string) gzcompress( $wrapped( '1' ) ), 0, -6 ) ) ), $says( 'uncertain', 'png_text' ) ),
			'png/aigc-itxt-corrupt.png'                => array( 'An AIGC iTXt chunk flagged as compressed whose data is not zlib is an unreadable label: review, no error.', F::png( F::chunk( 'iTXt', "AIGC\x00\x01\x00\x00\x00" . $wrapped( '1' ) ) ), $says( 'uncertain', 'png_text' ) ),
			'png/aigc-uncertain-beside-parameters.png' => array( 'An uncertain AIGC label cannot hide generation parameters.', F::png( F::text( 'AIGC', $wrapped( '' ) ), F::text( 'parameters', 'x' ) ), self::expect( 'generated', array( self::aigc( 'uncertain', 'png_text' ), self::parameters( 'parameters' ) ) ) ),
		);
	}

	/**
	 * AI mentions in free text (ADR 0016): the field and the name or phrase
	 * matched are kept, never the text around it. Which words match is left
	 * to the unit tests; here, one case per container and per way of failing.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function ai_mentions(): array {
		$review  = static fn( array ...$signals ): array => self::expect( 'review', array_values( $signals ) );
		$dc      = 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"';
		$alt     = '<dc:description><rdf:Alt><rdf:li xml:lang="x-default">A harbour at dawn</rdf:li><rdf:li xml:lang="it">Un porto, immagine generata con IA per un cliente segreto</rdf:li></rdf:Alt></dc:description>';
		$iim     = F::iim( 2, 5, 'Harbour' ) . F::iim( 2, 40, 'Label as AI-generated' ) . F::iim( 2, 110, 'Studio / Midjourney' ) . F::iim( 2, 120, "Creata dall\x92alba, generata dall\x92IA" );
		$utf16   = static fn( string $text ): string => (string) mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' );
		$tiff    = F::tiff_entries(
			array(
				0x010E => array( 2, "A harbour, made with DALL-E for a secret client\x00" ),
				0x010D => array( 129, "Città, Stable Diffusion\x00" ),
				0x9C9B => array( 1, $utf16( "Porto · DALL·E\x00" ) ),
			),
			array( 0x9286 => array( 7, "UNICODE\x00" . (string) mb_convert_encoding( 'Generated by AI', 'UTF-16BE', 'UTF-8' ) ) )
		);
		$a1111   = F::tiff_entries( array( 0x9C9B => array( 1, $utf16( 'Midjourney' ) ) ), array( 0x9286 => array( 7, "ASCII\x00\x00\x00a secret prompt\nSteps: 20, Seed: 1" ) ) );
		$caption = F::jpeg( F::jpeg_xmp( F::xmp_packet( $dc, '<dc:description>Una imagen del puerto. Gemini, Runway, Leonardo.</dc:description><dc:title>Not AI generated</dc:title>' ) ), F::segment( 0xFE, 'Immagine non generata con IA' ) );
		$skipped = static fn( array $expected, string $container, string ...$fields ): array => array_merge(
			$expected,
			array(
				'skipped_text' => array_map(
					static fn( string $field ): array => array(
						'container' => $container,
						'field'     => $field,
					),
					array_values( $fields )
				),
			)
		);

		return array(
			'jpeg/mention-xmp.jpg'                  => array( 'An Italian phrase in one language of dc:description and a name in photoshop:Credit written as an attribute; the surrounding text is not kept.', F::jpeg( F::jpeg_xmp( F::xmp_packet( $dc . ' photoshop:Credit="Studio, Adobe Firefly"', $alt ) ) ), self::with_tools( $review( self::mention( 'generata con IA', 'description', 'xmp' ), self::mention( 'Adobe Firefly', 'Credit', 'xmp' ) ), 'Adobe Firefly' ) ),
			'jpeg/mention-iptc.jpg'                 => array( 'IPTC Special Instructions, Credit and Caption; the caption is in Windows-1252, not UTF-8.', F::jpeg( F::jpeg_iptc( $iim ) ), self::with_tools( $review( self::mention( 'AI generated', 'SpecialInstructions', 'iptc' ), self::mention( 'Midjourney', 'Credit', 'iptc' ), self::mention( "generata dall'IA", 'Caption', 'iptc' ) ), 'Midjourney' ) ),
			'jpeg/mention-exif.jpg'                 => array( 'EXIF ImageDescription, DocumentName in the UTF-8 type of EXIF 3.0, XPTitle (UTF-16LE) and a UNICODE UserComment; DALL-E and DALL·E are one AI tool.', F::jpeg( F::jpeg_exif( $tiff ) ), self::with_tools( $review( self::mention( 'DALL-E', 'ImageDescription', 'exif' ), self::mention( 'Stable Diffusion', 'DocumentName', 'exif' ), self::mention( 'DALL·E', 'XPTitle', 'exif' ), self::mention( 'generated by AI', 'UserComment', 'exif' ) ), 'DALL-E', 'Stable Diffusion' ) ),
			'jpeg/mention-false-offset.jpg'         => array( 'An XPTitle offset past the end beside A1111 parameters: a tag read only for AI mentions is skipped and noted, so the stronger Signal stands with no error.', F::jpeg( F::jpeg_exif( substr( $a1111, 0, 18 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $a1111, 22 ) ) ), $skipped( self::expect( 'generated', array( self::parameters( 'UserComment', 'exif' ) ) ), 'exif', 'XPTitle' ) ),
			'jpeg/mention-comment.jpg'              => array( 'A JPEG comment (COM segment) naming a tool twice gives one Signal.', F::jpeg( F::segment( 0xFE, 'Stable Diffusion, upscaled with stable-diffusion' ) ), self::with_tools( $review( self::mention( 'Stable Diffusion', 'Comment', 'jpeg_comment' ) ), 'Stable Diffusion' ) ),
			'jpeg/mention-negated-or-ambiguous.jpg' => array( 'A negated phrase, "imagen" in Spanish, and Gemini, Runway or Leonardo alone are no Marker; and a negation is no proof of "not AI".', $caption, self::expect( 'no_marker' ) ),
			'jpeg/mention-beside-generator.jpg'     => array( 'A known generator in a software field and an AI mention: both Signals are kept.', F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney v6' ) ), F::segment( 0xFE, 'made with AI' ) ), self::with_tools( self::expect( 'review', array( self::generator( 'Midjourney v6', 'exif' ), self::mention( 'made with AI', 'Comment', 'jpeg_comment' ) ), 'Midjourney v6' ), 'Midjourney' ) ),
			'jpeg/mention-beside-editor.jpg'        => array( 'The software shown is the first one found, here an editor; the AI tool is the listed name in the credit, never the editor.', F::jpeg( F::jpeg_exif( F::tiff( self::PHOTOSHOP ) ), F::jpeg_xmp( F::xmp_packet( $dc . ' photoshop:Credit="Midjourney"', '' ) ) ), self::with_tools( self::expect( 'review', array( self::mention( 'Midjourney', 'Credit', 'xmp' ) ), self::PHOTOSHOP ), 'Midjourney' ) ),
			'png/mention-text.png'                  => array( 'PNG Title in tEXt (Latin-1), Description in iTXt and Comment in zTXt.', F::png( F::text( 'Title', "Harbour, DALL\xB7E" ), F::itxt( 'Description', 'Fatta di notte, creata con intelligenza artificiale', false ), F::ztxt( 'Comment', 'Leonardo.Ai' ) ), self::with_tools( $review( self::mention( 'DALL·E', 'Title', 'png_text' ), self::mention( 'creata con intelligenza artificiale', 'Description', 'png_text' ), self::mention( 'Leonardo.Ai', 'Comment', 'png_text' ) ), 'DALL-E', 'Leonardo.Ai' ) ),
			'png/mention-past-cap.png'              => array( 'A Description of 100 KiB is read up to 64 KiB: a mention before the cap counts, one after it is not read, and it is no error.', F::png( F::ztxt( 'Description', 'Midjourney ' . str_repeat( 'a ', 50 * 1024 ) . 'ComfyUI' ) ), self::with_tools( $review( self::mention( 'Midjourney', 'Description', 'png_text' ) ), 'Midjourney' ) ),
			'png/mention-unreadable-text.png'       => array( 'A truncated zTXt Description and an iTXt Comment with a bad CRC are skipped and noted; the file is read, so no_marker and no error.', F::png( F::chunk( 'zTXt', "Description\x00\x00" . substr( (string) gzcompress( 'Midjourney' ), 0, -6 ) ), substr( F::itxt( 'Comment', 'Midjourney', false ), 0, -4 ) . 'XXXX' ), $skipped( self::expect( 'no_marker' ), 'png_text', 'Description', 'Comment' ) ),
			'webp/mention-unreadable-exif.webp'     => array( 'An EXIF ImageDescription that is not text is skipped and noted; the UserComment beside it still counts, without a character code.', F::webp( F::riff_chunk( 'EXIF', F::tiff_entries( array( 0x010E => array( 3, "\x00\x01" ) ), array( 0x9286 => array( 7, 'Made with ChatGPT' ) ) ) ) ), self::with_tools( $skipped( $review( self::mention( 'ChatGPT', 'UserComment', 'exif' ) ), 'exif', 'ImageDescription' ), 'ChatGPT' ) ),
		);
	}

	/**
	 * An expected result with the AI tools it names, a key written only when
	 * there are some.
	 *
	 * @param array<string, mixed> $expected Expected result.
	 * @param string               ...$tools AI tools, one spelling each.
	 * @return array<string, mixed>
	 */
	private static function with_tools( array $expected, string ...$tools ): array {
		return $expected + array( 'ai_tools' => array_values( $tools ) );
	}

	/**
	 * A Signal in the corpus JSON format.
	 *
	 * @param string $kind       Kind.
	 * @param string $value      Value.
	 * @param string $container  Container.
	 * @param string $confidence Confidence.
	 * @param string $scope      Scope.
	 * @return array<string, string>
	 */
	private static function signal( string $kind, string $value, string $container, string $confidence, string $scope ): array {
		return array(
			'kind'       => $kind,
			'value'      => $value,
			'container'  => $container,
			'confidence' => $confidence,
			'scope'      => $scope,
		);
	}

	/**
	 * A Digital Source Type Signal.
	 *
	 * @param string $value     Digital Source Type URI.
	 * @param string $container Container.
	 * @param string $scope     Scope.
	 * @return array<string, string>
	 */
	private static function dst( string $value, string $container = 'xmp', string $scope = 'active' ): array {
		return self::signal( 'digital_source_type', $value, $container, 'high', $scope );
	}

	/**
	 * A Digital Source Type Signal from an ImageMagick property chunk.
	 *
	 * @param string $value Digital Source Type URI.
	 * @return array<string, string>
	 */
	private static function property_dst( string $value ): array {
		return self::signal( 'digital_source_type', $value, 'png_property', 'medium', 'active' );
	}

	/**
	 * A known generator Signal.
	 *
	 * @param string $value     Name found.
	 * @param string $container Container.
	 * @return array<string, string>
	 */
	private static function generator( string $value, string $container ): array {
		return self::signal( 'known_generator', $value, $container, 'low', 'active' );
	}

	/**
	 * A generation parameters Signal.
	 *
	 * @param string $field     PNG text keyword or EXIF field name.
	 * @param string $container Container.
	 * @return array<string, string>
	 */
	private static function parameters( string $field, string $container = 'png_text' ): array {
		return self::signal( 'generation_parameters', $field, $container, 'medium', 'active' );
	}

	/**
	 * An IPTC AI field Signal.
	 *
	 * @param string $field  Local name of the field.
	 * @param bool   $claims Whether the field says AI was used (otherwise information only).
	 * @param string $container Container.
	 * @return array<string, string>
	 */
	private static function iptc_ai( string $field, bool $claims = true, string $container = 'xmp' ): array {
		return self::signal( $claims ? 'iptc_ai_field' : 'iptc_ai_information', $field, $container, 'low', 'active' );
	}

	/**
	 * An AIGC label Signal.
	 *
	 * @param string $says      What it says: generated or uncertain.
	 * @param string $container Container.
	 * @return array<string, string>
	 */
	private static function aigc( string $says, string $container ): array {
		return self::signal( 'aigc_label', $says, $container, 'generated' === $says ? 'medium' : 'low', 'active' );
	}

	/**
	 * An AI mention Signal.
	 *
	 * @param string $value     Entry of the list of names or phrases.
	 * @param string $field     Free-text field it was found in.
	 * @param string $container Container.
	 * @return array<string, string>
	 */
	private static function mention( string $value, string $field, string $container ): array {
		return self::signal( 'ai_mention', $value, $container, 'low', 'active' ) + array( 'field' => $field );
	}

	/**
	 * An AI disclosure Signal.
	 *
	 * @param string $value Summary of the disclosure.
	 * @param string $scope Scope.
	 * @return array<string, string>
	 */
	private static function disclosure( string $value, string $scope = 'active' ): array {
		return self::signal( 'ai_disclosure', $value, 'c2pa', 'low', $scope );
	}

	/**
	 * A Declared watermark Signal.
	 *
	 * @param string $algorithm Algorithm, or '' when none is named.
	 * @return array<string, string>
	 */
	private static function watermark( string $algorithm ): array {
		return self::signal( 'declared_watermark', $algorithm, 'c2pa', 'low', 'active' );
	}

	/**
	 * A HEIF item.
	 *
	 * @param string $type Exif or mime.
	 * @param string $data Item data.
	 * @return array{type: string, data: string}
	 */
	private static function item( string $type, string $data ): array {
		return array(
			'type' => $type,
			'data' => $data,
		);
	}

	/**
	 * An XMP packet declaring Extended XMP, with or without a Digital Source Type.
	 *
	 * @param bool $with_dst Whether to declare trainedAlgorithmicMedia.
	 */
	private static function main_xmp( bool $with_dst = true ): string {
		$dst = $with_dst ? '<Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' : '';

		return F::xmp_packet( 'xmlns:xmpNote="http://ns.adobe.com/xmp/note/" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmpNote:HasExtendedXMP="' . self::GUID . '"', $dst );
	}

	/**
	 * Photoshop-style XMP: a creator tool and dcterms:provenance, as an
	 * attribute (one value) or an rdf:Seq (several).
	 *
	 * @param string ...$provenance Values of dcterms:provenance.
	 */
	private static function provenance_xmp( string ...$provenance ): string {
		$ns = 'xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmp:CreatorTool="' . self::PHOTOSHOP . '"';
		if ( 1 === count( $provenance ) ) {
			return F::xmp_packet( $ns . ' dcterms:provenance="' . htmlspecialchars( $provenance[0], ENT_XML1 | ENT_QUOTES ) . '"', '' );
		}

		$items = implode( '', array_map( static fn( string $v ): string => '<rdf:li>' . htmlspecialchars( $v, ENT_XML1 ) . '</rdf:li>', $provenance ) );

		return F::xmp_packet( $ns, '<dcterms:provenance><rdf:Seq>' . $items . '</rdf:Seq></dcterms:provenance>' );
	}
}
