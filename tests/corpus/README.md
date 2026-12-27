# Fixture corpus

The shared fixture corpus of Imprinta – AI Image Provenance (ADR 0014): image files, each with the Detection result every Detector must give for it. The PHP detector in this plugin and any other implementation, such as the standalone tool's TypeScript port, pass the same corpus. Vocabulary follows `GLOSSARY.md` at the repository root.

## Rules version

`RULES_VERSION` holds the Rules version of the corpus (one line, e.g. `1.0`). A Detector states the Rules version whose corpus it passes and reports it in every Detection result. Any change to the detection rules changes the corpus first and bumps `RULES_VERSION`; then every Detector is changed to pass it and states the new version (`PhpDetector::RULES_VERSION` here).

## Layout

One directory per image format (`jpeg`, `png`, `webp`, `heic`, `avif`) plus `other` for files that are not one of them. Each case is two files with the same name: the image (`xmp-generated.jpg`) and its expected result (`xmp-generated.json`). Tell the format from the bytes, not from the extension.

## Expected result

```json
{
    "file": "xmp-generated.jpg",
    "description": "XMP Digital Source Type trainedAlgorithmicMedia in APP1.",
    "status": "generated",
    "signals": [
        {
            "kind": "digital_source_type",
            "value": "http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia",
            "container": "xmp",
            "confidence": "high",
            "scope": "active"
        }
    ],
    "tool": null,
    "creation_date": null,
    "c2pa": {
        "presence": "none",
        "readable": true,
        "remote_manifest_uri": null
    },
    "signature_state": "unsigned",
    "error": null
}
```

