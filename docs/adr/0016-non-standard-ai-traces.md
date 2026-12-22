# AI traces outside IPTC and C2PA: structured ones can decide, free text only asks for a review

Status: accepted (grilling of 2026-12-18), for 1.1.0 with Rules version 1.1; not implemented yet. Until then ADR 0007 and ADR 0008 describe the code as it is.

Many tools declare AI use outside Digital Source Type and C2PA, so files that plainly say it end as `no_marker`. From Rules version 1.1 the Detector also reads the traces below. The line is drawn by **structure**: a machine-written, recognisable structure may give `generated`; a name or a phrase that a person could have typed gives `review` at most.

| Trace | Gives |
|---|---|
| Generation parameters in EXIF, only with a recognisable structure (`Steps:` together with `Seed:`, or ComfyUI's or NovelAI's JSON) | `generated`, medium confidence |
| Generation parameters in PNG text: the current keywords, plus InvokeAI's and NovelAI's own | `generated`, medium confidence |
| AIGC label (GB 45438-2025) | `generated`, medium confidence, when it states generated content with certainty; `review` when uncertain or unreadable |
| IPTC AI fields (AI system used, prompt) filled in | `review`: they say AI was used, not whether the image was generated or edited |
| Known generator in a software field, with a longer built-in list | `review` |
| AI mention in free text (description, title, credit, instructions, comments) | `review` |
| Prompt writer's name alone, watermark declared in a C2PA manifest, Remote manifest reference | Nothing: information only (ADR 0010 stands) |

**Precedence**, replacing the ladder of ADR 0007, from the highest: Digital Source Type in the C2PA active manifest > Digital Source Type in XMP > a certain AIGC label > generation parameters (PNG or EXIF) > C2PA ingredients > IPTC AI fields and an uncertain AIGC label > known generator in a software field > AI mention in free text. An uncertain AIGC label sits low so that its `review` cannot hide parameters that give `generated`. As in ADR 0007, only Signals that indicate AI compete: `digitalCapture` beside a filled-in AI system field gives `review`.

**PNG keeps its lighter test**: a non-blank `parameters` chunk is enough, because that keyword belongs to these tools, while EXIF `UserComment` is a general field. The evidence asked for differs, the outcome does not.

**Two lists of names.** Software fields give context, so ambiguous names (FLUX, Runway, Kling, Gemini, Firefly, Recraft, Seedream, Grok) are added there, under the existing filter. Free text matches only unambiguous names (Midjourney, Stable Diffusion, DALL-E/DALL·E, ChatGPT, ComfyUI, Automatic1111, InvokeAI, NovelAI, Adobe Firefly, Leonardo.Ai, Google Gemini), under a filter of its own: "imagen" is Spanish for "image", and Gemini, Runway or Leonardo are ordinary words and names. Free text also matches a short, filterable list of English and Italian phrases ("AI generated", "generata con IA"). A phrase immediately negated ("not AI generated") is ignored: no Marker, and no proof of `not_ai`.

**Reading and privacy.** `Steps:` and `Seed:` come after the prompt, so the 64-byte head of ADR 0008 is not enough in EXIF: such text is read into memory up to 64 KiB. It is never stored or shown. A Signal keeps only the field and the name or phrase matched, never the prompt or the surrounding text.

**Damage in free text is not damage to the file.** Text over the cap is read up to it, and unreadable text is skipped and noted in the technical details; otherwise reading more fields would turn files that are readable today into `error`. Damage to the file's structure still follows ADR 0008.

