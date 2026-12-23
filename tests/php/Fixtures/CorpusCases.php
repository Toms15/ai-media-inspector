<?php
/**
 * The cases of the shared fixture corpus.
 *
 * @package AiMediaInspector
 */

declare(strict_types=1);

namespace AiMediaInspector\Tests\Fixtures;

use AiMediaInspector\Detection\C2paParser;
use AiMediaInspector\Detection\JumbfStore;
use AiMediaInspector\Tests\Fixtures\C2paFixtures as C;
use AiMediaInspector\Tests\Fixtures\FixtureFactory as F;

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
	 * Every case: corpus path of the image => description, bytes, expected result.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	public static function all(): array {
		return array_merge( self::xmp(), self::generators(), self::png_text(), self::without_marker(), self::damage(), self::jpeg_walk_damage(), self::c2pa(), self::c2pa_damage(), self::remote_references(), self::signatures() );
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
		$beside    = static fn( string $attributes, string $more = '' ): string => F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" ' . $attributes, $more . '<Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ) ) );
		$by_ref    = F::xmp_packet( 'xmlns:note="http://ns.adobe.com/xmp/note/"', '<note:HasExtendedXMP rdf:resource="' . self::GUID . '"/>' );

		// A tag past the limit on attributes, wherever it is not a tag.
		$over = '<a' . str_repeat( ' a=""', 1025 ) . '>';

		$long = str_repeat( 'a', 256 * 1024 );

		$image = F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" xmlns:GImage="http://ns.google.com/photos/1.0/image/" GImage:Data="' . base64_encode( str_repeat( "\xFF\xD8\xFF", 66 * 1024 ) ) . '"', '<Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- How the format stores the image.
		$parts = str_split( $image, 60000 );

		// Every way to write a namespace declaration, 1021 in all beside the packet's own three, and what only looks like one.
		$declared = '<a xmlns = "u:x" b="xmlns:q=\'\'" xmlnsq="" xml:xmlns=""/><!-- <a xmlns:q=""> -->' . self::declarations( 1020 );

		return array(
			'jpeg/xmp-generated.jpg'                   => array( 'XMP Digital Source Type trainedAlgorithmicMedia in APP1.', F::jpeg( F::jpeg_xmp( $generated ) ), $gen ),
			'jpeg/xmp-edited.jpg'                      => array( 'XMP Digital Source Type compositeWithTrainedAlgorithmicMedia in APP1.', F::jpeg( F::jpeg_xmp( $edited ) ), $edit ),
			'jpeg/xmp-namespace-uri-1024.jpg'          => array( 'A namespace URI of exactly 1024 bytes once its character reference is resolved, the longest accepted, is read.', $beside( 'xmlns:q="http://ns.example.com/&#97;' . str_repeat( 'a', 1001 ) . '"' ), $gen ),
			'jpeg/xmp-attributes-1024.jpg'             => array( 'An element with exactly 1024 attributes, namespace declarations included, the most accepted, is read.', $beside( self::attributes( 1022 ) ), $gen ),
			'jpeg/xmp-attributes-not-in-a-tag.jpg'     => array( 'What looks like 1025 attributes in a comment, a CDATA section, a processing instruction, text and a quoted value is not counted, and the packet is read.', $beside( "q='>" . str_repeat( ' a=""', 1025 ) . "'", '<!-- ' . $over . ' --><![CDATA[' . $over . ']]><?q ' . $over . '?>' . substr( $over, 2 ) ), $gen ),
			'jpeg/xmp-valid-references.jpg'            => array( 'The five predefined entities and references to allowed characters in an attribute, a comment with single hyphens, a CDATA section with a bare ampersand and an instruction with a colon in its content are all valid, and the packet is read.', $beside( 'q="&amp;&lt;&gt;&quot;&apos;&#65;&#0009;&#x1F600;&#x10ffff;"', '<!-- a - b --><![CDATA[&foo; -- ]]><?q a:b?>' ), $gen ),
			'jpeg/xmp-valid-references-in-text.jpg'    => array( 'The five predefined entities and references to allowed characters in text are valid, and the packet is read.', $beside( '', '<a>&amp;&lt;&gt;&quot;&apos;&#65;&#0009;<b/>&#x1F600;&#x10ffff;</a>' ), $gen ),
			'jpeg/xmp-declarations-1024.jpg'           => array( 'Exactly 1024 namespace declarations in the whole packet, the most accepted, over several elements and beside attributes and a comment that only look like declarations: read.', $beside( '', $declared ), $gen ),
			'jpeg/xmp-value-gt-1024.jpg'               => array( 'Exactly 1024 ">" characters as written in the quoted values of one element, the most accepted, over two attributes and beside "&gt;" references, which do not count, and as many again on the next element: read.', $beside( '', str_repeat( '<a b="' . str_repeat( '>', 512 ) . '" c=\'' . str_repeat( '>', 512 ) . '\' d="&gt;&#62;"/>', 2 ) ), $gen ),
			'jpeg/xmp-digital-capture.jpg'             => array( 'A Digital Source Type that is not a Marker is kept as a Signal and gives no_marker.', F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ) ), self::expect( 'no_marker', array( self::dst( self::CAPTURE ) ) ) ),
			'jpeg/extended-xmp.jpg'                    => array( 'The Digital Source Type sits in Extended XMP, split in two chunks written out of order.', F::jpeg( F::jpeg_xmp( $main ), F::jpeg_extended_xmp( self::GUID, strlen( $edited ), $half, substr( $edited, $half ) ), F::jpeg_extended_xmp( self::GUID, strlen( $edited ), 0, substr( $edited, 0, $half ) ) ), $edit ),
			'jpeg/extended-xmp-before-main.jpg'        => array( 'Extended XMP written before the main packet that declares it.', F::jpeg( F::jpeg_extended_xmp( self::GUID, strlen( $generated ), 0, $generated ), F::jpeg_xmp( self::main_xmp( false ) ) ), $gen ),
			'jpeg/extended-xmp-guid-as-resource.jpg'   => array( 'The Extended XMP GUID declared as an rdf:resource attribute.', F::jpeg( F::jpeg_xmp( $by_ref ), F::jpeg_extended_xmp( self::GUID, strlen( $generated ), 0, $generated ) ), $gen ),
			'jpeg/extended-xmp-long-value.jpg'         => array( 'Extended XMP holding a base64 image longer than 256 KiB in one attribute, as Google\'s Cardboard Camera writes it, and a Digital Source Type: a quoted value has no length limit, and the packet is read.', F::jpeg( F::jpeg_xmp( $main ), ...array_map( static fn( int $i, string $chunk ): string => F::jpeg_extended_xmp( self::GUID, strlen( $image ), 60000 * $i, $chunk ), array_keys( $parts ), $parts ) ), $gen ),
			'jpeg/iptc-split-over-two-app13.jpg'       => array( 'Image resources split over two APP13 segments, beside an XMP Digital Source Type.', F::jpeg( F::jpeg_xmp( $generated ), ...F::jpeg_iptc_split( F::iim( 2, 65, 'Midjourney' ) ) ), self::expect( 'generated', array( self::dst( self::GENERATED ), self::generator( 'Midjourney', 'iptc' ) ), 'Midjourney' ) ),
			'png/itxt-xmp-generated.png'               => array( 'XMP in an uncompressed iTXt chunk.', F::png( F::itxt( 'XML:com.adobe.xmp', $generated, false ) ), $gen ),
			'png/itxt-xmp-compressed-edited.png'       => array( 'XMP in a zlib-compressed iTXt chunk.', F::png( F::itxt( 'XML:com.adobe.xmp', $edited, true ) ), $edit ),
			'png/xmp-lengths-at-cap.png'               => array( 'A comment, a CDATA section and a processing instruction (name included) of exactly 256 KiB each between their delimiters, the longest accepted, are read.', F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"', '<!--' . $long . '--><![CDATA[' . $long . ']]><?q ' . substr( $long, 2 ) . '?><Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ), true ) ), $gen ),
			'png/xmp-stylesheet-instructions-1024.png' => array( 'Exactly 1024 "xml-stylesheet" and "xml-model" processing instructions, whose names start with "xml" but give no libxml warning, the most accepted, beside others whose name only holds it: read.', F::png( F::itxt( 'XML:com.adobe.xmp', F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"', str_repeat( '<?xml-stylesheet a?><?xml-model a?>', 512 ) . '<?axml?><?x xml?><Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ), true ) ), $gen ),
			'webp/xmp-generated.webp'                  => array( 'XMP in the WebP "XMP " chunk.', F::webp( F::riff_chunk( 'XMP ', $generated ) ), $gen ),
			'heic/xmp-item-in-idat.heic'               => array( 'XMP item stored in the meta box idat (iloc version 1).', F::heif( 'heic', array( self::item( 'mime', $generated ) ), 1 ), $gen ),
			'heic/xmp-item-after-exif.heic'            => array( 'XMP item after an Exif item naming a camera.', F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( F::tiff( 'iPhone' ) ) ), self::item( 'mime', $edited ) ) ), self::expect( 'edited', array( self::dst( self::EDITED ) ), 'iPhone' ) ),
			'avif/xmp-item.avif'                       => array( 'XMP item stored in mdat.', F::heif( 'avif', array( self::item( 'mime', $generated ) ) ), $gen ),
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
		$review  = static fn( string $name, string $container ): array => self::expect( 'review', array( self::generator( $name, $container ) ), $name );

		return array(
			'jpeg/exif-software-generator.jpg'     => array( 'A known generator in EXIF Software alone gives review.', F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney v6' ) ) ), $review( 'Midjourney v6', 'exif' ) ),
			'jpeg/xmp-creator-tool-generator.jpg'  => array( 'A known generator in xmp:CreatorTool alone gives review.', F::jpeg( F::jpeg_xmp( F::xmp( null, 'Adobe Firefly' ) ) ), $review( 'Adobe Firefly', 'xmp' ) ),
			'jpeg/iptc-program-generator.jpg'      => array( 'A known generator in IPTC Originating Program alone gives review.', F::jpeg( F::jpeg_iptc( F::iim( 2, 65, 'DALL-E 3' ) ) ), $review( 'DALL-E 3', 'iptc' ) ),
			'jpeg/iptc-datasets-at-cap.jpg'        => array( '4096 IPTC datasets in two blocks, the most read in one file, with an Originating Program repeated in both: read as usual.', F::jpeg( F::jpeg_iptc( $program . str_repeat( $empty, 2047 ) ), F::jpeg_iptc( str_repeat( $empty, 2047 ) . $program ) ), $review( 'Midjourney', 'iptc' ) ),
			'jpeg/exif-tool-and-date.jpg'          => array( 'Tool and creation date are read without inventing a Signal.', F::jpeg( F::jpeg_exif( F::tiff( 'GIMP 2.10', '2026:11:30 09:15:00' ) ) ), self::expect( 'no_marker', array(), 'GIMP 2.10', '2026-11-30T09:15:00+00:00' ) ),
			'jpeg/exif-software-generator-cut.jpg' => array( 'A known generator in an EXIF Software of 314 bytes: the Signal value is cut to 255 bytes and the tool to 100, never inside a UTF-8 character (each euro sign is 3 bytes).', F::jpeg( F::jpeg_exif( F::tiff( 'Midjourney v6 ' . str_repeat( '€', 100 ) ) ) ), self::expect( 'review', array( self::generator( 'Midjourney v6 ' . str_repeat( '€', 80 ), 'exif' ) ), 'Midjourney v6 ' . str_repeat( '€', 28 ) ) ),
			'jpeg/xmp-creator-tool-cut.jpg'        => array( 'An xmp:CreatorTool of 137 bytes: the tool is cut to 100 bytes, never inside a UTF-8 character (each euro sign is 3 bytes).', F::jpeg( F::jpeg_xmp( F::xmp( null, 'Photo Studio Pro ' . str_repeat( '€', 40 ) ) ) ), self::expect( 'no_marker', array(), 'Photo Studio Pro ' . str_repeat( '€', 27 ) ) ),
			'png/exif-chunk-generator.png'         => array( 'A known generator in a PNG eXIf chunk.', F::png( F::chunk( 'eXIf', F::tiff( 'Stable Diffusion' ) ) ), $review( 'Stable Diffusion', 'exif' ) ),
			'png/software-text-generator.png'      => array( 'A known generator in a PNG Software text chunk.', F::png( F::text( 'Software', 'NovelAI' ) ), $review( 'NovelAI', 'png_text' ) ),
			'webp/exif-generator.webp'             => array( 'A known generator in the WebP EXIF chunk.', F::webp( F::riff_chunk( 'EXIF', F::tiff( 'Midjourney' ) ) ), $review( 'Midjourney', 'exif' ) ),
			'heic/exif-item-generator.heic'        => array( 'A known generator in a HEIF Exif item.', F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( F::tiff( 'ChatGPT' ) ) ) ) ), $review( 'ChatGPT', 'exif' ) ),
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

		return array(
			'png/parameters-text.png'       => array( 'Stable Diffusion parameters in tEXt; the prompt is never kept.', F::png( F::text( 'parameters', $prompt ) ), $params( 'parameters' ) ),
			'png/parameters-ztxt.png'       => array( 'Stable Diffusion parameters in zTXt.', F::png( F::ztxt( 'parameters', $prompt ) ), $params( 'parameters' ) ),
			'png/parameters-bomb.png'       => array( 'Parameters inflating to 8 MiB: only their head is inflated, and they still count.', F::png( F::ztxt( 'parameters', str_repeat( 'a', 8 * 1024 * 1024 ) ) ), $params( 'parameters' ) ),
			'png/comfyui-prompt-ztxt.png'   => array( 'A ComfyUI prompt graph in zTXt.', F::png( F::ztxt( 'prompt', $graph ) ), $params( 'prompt' ) ),
			'png/comfyui-workflow-itxt.png' => array( 'A ComfyUI workflow in compressed iTXt.', F::png( F::itxt( 'workflow', $graph, true ) ), $params( 'workflow' ) ),
			'png/prompt-caption-only.png'   => array( 'A "prompt" chunk that is not a ComfyUI graph is no Marker.', F::png( F::text( 'prompt', 'just a caption' ) ), self::expect( 'no_marker' ) ),
			'png/xmp-beside-parameters.png' => array( 'XMP wins over PNG parameters; both Signals are kept.', F::png( F::text( 'parameters', 'x' ), F::itxt( 'XML:com.adobe.xmp', F::xmp( 'compositeWithTrainedAlgorithmicMedia' ), false ) ), self::expect( 'edited', array( self::dst( self::EDITED ), self::parameters( 'parameters' ) ) ) ),
		);
	}

	/**
	 * Files without a Marker, and a format the detector does not read.
	 *
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	private static function without_marker(): array {
		return array(
			'jpeg/no-metadata.jpg'  => array( 'No metadata: no_marker, never "not AI".', F::jpeg(), self::expect( 'no_marker' ) ),
			'png/no-metadata.png'   => array( 'No metadata.', F::png(), self::expect( 'no_marker' ) ),
			'png/text-bad-crc.png'  => array( 'A text chunk with a bad CRC is skipped.', F::png( substr( F::text( 'Software', 'Midjourney' ), 0, -1 ) . 'X' ), self::expect( 'no_marker' ) ),
			'webp/no-metadata.webp' => array( 'No metadata.', F::webp(), self::expect( 'no_marker' ) ),
			'heic/no-items.heic'    => array( 'A meta box with no items.', F::heif( 'heic', array() ), self::expect( 'no_marker' ) ),
			'other/gif.gif'         => array( 'A format the detector does not read.', "GIF89a\x01\x00\x01\x00\x00\x00\x00;", self::expect( 'unsupported' ) ),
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
		$break  = static fn( string $t ): string => substr( $t, 0, 18 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $t, 22 );

		return array(
			'other/empty.bin'                          => array( 'An empty file.', '', $failed ),
			'jpeg/segment-longer-than-file.jpg'        => array( 'A segment length past the end of the file.', "\xFF\xD8\xFF\xE1\xFF\xF0Exif\x00\x00", $failed ),
			'jpeg/segment-length-below-2.jpg'          => array( 'A segment length below 2.', "\xFF\xD8\xFF\xE1\x00\x01" . str_repeat( "\x00", 16 ), $failed ),
			'jpeg/truncated-before-scan.jpg'           => array( 'Truncated inside the XMP segment.', substr( F::jpeg( F::jpeg_xmp( $xmp ) ), 0, 40 ), $failed ),
			'jpeg/exif-ifd-offset-past-end.jpg'        => array( 'An EXIF IFD offset past the end.', F::jpeg( F::jpeg_exif( substr( $tiff, 0, 4 ) . pack( 'N', 0x7FFFFFFF ) ) ), $failed ),
			'jpeg/exif-value-offset-past-end.jpg'      => array( 'An EXIF value offset past the end.', F::jpeg( F::jpeg_exif( substr( $tiff, 0, 18 ) . pack( 'N', 9999 ) . substr( $tiff, 22 ) ) ), $failed ),
			'jpeg/iptc-size-past-segment.jpg'          => array( 'An IPTC resource size past its segment.', F::jpeg( F::segment( 0xED, "Photoshop 3.0\x00" . '8BIM' . pack( 'n', 0x0404 ) . "\x00\x00" . pack( 'N', 5000 ) . 'abc' ) ), $failed ),
			'jpeg/extended-xmp-out-of-range.jpg'       => array( 'An Extended XMP chunk outside its declared length.', F::jpeg( F::jpeg_xmp( self::main_xmp( false ) ), F::jpeg_extended_xmp( self::GUID, 10, 8, 'abcdef' ) ), $failed ),
			'jpeg/extended-xmp-missing.jpg'            => array( 'Declared Extended XMP that is not in the file.', F::jpeg( F::jpeg_xmp( self::main_xmp( false ) ) ), $failed ),
			'jpeg/xmp-external-entity.jpg'             => array( 'XMP with a DTD and an external entity is never resolved.', F::jpeg( F::jpeg_xmp( '<!DOCTYPE x [<!ENTITY e SYSTEM "http://example.com/">]><x>&e;</x>' ) ), $failed ),
			'jpeg/xmp-namespace-uri-1025.jpg'          => array( 'A namespace URI of 1025 bytes that no name uses, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( ' xmlns:xmp=', ' xmlns:q="http://ns.example.com/' . str_repeat( 'a', 1003 ) . '" xmlns:xmp=', $xmp ) ) ), $failed ),
			'jpeg/xmp-namespace-uri-in-value.jpg'      => array( 'A default namespace URI of 1026 bytes but 524 characters, declared inside a property: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<dc:title xmlns:dc="http://purl.org/dc/elements/1.1/"><rdf:Alt><rdf:li><a xmlns="http://ns.example.com/' . str_repeat( 'é', 502 ) . '"/></rdf:li></rdf:Alt></dc:title></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-namespace-uri-in-tool.jpg'       => array( 'A default namespace URI of 1025 bytes declared inside the value of xmp:CreatorTool, a property that is read: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<xmp:CreatorTool>GIMP<a xmlns="http://ns.example.com/' . str_repeat( 'a', 1003 ) . '"/></xmp:CreatorTool></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-attributes-1025.jpg'             => array( 'An element with 1025 attributes, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a ' . self::attributes( 1025 ) . '/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-attributes-1025-xmlns.jpg'       => array( 'An element with 1024 attributes and one namespace declaration: damage, since declarations count.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a xmlns:q="u:x" ' . self::attributes( 1024 ) . '/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-cut-in-root.jpg'                 => array( 'XMP cut after a complete tag, before the end of its root element, which stays open: damage.', F::jpeg( F::jpeg_xmp( (string) strstr( $xmp, '</x:xmpmeta>', true ) ) ), $failed ),
			'jpeg/xmp-declarations-1025.jpg'           => array( '1025 namespace declarations in the whole packet, ten per element at most, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', self::declarations( 1025 - substr_count( $xmp, ' xmlns:' ) ) . '</rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-reserved-instructions-1024.jpg'  => array( '1024 processing instructions whose name starts with "xml" in any case, the most the limit accepts, beside a valid Digital Source Type: damage all the same, since these rules take every libxml warning as damage and libxml warns of each.', F::jpeg( F::jpeg_xmp( F::xmp_packet( 'xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/" ', str_repeat( '<?xmla?><?XML-b c?>', 512 ) . '<?axml?><?x xml?><Iptc4xmpExt:DigitalSourceType>' . self::GENERATED . '</Iptc4xmpExt:DigitalSourceType>' ) ) ), $failed ),
			'jpeg/xmp-reserved-instructions-1025.jpg'  => array( '1025 processing instructions whose name starts with "xml", in any case, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', str_repeat( '<?xmla?>', 1024 ) . '<?XmL-b?></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-bad-reference-in-text.jpg'       => array( 'A bare ampersand in text, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a>b & c</a></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/xmp-value-gt-1025.jpg'               => array( '1025 ">" characters in the quoted values of one element, 512 in one attribute and 513 in another, beside a valid Digital Source Type: damage.', F::jpeg( F::jpeg_xmp( str_replace( '</rdf:Description>', '<a b="' . str_repeat( '>', 512 ) . '" c=\'' . str_repeat( '>', 513 ) . '\'/></rdf:Description>', $xmp ) ) ), $failed ),
			'jpeg/partial-read-xmp-kept.jpg'           => array( 'Damaged EXIF beside intact XMP: the AI Signal stands, with a partial read.', F::jpeg( F::jpeg_xmp( $xmp ), F::jpeg_exif( $break( $dated ) ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' ) ),
			'jpeg/iptc-datasets-over-cap.jpg'          => array( '4097 IPTC datasets in two blocks, one more than is read in one file though neither block is past the cap alone: the whole IPTC container is damage, its Originating Program included, and the XMP Digital Source Type stands with a partial read.', F::jpeg( F::jpeg_xmp( $xmp ), F::jpeg_iptc( F::iim( 2, 65, 'Midjourney' ) . str_repeat( F::iim( 2, 25, '' ), 2047 ) ), F::jpeg_iptc( str_repeat( F::iim( 2, 25, '' ), 2049 ) ) ), self::expect( 'generated', array( self::dst( self::GENERATED ) ), error: 'partial_read' ) ),
			'jpeg/damage-without-ai-signal.jpg'        => array( 'Damaged EXIF and no AI Signal: error, never no_marker.', F::jpeg( F::jpeg_xmp( F::xmp( 'digitalCapture' ) ), F::jpeg_exif( $break( $gimp ) ) ), self::expect( 'error', array( self::dst( self::CAPTURE ) ), error: 'failed' ) ),
			'png/chunk-longer-than-file.png'           => array( 'A chunk length past the end of the file.', substr( $png, 0, 33 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $png, 37 ), $failed ),
			'png/truncated-in-chunk.png'               => array( 'Truncated inside a chunk; the Software chunk read before it gives the tool.', substr( $png, 0, -20 ), self::expect( 'error', array(), 'x', error: 'failed' ) ),
			'png/ztxt-truncated-stream.png'            => array( 'A zTXt chunk with a truncated zlib stream.', F::png( F::chunk( 'zTXt', "Software\x00\x00" . substr( (string) gzcompress( 'Midjourney' ), 0, -6 ) ) ), $failed ),
			'png/compressed-xmp-bomb.png'              => array( 'Compressed XMP inflating past the cap.', F::png( F::itxt( 'XML:com.adobe.xmp', $bomb, true ) ), $failed ),
			'png/xmp-comment-over-cap.png'             => array( 'A comment one byte over 256 KiB, beside a valid Digital Source Type: damage.', F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', '<!--' . $long . '--></rdf:Description>', $xmp ), true ) ), $failed ),
			'png/xmp-cdata-over-cap.png'               => array( 'A CDATA section one byte over 256 KiB, beside a valid Digital Source Type: damage.', F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', '<![CDATA[' . $long . ']]></rdf:Description>', $xmp ), true ) ), $failed ),
			'png/xmp-instruction-over-cap.png'         => array( 'A processing instruction one byte over 256 KiB, name included, beside a valid Digital Source Type: damage.', F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', '<?q ' . substr( $long, 2 ) . '?></rdf:Description>', $xmp ), true ) ), $failed ),
			'png/xmp-stylesheet-instructions-1025.png' => array( '1025 "xml-stylesheet" and "xml-model" processing instructions, one more than accepted, beside a valid Digital Source Type: damage.', F::png( F::itxt( 'XML:com.adobe.xmp', str_replace( '</rdf:Description>', str_repeat( '<?xml-stylesheet a?><?xml-model a?>', 512 ) . '<?xml-stylesheet a?></rdf:Description>', $xmp ), true ) ), $failed ),
			'png/ztxt-bomb.png'                        => array( 'A zTXt chunk inflating past the cap.', F::png( F::ztxt( 'Software', $bomb ) ), $failed ),
			'webp/walk-cap.webp'                       => array( 'More chunks than the walk reads.', F::webp( str_repeat( F::riff_chunk( 'ANMF', '' ), 16385 ), F::riff_chunk( 'XMP ', $xmp ) ), $failed ),
			'webp/chunk-longer-than-riff.webp'         => array( 'A chunk length past the RIFF.', F::webp( 'EXIF' . pack( 'V', 0x00FFFFFF ) . 'MM' ), $failed ),
			'heic/walk-cap.heic'                       => array( 'More boxes than the walk reads.', F::heif( 'heic', array() ) . str_repeat( F::box( 'free', '' ), 1025 ), $failed ),
			'heic/box-longer-than-file.heic'           => array( 'A box length past the end of the file.', F::ftyp( 'heic', array( 'mif1' ) ) . pack( 'N', 0x00FFFFFF ) . 'meta', $failed ),
			'heic/extent-past-end.heic'                => array( 'An item extent past the end of the file.', substr( F::heif( 'heic', array( self::item( 'Exif', F::heif_exif( $tiff ) ) ) ), 0, -10 ), $failed ),
			'avif/iloc-unknown-version.avif'           => array( 'An iloc box of an unknown version.', str_replace( 'iloc' . chr( 0 ), 'iloc' . chr( 3 ), F::heif( 'avif', array( self::item( 'mime', $xmp ) ) ) ), $failed ),
		);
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
			'jpeg/iptc-cut-before-scan.jpg'              => array( 'A file cut before its scan, after a whole IPTC container: it is read, with a partial read.', $cut( F::jpeg_iptc( F::iim( 2, 65, 'Midjourney' ) ) ), self::expect( 'review', array( self::generator( 'Midjourney', 'iptc' ) ), 'Midjourney', error: 'partial_read' ) ),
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
		$other    = C::superbox( 'json', 'not c2pa', C::box( 'json', '{}' ) );

		return array(
			'jpeg/c2pa-app11-segments.jpg'                => array( 'A store split over several APP11 segments; the signature is never verified.', F::jpeg( F::jpeg_xmp( F::xmp( null ) ), ...C::jpeg_segments( $store ) ), $active ),
			'jpeg/c2pa-camera-capture.jpg'                => array( 'A camera-signed manifest without AI: C2PA presence alone changes no status.', F::jpeg( ...C::jpeg_segments( C::store( C::manifest( 'urn:c2pa:cam', array( C::actions( self::CAPTURE ) ), array( 'claim_generator' => 'Camera Firmware 1.4' ) ) ), 60 ) ), $embedded( 'no_marker', array( self::dst( self::CAPTURE, 'c2pa' ) ), 'Camera Firmware 1.4' ) ),
			'jpeg/app11-other-jumbf.jpg'                  => array( 'APP11 segments of a JUMBF box that is not C2PA are ignored.', F::jpeg( ...C::jpeg_segments( $other, 200, 7 ) ), self::expect( 'no_marker' ) ),
			'png/c2pa-cabx.png'                           => array( 'A store in the PNG caBX chunk.', $png( $store ), $active ),
			'png/c2pa-cabx-bad-crc.png'                   => array( 'A caBX chunk with a bad CRC: present, unreadable, no error.', F::png( $bad_crc ), $embedded( 'no_marker', array(), null, false ) ),
			'png/c2pa-template-edited.png'                => array( 'Edited via an action template; the claim generator is the tool.', $png( C::store( C::manifest( 'urn:c2pa:a', array( $template ), $editor ) ) ), $embedded( 'edited', array( self::dst( self::EDITED, 'c2pa' ) ), 'Photo Editor 2.0' ) ),
			'png/c2pa-known-claim-generator.png'          => array( 'A known claim generator alone gives review.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( null ) ), $firefly ) ) ), $embedded( 'review', array( self::generator( 'Adobe Firefly', 'c2pa' ) ), 'Adobe Firefly' ) ),
			'png/c2pa-ai-disclosure.png'                  => array( 'A c2pa.ai-disclosure assertion is kept for the details and decides nothing.', $png( C::store( C::manifest( 'urn:c2pa:a', array( C::actions( self::CAPTURE ), $disclose ) ) ) ), $embedded( 'no_marker', array( self::dst( self::CAPTURE, 'c2pa' ), self::disclosure( 'modelType: diffusion; humanOversightLevel: reviewed' ) ) ) ),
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
			'png/c2pa-indefinite-length-cbor.png'   => array( 'Indefinite-length CBOR is refused.', $broken( "\xBF\x61a\x01\xFF" ), $failed ),
			'png/c2pa-cbor-nested-past-cap.png'     => array( 'CBOR nested past the depth cap.', $broken( str_repeat( "\x81", 40 ) . "\x00" ), $failed ),
			'png/c2pa-cbor-array-past-data.png'     => array( 'A CBOR array longer than its data.', $broken( "\x9B\x7F\xFF\xFF\xFF\xFF\xFF\xFF\xFF" ), $failed ),
			'png/c2pa-signals-over-cap.png'         => array( 'More distinct Signals than the cap.', F::png( F::chunk( 'caBX', $many ) ), $failed ),
			'webp/c2pa-box-past-parent.webp'        => array( 'A JUMBF box length past its parent.', F::webp( F::riff_chunk( 'C2PA', substr( $store, 0, 8 ) . pack( 'N', 0x7FFFFFF0 ) . substr( $store, 12 ) ) ), $failed ),
		);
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
	 * @param string $keyword PNG text keyword.
	 * @return array<string, string>
	 */
	private static function parameters( string $keyword ): array {
		return self::signal( 'generation_parameters', $keyword, 'png_text', 'medium', 'active' );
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