| Key | Values |
| --- | --- |
| `file` | The image's file name, in the same directory. |
| `description` | What the case checks. Not compared. |
| `status` | Detected status: `generated`, `edited`, `review`, `no_marker`, `unsupported`, `error`. |
| `signals` | Every Signal, **in any order**. `kind`: `digital_source_type`, `aigc_label`, `generation_parameters`, `iptc_ai_field`, `known_generator`, `ai_mention`, `iptc_ai_information`, `ai_disclosure`, `declared_watermark`. `value`: what was found, never a prompt (for `aigc_label`, `generated` when its `Label` is exactly 1, otherwise `uncertain`; for `declared_watermark`, the algorithm's name cut to 100 bytes, or an empty string when none is named, ADR 0016), cut to 255 bytes and never inside a UTF-8 character. `container`: `xmp`, `exif`, `iptc`, `c2pa`, `png_text`, `png_property` (an XMP property in a PNG text chunk of its own, ADR 0016), `jpeg_comment`. `confidence`: `high`, `medium`, `low`. `scope`: `active`, `parent_of`, `component_of`, `ingredient`. `field`: only with `ai_mention`, the name of the free-text field; `value` is then the entry of the built-in list, as the list writes it. |
| `tool` | The tool that made the file: the first software value that is not blank, PNG `Software` that is not UTF-8 being read as Latin-1 (ADR 0016), cut to 100 bytes and never inside a UTF-8 character, or `null`. |
| `creation_date` | ISO 8601 with offset (`2026-11-30T09:15:00+00:00`; `+00:00` when the file gives none), or `null`. |
| `c2pa.presence` | C2PA presence: `embedded`, `remote_reference`, `none`. |
| `c2pa.readable` | `false` only when an embedded store could not be read. |
| `c2pa.remote_manifest_uri` | The Remote manifest reference, exactly with `remote_reference`; otherwise `null`. |
| `signature_state` | Without a Signature verifier: `unsigned` with no C2PA presence, `not_verified` otherwise. With `assume`: the assumed state. |
| `ingredient_failure` | `true` only when `assume` says a Signature verifier found a failure only in an ingredient's manifest; `false` otherwise. |
| `error` | Error kind, not the message: `null`; `failed` (the Analysis failed, with `status` `error`); `partial_read` (a container was damaged but an intact one gave an AI Signal, ADR 0008). |

`ai_tools` lists the AI tools the metadata names (ADR 0017), in any order, each once and under one name: `DALL·E` is `DALL-E`, `Firefly` is `Adobe Firefly`, `Gemini` is `Google Gemini`, `gpt-image` and `GPT-4o` are `OpenAI`, `RunwayML` is `Runway`. They are the known generators named in a software field (one per value: the first product, or the vendor `OpenAI` when it names no product) or in IPTC AI System Used (all of them), and the tool names, not the phrases, among the AI mentions; at most 32, the first in byte order. It is separate from `tool`, the first software value that is not blank, which may be an editor. It is written only when there are some: without the key, a Detector must report none.

`skipped_text` lists the free-text fields that could not be read and were skipped, and the PNG chunks skipped for a wrong CRC, in any order, each once with its `container` and `field` (ADR 0016). For an XMP chunk, a raw profile, `eXIf` and `Software`, `field` is the chunk's keyword, or its type when it has none, and `container` is the one it would have held (ADR 0008, last amendment). It is written only when there are some: without the key, a Detector must report none.

## Assumed signature (input)

A case may carry an `assume` object, an **input** and not part of the result: what a Signature verifier (`c2patool`) would have said about the file's C2PA manifest (ADR 0015).

```json
"assume": {
    "signature_state": "invalid",
    "ingredient_failure": false
}
```

`signature_state` is `valid`, `untrusted` or `invalid`, judged on the active manifest alone; `ingredient_failure` is `true` only beside `valid` or `untrusted`. A Detector passes such a case when its result, with that check applied, equals the expected one: the Signals stay, and the status is drawn again from them. With `invalid`, C2PA Signals decide nothing: a source outside C2PA giving `generated` or `edited` stands, otherwise the status is `review` (ADR 0007). With an ingredient failure, every Signal from an ingredient gives `review` at most. An `error` or `unsupported` status never changes, and a file without an embedded store is never verified. Cases without `assume` are checked as the Detector gives them.

Byte lengths count UTF-8 bytes, not characters or UTF-16 code units: a cut that would split a character drops that whole character, so the result can be a few bytes shorter than the limit. The values are the stored vocabulary of the plugin, not class names. A Detector passes a case when every key but `file`, `description` and `assume` is equal, Signals compared as an unordered list. The cases assume the default lists of known generator names and of AI mentions, with no filter applied.

## Cases too large for the corpus

A Detector must also give these results, on files its own tests build:

- **An uncompressed raw profile at its cap.** A PNG with one `tEXt` chunk, keyword `Raw profile type xmp`: a line break, `xmp`, a line break, `4194304`, a line break, then in hex, without line breaks, an XMP packet declaring `trainedAlgorithmicMedia` padded with spaces to exactly 4 MiB (4,194,304 bytes; about 8.4 MB of PNG). It is `generated`, with no error: the caps are on the decoded bytes, compressed or not (`png/raw-profile-xmp-at-cap` is the compressed one). With one byte more, length included, it is `error`, as `png/raw-profile-xmp-over-cap`.
- **A raw profile longer than what is read from one file.** An uncompressed `Raw profile type iptc` chunk of more than 12 MiB, then an `iTXt` XMP packet of 1.5 MiB declaring `trainedAlgorithmicMedia`: `generated`, with `partial_read`. The chunk is refused by its length and uses up none of the 12 MiB.
- **A PNG chunk over its cap.** An `eXIf` chunk of 1 MiB and one byte (1,048,577 bytes), or a `caBX` chunk of 4 MiB and one byte (4,194,305 bytes), then an `iTXt` XMP packet declaring `trainedAlgorithmicMedia`: `generated`, with `partial_read`. With `caBX`, C2PA presence is `embedded` and not readable. The chunk spoils only itself, as `png/damage-exif-past-total` and `png/damage-c2pa-past-total`.
- **A JPEG, WebP or ISOBMFF payload over its cap.** 130 APP1 EXIF segments, each a small sound TIFF padded with NULs to 65,000 bytes, then an XMP segment declaring `trainedAlgorithmicMedia`; a WebP `C2PA` chunk of 4 MiB and one byte (4,194,305 bytes), then an `XMP ` chunk declaring it; or a top-level ISOBMFF `meta` box of 4 MiB and one byte, then a `meta` box with that XMP as an item in its `idat`: `generated`, with `partial_read`; with the `C2PA` chunk, C2PA presence is `embedded` and not readable. The 130th EXIF would pass the 8 MiB of metadata kept from one file, and the walk goes on past it, as past the chunk and the box: each spoils only itself (ADR 0008), as `jpeg/damage-payload-count-then-comment`, `webp/damage-payload-count-then-c2pa` and `avif/damage-meta-then-c2pa`.
- **A JPEG payload refused for the 8 MiB.** A main XMP packet naming an Extended XMP, the Extended XMP (one chunk, declaring `trainedAlgorithmicMedia`), then 130 APP1 EXIF segments, each a small sound TIFF padded with NULs to 65,000 bytes: `generated`, with `partial_read`. The 130th EXIF would pass the 8 MiB of metadata kept from one file; it is refused and not counted, so the Extended XMP, joined after the walk, still fits.

## Regenerating

The cases are defined in `tests/php/Fixtures/CorpusCases.php`, built with the plugin's fixture builders, and written by `composer corpus` (`bin/build-corpus.php`). Commit the written files; the tests only read them. Every image is generated by that code, except five small PNGs that ImageMagick wrote, kept there in base64: three from an image built by that code (`png/raw-profile-xmp`, `png/raw-profile-iptc-from-png`, `png/raw-profile-iptc-from-jpeg`) and two from a blank image whose XMP ExifTool wrote (`png/property-source-type`, `png/property-fields`): no third-party sample file is ever added.

## License

The corpus (this directory) is licensed under the MIT License, see `LICENSE`, so other implementations can reuse it; the rest of the repository stays GPL-2.0-or-later.
