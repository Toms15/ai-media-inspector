# IPTC Digital Source Type: vocabulary, XMP form, C2PA usage

Research for the detector (issue #1, signal 1). All sources accessed 2026-12-15; see [Sources](#sources).
Vocabulary snapshot: IPTC Digital Source Type NewsCodes, `dateReleased` 2024-10-23 [S1].

> **Impact on decisions in #1**
>
> - **Confirmed.** `trainedAlgorithmicMedia` means "Created using Generative AI" → `generated`. `compositeWithTrainedAlgorithmicMedia` means "Edited using Generative AI" → `edited`. `algorithmicMedia` is "not based on any sampled training data", so it is **not** generative AI. [S1]
> - **Addition: `compositeSynthetic`** ("Composite including generative AI elements") is a positive AI signal. IPTC's own AI guidance lists it **next to** `trainedAlgorithmicMedia` as the value to set on AI-generated images [S3]. Proposed mapping: `edited`. Alternative: `generated` (see Open questions).
> - **Addition: two values say "may be AI".** `composite` ("any of which may or may not be generative AI") and `virtualRecording` ("based on Generative AI and/or captured elements") → proposed `review` [S1]. The research brief listed `virtualRecording` as "not generative AI", but the vocabulary contradicts that.
> - **Addition: C2PA's own values.** `http://c2pa.org/digitalsourcetype/trainedAlgorithmicData` (generative output in a *data* format) → `generated` if ever found on an image. `http://c2pa.org/digitalsourcetype/empty` → no AI signal. [S5 §16.4.1.4.5]
> - **Refinement for C2PA.** `digitalSourceType` is not limited to `c2pa.created`. It can appear on any action, on an action *template* (which can apply to every action), and since spec 2.4 on an ingredient assertion [S5 §16.4.1.4.5, §16.4.1.6.1, §16.5.13.3, §16.4.1.12.1]. Decision 1 in #1 ("AI signal only in ingredients → `review`") must also cover values found in ingredient assertions.
> - **No conflict with the "never not_ai" rule.** Non-AI values (e.g. `digitalCapture`) must map to `no_marker`, never to `not_ai`. They are a claim by the tool that wrote them, not a human declaration (see the ground rules in `CLAUDE.md`).

---

## 1. Current vocabulary values

Scheme URI: `http://cv.iptc.org/newscodes/digitalsourcetype/`, scheme alias (QCode prefix) `digsrctype`, scheme definition "Indicates from which source a digital image was created." [S1]. The table lists all 20 concepts in the machine-readable vocabulary (17 current, 3 retired), in IPTC's order. Labels and definitions are quoted verbatim from the en-GB JSON [S1]. Every URI is `http://cv.iptc.org/newscodes/digitalsourcetype/<code>`.

| # | Code | English label | Definition (verbatim) | Status |
|---|------|---------------|-----------------------|--------|
| 1 | `digitalCapture` | Digital capture sampled from real life | "The media was captured from a real-life source using a digital camera or digital recording device" | current |
| 2 | `computationalCapture` | Multi-frame computational capture sampled from real life | "The media is the result of capturing multiple frames from a real-life source using a digital camera or digital recording device, then automatically merging them into a single frame using digital signal processing techniques and/or non-generative AI. Includes High Dynamic Range (HDR) processing common in smartphone camera apps." | current (added 2024-09-17) |
| 3 | `negativeFilm` | Digitised from a transparent negative | "The media was digitised from a negative on film or other transparent medium" | current |
| 4 | `positiveFilm` | Digitised from a transparent positive | "The media was digitised from a positive on a transparency or other transparent medium" | current |
| 5 | `print` | Digitised from a non-transparent medium | "The media was digitised from a non-transparent medium such as a photographic print" | current |
| 6 | `minorHumanEdits` | Original media with minor human edits | "Minor augmentation or correction by a human, such as a digitally-retouched photo used in a magazine" | **retired 2024-09-17**, note: "Retired. Use "humanEdits" instead." |
| 7 | `humanEdits` | Human-edited media | "Augmentation, correction or enhancement by one or more humans using non-generative tools" | current (added 2024-09-17) |
| 8 | `compositeWithTrainedAlgorithmicMedia` | Edited using Generative AI | "Augmentation, correction or enhancement using a Generative AI model, such as with inpainting or outpainting operations" | current (added 2023-07-26) |
| 9 | `algorithmicallyEnhanced` | Algorithmically-altered media | "Modification or correction by algorithm without changing the main content of the media, initiated or configured by a human, such as sharpening or applying noise reduction" | current (modified 2024-10-23) |
| 10 | `softwareImage` | Created by software | "The digital image was created by computer software" | **retired 2022-06-14**, note: "Retired in June 2022. Use more specific terms instead." |
| 11 | `digitalArt` | Digital art | "Media created by a human using digital tools" | **retired 2024-09-17**, note: "Retired. Use "digitalCreation" instead." |
| 12 | `digitalCreation` | Digital creation | "Media created by a human using non-generative tools" | current (added 2024-09-17) |
| 13 | `dataDrivenMedia` | Data-driven media | "Digital media representation of data via human programming or creativity" | current |
| 14 | `trainedAlgorithmicMedia` | Created using Generative AI | "Digital media created algorithmically using an Artificial Intelligence model trained on captured content" | current (modified 2024-10-23) |
| 15 | `algorithmicMedia` | Pure algorithmic media | "Media created purely by an algorithm not based on any sampled training data, e.g. an image created by software using a mathematical formula" | current |
| 16 | `screenCapture` | Screen capture | "A capture of the contents of the screen of a computer or mobile device" | current (added 2024-09-17) |
| 17 | `virtualRecording` | Virtual event recording | "Live recording of virtual event based on Generative AI and/or captured elements" | current |
| 18 | `composite` | Composite of elements | "Mix or composite of several elements, any of which may or may not be generative AI" | current (added 2024-09-17) |
| 19 | `compositeCapture` | Composite of captured elements | "Mix or composite of several elements that are all captures of real life" | current |
| 20 | `compositeSynthetic` | Composite including generative AI elements | "Mix or composite of several elements, at least one of which is Generative AI" | current |

Retired concepts stay in the vocabulary with a `retired` date [S1], so files written before a retirement still carry them.

Notes:
- The IPTC User Guide gives a different retirement note for `softwareImage`: "RETIRED. Use trainedAlgorithmicMedia or algorithmicMedia instead." It also labels `digitalCapture` "Original digital capture sampled from real life" [S3]. The CV server [S1] is authoritative; the user guide is explanatory.
- The user guide example for `algorithmicallyEnhanced` is a photo altered with a "denoise" feature "(which may or may not use Generative AI to perform the alteration)" [S3]. This matters for classification (below).
- Codes are case-sensitive on the server: `.../trainedAlgorithmicMedia` returns 200, `.../trainedalgorithmicmedia` returns 404 (observed 2026-12-15 against [S1]).

## 2. Classification for the plugin

Plugin statuses: `generated`, `edited`, `review`, `no_marker` (issue #1). "Not generative AI" below means *this value is not an AI marker* → `no_marker`, never `not_ai`.

### Generated by AI → `generated`

| Value | Evidence |
|---|---|
| `trainedAlgorithmicMedia` | Label "Created using Generative AI"; "created algorithmically using an Artificial Intelligence model trained on captured content" [S1]. IPTC guidance: AI-generated images "should be set to the URI value http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia or …compositeSynthetic" [S3]. C2PA uses it for a video generated from a text prompt [S5 §16.4.1.2]. |
| `http://c2pa.org/digitalsourcetype/trainedAlgorithmicData` (C2PA only) | "Data that is the result of algorithmically using a model derived from sampled content and data. Differs from …trainedAlgorithmicMedia in that the result isn't a media type (e.g., image or video) but is a data format" [S5 §16.4.1.4.5]. Unexpected on an image, but generative by definition. |
| `c2pa.trainedAlgorithmicData` (C2PA, deprecated bare form) | Replaced by the URI above, listed as DEPRECATED in the spec's deprecation table and version history [S5 Appendix F, F.4 2.2]. Accept for old manifests. |

### Edited / composited with AI → `edited`

| Value | Evidence |
|---|---|
| `compositeWithTrainedAlgorithmicMedia` | Label "Edited using Generative AI"; "Augmentation, correction or enhancement using a Generative AI model, such as with inpainting or outpainting operations" [S1]; user-guide example "A photo augmented using a generative tool such as Generative Fill" [S3]. |
| `compositeSynthetic` | Label "Composite including generative AI elements"; "Mix or composite of several elements, at least one of which is Generative AI" [S1]. Image example: a Photoshop composite where "at least one of which was created or edited by Generative AI" [S3]. **Not in the #1 spec**: AI is certain, but the share of AI content is not. `edited` is the conservative choice; IPTC's guidance treats it as acceptable for "AI-generated images" [S3]. |

### Ambiguous (may or may not be AI) → `review`

| Value | Evidence |
|---|---|
| `composite` | "Mix or composite of several elements, any of which may or may not be generative AI" [S1]; example "A collage of images of unknown origin" [S3]. |
| `virtualRecording` | "Live recording of virtual event based on Generative AI and/or captured elements" [S1]; examples include a Zoom meeting screenshot and a video-game recording [S3]. Mostly non-AI in practice, but the definition explicitly allows GenAI. |

### NOT generative AI (no AI marker) → `no_marker`

| Value | Supporting phrase [S1] |
|---|---|
| `digitalCapture` | "captured from a real-life source using a digital camera" |
| `computationalCapture` | "…digital signal processing techniques and/or **non-generative AI**" |
| `negativeFilm`, `positiveFilm`, `print` | "digitised from …" |
| `screenCapture` | "A capture of the contents of the screen" |
| `compositeCapture` | "several elements that are **all captures of real life**" |
| `humanEdits` | "by one or more humans using **non-generative tools**" |
| `minorHumanEdits` (retired) | "Minor augmentation or correction by a human" |
| `digitalCreation` | "created by a human using **non-generative tools**" |
| `digitalArt` (retired) | "created by a human using digital tools" (replaced by `digitalCreation`) |
| `dataDrivenMedia` | "representation of data via human programming or creativity" |
| `algorithmicMedia` | "**not based on any sampled training data**, e.g. … a mathematical formula" |
| `algorithmicallyEnhanced` | "without changing the main content of the media … such as sharpening or applying noise reduction". The user-guide example adds that the denoise tool "may or may not use Generative AI" [S3]. The definition rules out content change, so this is not an AI-content marker. See Open questions. |
| `http://c2pa.org/digitalsourcetype/empty` (C2PA only) | "Media whose digital content is effectively empty, such as a blank canvas" [S5 §16.4.1.4.5] |
| `softwareImage` (retired) **(proposed)** | "The digital image was created by computer software" [S1]. The user guide says to use "trainedAlgorithmicMedia or algorithmicMedia instead" [S3], so the old term covers both AI and non-AI. Proposed `no_marker` rather than `review`: the term was retired in June 2022, carries no AI claim, and appears as a test value in IPTC's own reference images [S4]. See Open questions. |

**Verdict on the #1 mapping:** the vocabulary confirms all three stated rules. Extend the mapping with `compositeSynthetic` → `edited`, `composite` and `virtualRecording` → `review`, the C2PA values above, and an unknown-value rule (below).

**Unknown values.** The vocabulary changes over time (updated 2022 and 2024 [S3]), and C2PA allows "one of the terms defined by the IPTC or a C2PA specific value" [S5 §16.4.1.4.5]. Recommendation: an unrecognised value under the IPTC or C2PA namespace becomes `no_marker`, with the raw value stored and shown in technical details. A filter could let site owners map new codes.

## 3. In XMP

### Property

| Item | Value | Source |
|---|---|---|
| Property | `Iptc4xmpExt:DigitalSourceType` | [S2 §11.13] |
| Namespace URI | `http://iptc.org/std/Iptc4xmpExt/2008-02-29/` (preferred prefix `Iptc4xmpExt`) | [S2 §10] |
| XMP value type | `URI <External>`; basic data type "CV-code", cardinality 0..1 | [S2 §11.13] |
| JSON form | `digitalSourceType` `[string/uri/]` | [S2 §11.13]; TechReference: `"datatype": "string", "dataformat": "uri", "propoccurrence": "single"` [S2b] |
| CV | "Required: Digital Source Type NewsCodes" | [S2 §11.13] |
| Added | "Added by v 1.1 (2009)" | [S2 §11.13] |

The value is the **full term URI**, not the short code. The user guide states: "Be aware that the identifier of a term must be applied to the Digital Source Type field", and every example is a full `http://cv.iptc.org/...` URI [S3]. The XMP property exists only in XMP (no IIM dataset) [S3].

### Optional AI system name

IPTC Photo Metadata Standard 2025.1 adds `Iptc4xmpExt:AISystemUsed`, a text property with cardinality 0..1. It records the AI engine or model used to generate the image; examples in IPTC's specification include ChatGPT DALL-E, Google Gemini and ChatGPT [S7 §11.4]. It is independent of Digital Source Type and is written only when the editor supplies a known name. Do not put the tool name into `xmp:CreatorTool`, which describes software used to create or edit the file.

### Serializations seen in IPTC reference files

IPTC's own reference images [S4] show both RDF forms, each with the full `http://` URI.

Element form (IPTC-PhotometadataRef-Std2025.1.jpg, excerpt):

```xml
<Iptc4xmpExt:DigitalSourceType>http://cv.iptc.org/newscodes/digitalsourcetype/softwareImage</Iptc4xmpExt:DigitalSourceType>
```

Attribute form on `rdf:Description` (IPTC-PhotometadataRef-Std2010.jpg, excerpt):

```xml
<rdf:Description rdf:about="" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"
    Iptc4xmpExt:DigitalSourceType="http://cv.iptc.org/newscodes/digitalsourcetype/softwareImage"/>
```

(The `rdf:Description` wrapper is shortened; the attribute is quoted verbatim.)

A third RDF form, `<Iptc4xmpExt:DigitalSourceType rdf:resource="http://…"/>`, is valid RDF for a URI-valued property. None of the fetched IPTC sources show it. Accepting it is cheap (see Open questions).

The same property also appears as a JSON-LD key inside a C2PA `c2pa.metadata` assertion, e.g. `"Iptc4xmpExt:DigitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/digitalCapture"` [S5 §16.6.8.3]. `Iptc4xmpExt:DigitalSourceType` is one of the IPTC Extension properties that assertion supports [S5 Appendix C.2.3].

### Legacy form (2008)

The 2008 specification defined a different property, **"Digital Source File Type"** [S6, p. 32–33]:
- XMP: namespace `Iptc4xmpExt`, property id `DigitalSourcefileType` (note the lower-case `f`), XMP Value Type URI.
- CV: `http://cv.iptc.org/newscodes/digitalsourcefiletype/` with values "Scan from film {scanfilm}, scan from transparency (including slide) {scantransparancy}, scan from print {scanprint}, camera raw {cameraraw}, camera tiff {cameratiff}, camera jpeg {camerajpeg}" (spelling as in source).

None of these values concerns AI. The current property was "Added by v 1.1 (2009)" [S2]. **Guidance:** do not treat `DigitalSourcefileType` as an AI signal. At most, record it as raw metadata.

### Parser guidance (XMP)

1. Find the property by **namespace URI + local name** (`http://iptc.org/std/Iptc4xmpExt/2008-02-29/` + `DigitalSourceType`), never by prefix. Accept it as element text, as an attribute on `rdf:Description`, and as `rdf:resource`.
2. Normalise the value: trim whitespace. Accept these forms, in order of conformance:
   - `http://cv.iptc.org/newscodes/digitalsourcetype/<code>` (canonical [S1][S3]);
   - `https://cv.iptc.org/newscodes/digitalsourcetype/<code>`. The server resolves both schemes, and C2PA's CDDL comments cite the vocabulary as `https://cv.iptc.org/newscodes/digitalsourcetype/` [S5 §16.4.1.14], so writers may emit https;
   - an optional single trailing `/` after the code (the server answers 200 for it);
   - the QCode `digsrctype:<code>` [S1] and the bare `<code>`. These are non-conformant but unambiguous; accept them and flag them as non-canonical in technical details.
3. Compare the host case-insensitively. For the code, an exact (case-sensitive) match is canonical [S1]. A case-insensitive fallback is safe because no two codes differ only by case; flag it as non-canonical.
4. Cardinality is 0..1 [S2]. If a malformed file carries several values (e.g. an `rdf:Bag`), evaluate each one and keep the strongest AI status. Store all of them.
5. Cap the value length before matching. C2PA bounds it by `max-tstr-length` [S5]; a few hundred bytes is ample for XMP. Never dereference the URI (no network).
6. Map `http://c2pa.org/digitalsourcetype/<code>` with the same normaliser (C2PA values may be copied into XMP by tools).

## 4. In C2PA manifests

Spec: C2PA Technical Specification 2.5 (latest listed, October 2026) [S5]. Version 2.2 [S5b] has the same rules under different section numbers (18.14.x). Differences are noted below.

### Where `digitalSourceType` can appear

| Location | Rule | Source |
|---|---|---|
| Action in `c2pa.actions.v2` (and deprecated v1 `c2pa.actions`) | "An action may include a digitalSourceType key, whose value shall be one of the terms defined by the IPTC or a C2PA specific value". Defined in `action-common-map-v2` and in the v1 action map as `? "digitalSourceType": tstr .size (1..max-tstr-length)` | [S5 §16.4.1.4.5, §16.4.1.14] |
| `c2pa.created` action | **Mandatory**: "For all assets, a corresponding digitalSourceType field, with an appropriate value, shall be recorded with the c2pa.created action". `c2pa.created` must be the first action of the first actions assertion for assets created de novo, and a manifest has at most one `c2pa.created`/`c2pa.opened`. | [S5 §16.4.1.2] |
| `c2pa.opened` action | "No digitalSourceType field is required in conjunction with a c2pa.opened action." | [S5 §16.4.1.2] |
| Other actions (`c2pa.placed`, `c2pa.edited`, custom `com.*`) | Allowed (the field is on every action). Generative AI inputs "can be referenced from a c2pa.placed or c2pa.created action". | [S5 §16.4.1.4.5] |
| Action **templates** (`templates` array, v2) | Templates carry the same common fields. The spec's examples put `digitalSourceType` on a template: `compositeSynthetic` on custom action `com.joesphoto.filter`, and `humanEdits` on template `"action": "*"`. In v2, "an action may … be derived from an element in the templates array with the same action name". | [S5 §16.4.1.1, §16.4.1.6.1] |
| Ingredient assertion (`c2pa.ingredient.v3`) | When the ingredient has **no** `activeManifest`, the assertion "may include a digitalSourceType key, whose value shall be one of those allowed for the corresponding action field". It "shall not contain both an activeManifest and a digitalSourceType key", or validation fails with `assertion.ingredient.malformed`. Added in 2.4. | [S5 §16.5.13.3, §16.4.1.12.1, Appendix F.2; §16.5.12 only cross-references the "shall not contain both" rule] |
| `c2pa.metadata` assertion | `Iptc4xmpExt:DigitalSourceType` as a JSON-LD key (the XMP property, not the action field). | [S5 §16.6.8.3, App. C.2.3] |

### Value form

Always the full URI string, e.g. `"digitalSourceType": "http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia"` in the spec's "Example of an action for Generative AI" [S5 §16.4.1.4.5, Example 5]. C2PA-specific values are `http://c2pa.org/digitalsourcetype/empty` and `http://c2pa.org/digitalsourcetype/trainedAlgorithmicData` (both introduced in 2.2, replacing the bare `c2pa.trainedAlgorithmicData`) [S5 §16.4.1.4.5, Appendix F.4]. Use the same normaliser as for XMP.

### Version differences worth knowing

- In 2.2, the "Emily's Mobile Poster Maker" example has a `c2pa.created` action "and no digitalSourceType field". In 2.5 the same example uses `http://c2pa.org/digitalsourcetype/empty` [S5b §18.14.2 vs S5 §16.4.1.2]. Older manifests may therefore have `c2pa.created` without the field. Treat that as no signal, not as an error.
- 2.2 allows the mandatory actions assertion in `created_assertions` or `gathered_assertions`; later versions require `created_assertions` [S5b §18.14.2; S5 Appendix F].
- 2.5 describes a `c2pa.ai-disclosure` assertion that complements `digitalSourceType`. Its table pairs `trainedAlgorithmicMedia` with `fully_autonomous`/`prompt_guided`, and `compositeWithTrainedAlgorithmicMedia` with `human_validated` [S5 §16.8.2.3]. This supports the generated/edited split. The plugin does not need to read the assertion for 1.0.

### Implementation guidance (C2PA)

- For the **active manifest**, collect `digitalSourceType` from: the `c2pa.created` action; every other action; every template (a template with `"action": "*"` applies to all actions); and `c2pa.metadata`. The asset's status is the strongest AI status among those values (generated > edited > review > none).
- Values found only in **ingredient** assertions, or in ingredients' own manifests, describe inputs, not the asset. Per decision 1 in #1, they yield `review`.
- An action whose `digitalSourceType` is AI-positive but which is not `c2pa.created` is the typical "edited with AI" case. A custom filter with `compositeSynthetic` is an example [S5 §16.4.1.6.1].

## Open questions

1. **`compositeSynthetic`: `edited` or `generated`?** IPTC recommends it alongside `trainedAlgorithmicMedia` for "AI-generated images" [S3], but the definition only guarantees that *at least one* element is GenAI [S1]. Proposed: `edited`. Needs a decision (ADR).
2. **`composite` and `virtualRecording` → `review`?** Both are explicitly "may be AI". `review` is correct by definition, but it may produce noisy reviews for video-game or Zoom screenshots. Alternative: `no_marker` plus a technical note.
3. **`softwareImage` (retired 2022): `review` or `no_marker`?** The user guide maps it to "trainedAlgorithmicMedia or algorithmicMedia" [S3], so it is ambiguous. Proposed: `no_marker`, keeping the raw value visible.
4. **`algorithmicallyEnhanced`**: the definition excludes content change [S1], but IPTC's own example concedes the tool "may or may not use Generative AI" [S3]. Proposed: `no_marker`. Revisit if users report AI denoise or upscale tools writing this value.
5. **`rdf:resource` form in XMP**: not shown in any IPTC source fetched. Verify against the XMP specification (ISO 16684-1, not fetched here) and against real files from major tools before relying on it. Accepting it is harmless.
6. **Precedence of `c2pa.metadata`'s `Iptc4xmpExt:DigitalSourceType` vs action `digitalSourceType`** inside the same manifest. #1 does not say. Proposed: actions win, and a conflict is shown in technical details.
7. **Mapping filter for future vocabulary terms**: whether to expose one (see "Unknown values").

## Sources

All accessed 2026-12-15.

- [S1] IPTC, Digital Source Type NewsCodes (CV), HTML and machine-readable JSON: <https://cv.iptc.org/newscodes/digitalsourcetype/> and <https://cv.iptc.org/newscodes/digitalsourcetype/?lang=en-GB&format=json>; single term JSON e.g. <https://cv.iptc.org/newscodes/digitalsourcetype/softwareImage?format=json>
- [S2] IPTC Photo Metadata Standard 2025.1 (rev 1, 2025-11-26), §10 "XMP Namespaces and Identifiers" and §11.13 "Digital Source Type": <https://www.iptc.org/std/photometadata/specification/IPTC-PhotoMetadata#digital-source-type>
- [S2b] IPTC Photo Metadata TechReference 2025.1 (JSON), entry `ipmd_top.digitalSourceType`: <https://iptc.org/std/photometadata/specification/iptc-pmd-techreference_2025.1.json>
- [S3] IPTC Photo Metadata User Guide, "Applying Metadata to AI-generated Images" and "Guidance for using Digital Source Type": <https://www.iptc.org/std/photometadata/documentation/userguide/#_applying_metadata_to_ai_generated_images>, <https://www.iptc.org/std/photometadata/documentation/userguide/#_guidance_for_using_digital_source_type>
- [S4] IPTC Photo Metadata reference images (embedded XMP inspected): <https://www.iptc.org/std/photometadata/examples/IPTC-PhotometadataRef-Std2025.1.jpg>, <https://www.iptc.org/std/photometadata/examples/IPTC-PhotometadataRef-Std2010.jpg> (index: <https://www.iptc.org/std/photometadata/examples/>)
- [S5] C2PA Technical Specification 2.5: <https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html>. Sections: §16.4.1 Actions (<…#_actions>), §16.4.1.2 Mandatory presence of at least one actions assertion, §16.4.1.4.5 Digital Source Type (<…#_digital_source_type>), §16.4.1.6.1 Templates, §16.4.1.12.1 Digital Source Type of ingredients (<…#_digital_source_type_2>), §16.4.1.14 Schema and Example, §16.5.12 Existing manifests (<…#_existing_manifests>), §16.5.13.3 Ingredient references, §16.6.8.3 The c2pa.metadata assertion (<…#_the_c2pa_metadata_assertion>), §16.8.2.3 (<…#_relationship_between_digitalsourcetype_and_humanoversightlevel>), Appendix C.2.3 IPTC Extension (<…#_iptc_extension>), Appendix F Version History
- [S5b] C2PA Technical Specification 2.2: <https://spec.c2pa.org/specifications/specifications/2.2/specs/C2PA_Specification.html> (§18.14.2, §18.14.4.5)
- [S6] IPTC Photo Metadata 2008 specification (PDF), "Digital Source File Type", pp. 32–33: <https://www.iptc.org/std/photometadata/2008/specification/IPTC-PhotoMetadata-2008.pdf>
- [S7] IPTC Photo Metadata Standard 2025.1, §11.4 "AI System Used", accessed 2026-12-18: <https://www.iptc.org/std/photometadata/specification/IPTC-PhotoMetadata-2025.1.html#ai-system-used>