**Amendment: generation parameters (#47, Rules version 1.1).** The research (`docs/research/non-standard-ai-traces.md`, §3–5) settles the shapes:

- **EXIF** `UserComment` counts with the A1111 infotext line (a line starting with `Steps:` and a number, with `Seed:` and a number on the same line) or with NovelAI's JSON settings (an object with `steps` and `seed`, or `signed_hash`), which NovelAI writes there in WebP. Its character code is read from its first 8 bytes: `UNICODE` is UTF-16, by its byte order mark, then the file's byte order, then the other; `ASCII`, `JIS` and undefined are tested as they are, since the shapes are ASCII. ComfyUI writes no `UserComment` but `prompt:` and `workflow:` followed by a JSON object in IFD0 `Model`, `Make` and the tags below (`ImageDescription`, `DocumentName`). The Signal is the field's name, in the `exif` container.
- **PNG**: InvokeAI's own keywords (`invokeai_metadata`, `invokeai_workflow`, `invokeai_graph`, `invokeai`, `sd-metadata`) count with a JSON object, and its legacy `Dream`/`dream` with an `-S` seed switch, all on ADR 0008's 64-byte head (research §5); since `Dream`'s `-S` follows the prompt, only short prompts are recognised. NovelAI uses general keywords, so its `Comment` counts only when it holds the JSON settings above **and** `Software` is exactly `NovelAI`. `parameters`, `prompt` and `workflow` keep their test.
- **NovelAI's `Comment` is read up to 64 KiB**, like EXIF text, instead of the 64-byte head: an extension of this ADR to that one PNG keyword, confirmed by the owner on 2026-12-21. A damaged `Comment` (bad CRC, corrupt zlib) is skipped, never an error.
- **Past the cap** a value cannot parse as JSON, so it passes on its keys in the bytes read: `prompt:{` with `"class_type"` for ComfyUI, `"steps"` and `"seed"` (or `"signed_hash"`) for NovelAI. The infotext line comes after the prompt, so a prompt longer than the cap hides it: no Signal. Values under the cap must parse whole.
- An entry whose value lies outside the TIFF block is structural damage (ADR 0008), not unreadable free text.

**Amendment: IPTC AI fields (#50, Rules version 1.1).** The research (§2) settles the fields: IPTC 2025.1 adds `AISystemUsed`, `AISystemVersionUsed`, `AIPromptInformation` and `AIPromptWriterName` to the existing IPTC Extension namespace, in XMP only.

- They are matched by namespace URI and local name, case-sensitive, never by prefix, wherever the XMP parser already looks (attribute, element text, `rdf:Alt`/`rdf:Bag`/`rdf:Seq` items), in the main packet and in Extended XMP. A field counts as filled in when one of its values is not blank.
- `AISystemUsed` or `AIPromptInformation` filled in gives an `iptc_ai_field` Signal: `review`, low confidence, ranked below C2PA ingredients and above a known generator. `AIPromptWriterName` and `AISystemVersionUsed` give an `iptc_ai_information` Signal, information only like a C2PA AI disclosure: the version names no system, so it carries no AI claim of its own (research's proposal, confirmed by the owner on 2026-12-21).
- A Signal's value is the field's local name, never its text: the prompt is dropped while the XMP is read, and so is the prompt writer's name. The system's name is only compared with the list for software fields (the field names an AI system, so ambiguous names count there), and just the names matched are kept, as AI tools (#56, ADR 0017).

**Amendment: AI mentions (#49, Rules version 1.1).** What counts as free text, a match and a negation:

- **Fields.** XMP `dc:description`, `dc:title`, `photoshop:Headline`, `photoshop:Credit`, `photoshop:Instructions`, `tiff:ImageDescription`, `exif:UserComment`; IPTC 2:05, 2:40, 2:105, 2:110, 2:120; EXIF `ImageDescription`, `DocumentName`, `UserComment` and Windows' `XPTitle`, `XPComment`, `XPSubject`; PNG `Title`, `Description`, `Comment` in any letter case; JPEG comments (COM), a new container, `jpeg_comment`. Authors, copyright and keywords are left out. A field recognised by its shape as generation parameters, or as NovelAI's settings, is machine-written and is not read as free text.
- **Match.** Whole words, ignoring case; a space in an entry also stands for hyphens and line breaks. Text that is not UTF-8 is read as Latin-1. The Italian phrases are every combination of *generat-, creat-, modificat-* in the four genders and numbers with *con* or *dall'* and *AI, IA, intelligenza artificiale*, the article after *con* being optional. After a phrase ending in "by AI" or "dall'AI", "Ai" before a capitalised word on the same line is a person's name ("made by Ai Weiwei") and does not match. The filters are `aimi_ai_mention_names` and `aimi_ai_mention_phrases`.
- **Negation**, for phrases only: *not, non, no, never, without, …n't, senza, mai* right before the phrase on the same line, with at most three articles or forms of "to be" between ("not an AI generated image", "non è stata generata con IA"). Punctuation, a dash between spaces or any other word ends it. A doubtful case stays a mention: a needless Review costs less than a missed one. A negated tool name still counts.
- **Signal.** `ai_mention`, low confidence, on the lowest step of the ladder. Its value is the entry of the list, never the file's own text, and the field's name is kept beside it (`field`). At most 16 per file, one per field and entry.
- **Skipped text.** A free-text field that cannot be read (bad CRC, corrupt or truncated zlib, an EXIF value that is not text or, for the tags below, lies outside the TIFF block) is listed by container and field in the Detection result (`skipped_text`) and changes no status. At most 32 PNG text chunks and JPEG comments are read as free text, and any more are listed there too, so free text never uses up the caps of the other metadata. Each field is listed once.
- **False EXIF offsets.** The generation-parameters amendment calls a value outside the TIFF block structural damage, because there it could hide a `generated`. That stays true of `UserComment`, of the ASCII tags ComfyUI writes into, of the header and of the directories. It does not apply to a tag read only for AI mentions (`XPTitle`, `XPComment`, `XPSubject`, and `ImageDescription` or `DocumentName` of another text type): it is skipped and listed, since the weakest source must not hide the stronger ones or turn a file readable before into `error`.
- **Memory.** Each text is searched as its container is parsed, and only the matches are kept. One cap of 2 MiB per file, counted in bytes as stored and at most 64 KiB per text, covers all of them, in this order: PNG text and JPEG comments, XMP, EXIF, IPTC. A text that does not fit what is left is listed as skipped.

**Amendment: more Known generators (#98, Rules version 1.1).** `OpenAI` and `SD.Next` join the list for software fields, each confirmed by a source that shows it there (`docs/research/ai-generator-metadata-names.md`). `OpenAI` is an AI tool of its own, not ChatGPT: the claim generator "OpenAI Media Service API" does not say which product made the image. The list for free text does not change. Names without such a source, generic libraries ("Google C2PA Core Generator Library", which also signs steps without AI) and editors stay out.

**Open until the primary sources are read**: the exact field names of the AIGC label. If the sources do not settle which AIGC values state generated content with certainty, the AIGC label gives `review` at most.

## Considered options

- **Every non-standard trace gives `review` at most**: simpler, but it contradicts the PNG rule already in force and sends files with full generation parameters to a person for nothing.
- **One list of names for every field**: simpler, but it either misses real tools in software fields or raises false alarms in captions.
- **Reading watermarks in the pixels (Adobe TrustMark)**: about 240 MB of models and a native runtime, unfit for a WordPress plugin. It may suit the standalone tool (ADR 0014).
- **`.c2pa` sidecar files, fetching remote manifests, IPTC metadata copied inside a C2PA manifest**: left out of 1.1.0; the last may return if real files declare AI only there.
