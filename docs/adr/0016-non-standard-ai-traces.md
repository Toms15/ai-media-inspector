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
- A Signal's value is the field's local name, never its text: the prompt is dropped while the XMP is read, and so are the system's and the prompt writer's names.

**Open until the primary sources are read**: the exact field names of the AIGC label, the IPTC AI fields, InvokeAI and NovelAI, and where ComfyUI writes in EXIF. If the sources do not settle which AIGC values state generated content with certainty, the AIGC label gives `review` at most.

## Considered options

- **Every non-standard trace gives `review` at most**: simpler, but it contradicts the PNG rule already in force and sends files with full generation parameters to a person for nothing.
- **One list of names for every field**: simpler, but it either misses real tools in software fields or raises false alarms in captions.
- **Reading watermarks in the pixels (Adobe TrustMark)**: about 240 MB of models and a native runtime, unfit for a WordPress plugin. It may suit the standalone tool (ADR 0014).
- **`.c2pa` sidecar files, fetching remote manifests, IPTC metadata copied inside a C2PA manifest**: left out of 1.1.0; the last may return if real files declare AI only there.
