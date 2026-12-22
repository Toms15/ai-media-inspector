# AI generator names in software fields

Research for #98 (input to the Known generator list, `KnownGenerators::DEFAULTS`, and to the variants in `AiTools`). All sources were accessed on 2026-12-22; see [Sources](#sources). Code and manifests were read for facts only; nothing here is copied from them. No sample image was downloaded: the manifests below are the JSON reports that the C2PA/CAI projects publish beside their sample files.

> **Update (#99):** the plugin now reads `softwareAgent` in the active manifest, and `gpt-image` and `GPT-4o` are on the list, shown as "OpenAI" (ADR 0016). The notes below that say the field is not read describe the state before #99.

> **Impact on decisions for #98**
>
> - **Add `OpenAI`.** OpenAI's current claim generator is `OpenAI Media Service API` (`claim_generator_info.name`, C2PA 2.2) [S1][S19]; earlier ChatGPT images had `ChatGPT` [S1][S2], already on the list. `OpenAI` matches the new string as a whole word and is shown as "OpenAI", not merged into ChatGPT (the claim generator does not name the product).
> - **Add `SD.Next`.** Its high-bit-depth save path writes EXIF IFD0 `Software` = `SD.Next` [S15]. Low impact: its PNGs already give `generated` through `parameters`.
> - **Nothing to add for Google.** Gemini/Imagen/Nano Banana images carry claim generator `Google C2PA Core Generator Library` [S1]. That name has no product in it, and Google uses it for non-AI steps too ("Opened by Google", a transcode marked `algorithmicallyEnhanced`) [S1]. `Google Media Processing Services` is the **signing certificate's** common name [S1][S7][S8], not a software field. Gemini images still give `generated` through the Digital Source Type, but their AI tool stays "None found".
> - **Adobe Firefly is already covered.** Its v1 claim generator is `Adobe_Firefly` [S2]. The underscore is not a letter or digit, so `Firefly` matches as a whole word (checked against the pattern of `KnownGenerators`).
> - **Many model names live only in C2PA action `softwareAgent`, which the plugin does not read** (`GPT-4o`, `gpt-image`, `Adobe Firefly`, `Sora`, `Azure OpenAI DALL-E`, `Azure OpenAI ImageGen`) [S1][S2][S3]. Reading the `softwareAgent` of a `c2pa.created` action would name more tools; that is a change of fields (ADR 0016), not of the list, and belongs in its own issue.
> - **No other candidate has a confirmed string in a field the plugin reads.** Microsoft (Bing Image Creator, Designer), Meta AI, Stability AI, Midjourney, Leonardo.Ai, Ideogram, Recraft, Krea, FLUX API, Samsung, Apple and the Chinese generators are listed under [Not confirmed](#not-confirmed).

---

## 1. Fields and how the list matches

The plugin compares the list with: C2PA claim generator (v1 `claim_generator`, or v2 `claim_generator_info[0].name` plus its `version`), XMP `xmp:CreatorTool` and `tiff:Software`, EXIF `Software`, PNG text `Software`, IPTC IIM 2:65 Originating Program, and IPTC 2025.1 `Iptc4xmpExt:AISystemUsed` (only to name the tool) (`src/Detection/C2paParser.php`, `XmpParser.php`, ADR 0016). A name matches as a whole word, case-insensitive: the characters on either side must not be letters or digits (`\p{L}`, `\p{N}`), so `_`, `.`, `/`, `-` and spaces are boundaries. A match gives `review` at most.

C2PA action `softwareAgent` is **not** among these fields. Since C2PA 2.x it is an object with `name` (and optional `version`), like `claim_generator_info` [S17].

The signer's certificate (subject `CN`, `O`) is not a software field either. It is named below only to tell it apart from the claim generator.

## 2. Findings per generator

Confidence: **confirmed** (vendor or C2PA/CAI source states the exact string), **sample** (seen in a published manifest of a real file), **not confirmed**.

### 2.1 OpenAI (ChatGPT, gpt-image, DALL·E 3, Sora)

| String | Field | Source | Confidence |
|---|---|---|---|
| `OpenAI Media Service API` | C2PA `claim_generator_info.name` (with `specVersion` `2.2.0`, no `version`) | [S1] `ingredient_dst_complex.json` L1752; the owner's real ChatGPT image of 2026-12-22 [S19] | sample (twice) |
| `gpt-image` (version `2.0`) | action `softwareAgent` of `c2pa.created`, `trainedAlgorithmicMedia` | [S1] same file L1710 | sample; field not read |
| `OpenAI Media Service` / `OpenAI OpCo, LLC` | signing certificate `CN` / `O` | [S1] L1797 | sample; not a software field |
| `ChatGPT` | C2PA `claim_generator_info.name` | [S1] `t2i-openai.json` L104, L257; [S2] `ChatGPT_Image.json` L7, L45 | sample |
| `GPT-4o` | action `softwareAgent` | [S1] `t2i-openai.json` L231; [S2] L21 | sample; field not read |
| `Truepic Lens CLI in Sora` / `OpenAI` | signing certificate `CN` / `O` of those `ChatGPT` manifests | [S1] L143; [S2] | sample; not a software field |
| `Sora` | `claim_generator_info.name` and `softwareAgent` | [S2] `videos/manifests/sora.json` L7, L22 (a **video**) | sample, video only |

OpenAI's help says images from ChatGPT, Codex and the API carry C2PA metadata and SynthID, and that Sora is discontinued [S5]. Its developer guide names the issuer `OpenAI OpCo, LLC` and the model `gpt-image` in the Provenance API's reply [S6]. Neither page gives the claim generator string; it comes from the manifests above.

So the list needs `OpenAI` for current images; `ChatGPT` stays for older ones. `DALL-E`/`DALL·E` stay too (IPTC's own note for `AISystemUsed` gives "ChatGPT DALL-E" as an example value [research non-standard-ai-traces §2]). `Sora` is left out: only video is shown, and it is a common given name.

### 2.2 Microsoft (Azure OpenAI, Bing Image Creator, Designer, Copilot)

| String | Field | Source | Confidence |
|---|---|---|---|
| `Azure OpenAI DALL-E`, `Azure OpenAI ImageGen` | `softwareAgent` (DALL·E models / GPT-image-1 models in Azure OpenAI) | [S3] table "Field name / Field content" | confirmed; field not read |
| `AI Generated Image` | manifest `description` | [S3] | confirmed; not a software field |
| `Microsoft Corporation` | issuer shown by Verify | [S3] | confirmed; signer, not a software field |
| `Azure OpenAI ImageGen` | `modelName` in the Content Safety provenance API's reply | [S4] | confirmed; an API reply, not file metadata |

Azure's claim generator is not given. If it contains "Azure OpenAI", `OpenAI` would match it too; unconfirmed. Microsoft announced C2PA signing for Bing Image Creator and Designer in 2023 [S11], but no source gives their claim generator. "Microsoft Responsible AI Image Provenance" was not found in any primary source.

### 2.3 Google (Gemini, Imagen, Nano Banana, Vertex AI, Pixel)

| String | Field | Source | Confidence |
|---|---|---|---|
| `Google C2PA Core Generator Library` (version like `875320944:877502141`) | `claim_generator_info.name` of Gemini text-to-image manifests | [S1] `t2i-gemini.json` L131, L375, L489 | sample |
| same | also on a non-AI step: `c2pa.opened` "Opened by Google" + `c2pa.transcoded` `algorithmicallyEnhanced` | [S1] `capture2genai.json` L265, L278, L371 | sample |
| `Google C2PA SDK for Android` | Pixel Camera captures (`computationalCapture`) and Android edits | [S1] `capture2genai.json`, `ingredient_dst_complex.json` | sample |
| `Google Media Processing Services` | signing certificate `CN`; Google calls it the "app or device" shown in Content Credentials | [S1] `t2i-gemini.json` L164; [S7]; [S8] | confirmed; not a software field |
| `Created by Google Generative AI.` | action `description` | [S1] `t2i-gemini.json` L292 | sample; not a software field |

Vertex AI lists the models whose outputs are signed (`gemini-3-pro-image`, `gemini-3.1-flash-image`, `gemini-2.5-flash-image`, `gemini-nano-banana-*`, …) [S7]. No manifest names Gemini, Imagen or Nano Banana in a software field. The library name is generic and used for non-AI steps, so it must not go on the list. SynthID is a pixel watermark, out of scope.

### 2.4 Adobe Firefly (and Adobe editors)

| String | Field | Source | Confidence |
|---|---|---|---|
| `Adobe_Firefly` | v1 `claim_generator` and `claim_generator_info.name` | [S2] `Firefly_tabby_cat.json` L5, L8 | sample |
| `Adobe Firefly` | action `softwareAgent` (v1 string) | [S2] L27 | sample; field not read |
| `Adobe Firefly C2PA` / `Adobe Inc.` | signer `common_name` / issuer | [S2] L42 | sample; not a software field |
| `Adobe_Photoshop/26.11.0 adobe_c2pa/0.14.2 c2pa-rs/0.43.0` | `claim_generator` of a Photoshop export | [S2] `car-es-Ps-Cr.json` L5 | sample (editor) |
| `lightroom/8.5.1` | `claim_generator` of a Lightroom export | [S2] `crater-lake-cr.json` L5 | sample (editor) |

`Firefly` (already listed) matches `Adobe_Firefly`. `AiTools` already maps `Firefly` to "Adobe Firefly".

### 2.5 Open-source local generators

| String | Field | Source | Confidence |
|---|---|---|---|
| `Fooocus v` + version | EXIF IFD0 `Software` (0x0131), with the parameters in `UserComment` | [S14] `modules/meta_parser.py` L641-L650 | confirmed (already listed) |
| `SD.Next` | EXIF IFD0 `Software`, high-bit-depth save path | [S15] `save_max_meta.py` L5-L18 (also cited in `non-standard-ai-traces.md` §4.1) | confirmed |
| `NovelAI` | PNG `Software` | `non-standard-ai-traces.md` §3.3 | confirmed (already listed) |

AUTOMATIC1111, Forge and ComfyUI write no `Software` value (`non-standard-ai-traces.md` §3–4); they are caught by their generation parameters.

### 2.6 Others with a vendor statement but no exact string

| Vendor | What the source says | Source |
|---|---|---|
| Black Forest Labs (FLUX API, Playground) | C2PA on every API image; the claim generator "identifies Black Forest Labs and the signing software version"; model name and version recorded; self-hosted FLUX not signed | [S12] |
| Krea | Signed C2PA label, "Signed by: Krea", records the model | [S13] |
| Meta AI (Imagine) | IPTC Digital Source Type `trainedAlgorithmicMedia` in XMP; no software name shown | [S9][S10] |
| Amazon Titan / Nova Canvas | C2PA on generated images | [S18] |
| Midjourney, Shutterstock AI | Signed up to IPTC Digital Source Type (2023) | [S16] |

## 3. Names that collide in software fields

Software fields give context (ADR 0016), but these names still risk hitting other programs:

| Name | Collides with |
|---|---|
| `Designer` | Affinity Designer (editor), "Microsoft Designer" too, any design tool |
| `Playground` | Apple Image Playground vs. Playground AI; generic word for test apps |
| `Copilot` | many Microsoft and GitHub products, not image generators |
| `Imagine` | ordinary verb; "Imagine with Meta AI" is a caption, not a field value [S9] |
| `Aurora` (xAI) | Aurora HDR (Skylum photo editor) |
| `Sora` | given name; only video shown |
| `Bing`, `Meta`, `Google`, `Microsoft`, `Samsung`, `Apple`, `Amazon` | company names that sign or edit non-AI files (camera, Photos, Gallery) |
| `Truepic` | signer for camera captures as well as for OpenAI [S1][S2] |
| `Google C2PA Core Generator Library` | Google's generic library, also on non-AI steps [S1] |

## 4. Editors with generative features: never add

Photoshop, Lightroom, GIMP, Affinity, Canva (as editor), Samsung Gallery (Generative Edit), Google Photos (Magic Editor), Apple Photos (Clean Up). Their names appear in every retouched photo's software fields (e.g. `Adobe_Photoshop/26.11.0 …`, `lightroom/8.5.1` [S2]). Their AI edits are read from the Digital Source Type instead: a Google Android edit in [S1] (`ingredient_dst_complex.json`) carries `compositeWithTrainedAlgorithmicMedia` with claim generator `Google C2PA SDK for Android`, a name that also signs plain Pixel captures.

## 5. Recommendation

### Add to `KnownGenerators::DEFAULTS`

| Entry (whole-word token) | Display name / `AiTools` | Matches | Evidence |
|---|---|---|---|
| `OpenAI` | "OpenAI"; no alias, not merged into ChatGPT | `OpenAI Media Service API` (claim generator) | [S1] L1752; owner's file [S19] |
| `SD.Next` | "SD.Next"; no alias | EXIF `Software` = `SD.Next` | [S15] |

No new `AiTools` aliases are needed. Existing entries confirmed by this research: `ChatGPT` (claim generator [S1][S2]), `Firefly` (`Adobe_Firefly` [S2]; alias to "Adobe Firefly" stays), `Fooocus` [S14], `NovelAI`.

### Do not add

| Name | Reason |
|---|---|
| `Google`, `Google C2PA Core Generator Library`, `Google Media Processing Services` | generic library used on non-AI steps; the last is a certificate name, not a software field [S1] |
| `Gemini`, `Imagen`, `Nano Banana` (new forms) | no such string in a software field [S1][S7] (`Gemini`, `Imagen` stay as they are) |
| `GPT-4o`, `gpt-image`, `Azure OpenAI DALL-E`, `Azure OpenAI ImageGen` | only in `softwareAgent`, which is not read; `OpenAI` already matches the Azure strings if that field is ever read [S1][S3] |
| `Sora` | video only; a common given name [S2][S5] |
| `Truepic`, `Microsoft`, `Meta`, `Samsung`, `Apple`, `Amazon` | signers or companies whose names also sign non-AI files |
| `Designer`, `Playground`, `Copilot`, `Imagine`, `Aurora` | ordinary words or collide with editors (§3) |
| Photoshop, Lightroom, GIMP, Affinity, Canva | editors (§4) |

### Next steps (outside #98)

- A separate issue could read the `softwareAgent` of `c2pa.created` actions as a software field: it would name `gpt-image`, `GPT-4o`, `Adobe Firefly`, and Azure's models, with no list change for OpenAI.
- One FLUX API image would settle BFL's claim generator string (§2.6), probably a third safe addition.

## Not confirmed

1. **Microsoft** Bing Image Creator, Designer, Copilot, and Azure OpenAI: claim generator string not published [S3][S11]. "Microsoft Responsible AI Image Provenance" was not found in any primary source.
2. **Black Forest Labs**: the claim generator "identifies Black Forest Labs" [S12], exact string not shown. The listed `FLUX` may or may not match it.
3. **Krea**: "Signed by Krea" is the signer [S13]; the claim generator is not shown.
4. **Meta AI**: no software name; only Digital Source Type [S9][S10].
5. **Stability AI** (DreamStudio, Stable Assistant, API), **Midjourney**, **Leonardo.Ai**, **Ideogram**, **Recraft**, **NightCafe**, **Playground AI**, **Canva Magic Media**, **Freepik**, **Shutterstock AI**, **Getty Images Generative AI**: no primary source shows a name in a software field. Midjourney and Shutterstock committed to Digital Source Type only [S16].
6. **Amazon Titan / Nova Canvas**: C2PA confirmed [S18], strings not published.
7. **xAI Grok/Aurora**: no xAI documentation found.
8. **Tencent Hunyuan, Kuaishou Kolors/Kling, ByteDance Seedream/Doubao/Jimeng, Alibaba Qwen-Image/Tongyi Wanxiang, HiDream**: no source shows a software-field name. Chinese services must write the AIGC label (`non-standard-ai-traces.md` §1), whose `ContentProducer` is a code, not a name.
9. **Samsung Galaxy AI**: C2PA on Generative Edit is reported by the press only; it is an editor function (§4).
10. **Apple Image Playground**: Apple said the metadata would be marked; no primary source gives the field or value.
11. Whether the existing entries `Midjourney`, `Leonardo.Ai`, `Ideogram`, `Recraft`, `Kling`, `Seedream`, `Grok`, `FLUX`, `Gemini`, `Imagen`, `Runway` ever appear in a software field: not checked here. They do no harm (whole word, `review` at most) but are not backed by a source in this note.
12. Whether the [S1] fixtures were taken from unaltered files: the conformance tool's repository does not say. They match the owner's real file for OpenAI [S19].
13. **SDXL** (Stable Diffusion XL), a candidate of #98: not researched here, so no confirmed string in a software field.

## Sources

All accessed 2026-12-22. Code and manifests are cited by repository, file and commit.

- [S1] C2PA conformance tool (contentauth/c2pa-conformance-tool, commit f2f0678d1189ebb5e08a5c54ebc15182d3845ef0), manifest fixtures in [`src/lib/rubrics/__fixtures__/`](https://github.com/contentauth/c2pa-conformance-tool/tree/f2f0678d1189ebb5e08a5c54ebc15182d3845ef0/src/lib/rubrics/__fixtures__): `t2i-openai.json`, `ingredient_dst_complex.json`, `t2i-gemini.json`, `capture2genai.json`, `r2i-unknownProvenance.json`
- [S2] CAI example assets (contentauth/example-assets, commit c37f93e115289ac1ef00f899a860e6e08ab9886f): [`README.md`](https://github.com/contentauth/example-assets/blob/c37f93e115289ac1ef00f899a860e6e08ab9886f/README.md), `images/manifests/ChatGPT_Image.json`, `Firefly_tabby_cat.json`, `car-es-Ps-Cr.json`, `crater-lake-cr.json`, `videos/manifests/sora.json`
- [S3] Microsoft Learn, Content Credentials in Azure OpenAI (updated 2026-12-16): <https://learn.microsoft.com/en-us/azure/ai-foundry/openai/concepts/content-credentials>
- [S4] Azure REST API specs (commit 35d1aadc2dfb3c0189bb20db583feed5c28c7c63), [`ContentSafety/preview/2026-10-15-preview/examples/ProvenanceGetOperationStatus.json`](https://github.com/Azure/azure-rest-api-specs/blob/35d1aadc2dfb3c0189bb20db583feed5c28c7c63/specification/cognitiveservices/data-plane/ContentSafety/preview/2026-10-15-preview/examples/ProvenanceGetOperationStatus.json)
- [S5] OpenAI Help Center, Provenance signals in content processed by OpenAI tools: <https://help.openai.com/en/articles/8912793>
- [S6] OpenAI API docs, Content provenance: <https://developers.openai.com/api/docs/guides/content-provenance>
- [S7] Google Cloud, Vertex AI Content Credentials: <https://docs.cloud.google.com/vertex-ai/generative-ai/docs/content-credentials>
- [S8] Google Drive Help, Learn about AI labels & content credentials: <https://support.google.com/drive/answer/17560328?hl=en>
- [S9] IPTC, Meta announces support for IPTC metadata in Generative AI images (2024-02-07): <https://iptc.org/?p=6867>
- [S10] IPTC, AI disclosure on social media "a work in progress" (2026-03-18): <https://iptc.org/?p=9040>
- [S11] IPTC, Microsoft announces signalling of generative AI content using IPTC and C2PA metadata (2023-05-24): <https://iptc.org/news/microsoft-announces-signalling-of-generative-ai-content-using-iptc-and-c2pa-metadata/>
- [S12] Black Forest Labs Help, C2PA and Content Credentials in FLUX outputs: <https://help.bfl.ai/articles/3705384267-c2pa-in-flux-generated-images>
- [S13] Krea, Was this made with Krea?: <https://www.krea.ai/verify>
- [S14] Fooocus (commit ae05379cc97bc4361ec8b4ec90193dab21be763f), [`modules/meta_parser.py` L641-L650](https://github.com/lllyasviel/Fooocus/blob/ae05379cc97bc4361ec8b4ec90193dab21be763f/modules/meta_parser.py#L641-L650)
- [S15] SD.Next (commit f376a05d50f62552855787a6bbc398641a8ecd0d), [`modules/image/save_max_meta.py` L5-L18](https://github.com/vladmandic/sdnext/blob/f376a05d50f62552855787a6bbc398641a8ecd0d/modules/image/save_max_meta.py#L5-L18)
- [S16] IPTC, Midjourney and Shutterstock AI sign up to use of IPTC Digital Source Type for generated AI content: <https://iptc.org/news/midjourney-and-shutterstock-ai-sign-up-to-use-of-iptc-digital-source-type-for-generated-ai-content/>
- [S17] CAI open-source docs (contentauth/opensource.contentauth.org, commit 5f88a43e5ce9a5642f99a41f4467aaa15755babb), [`docs/manifest/writing/assertions-actions.md`](https://github.com/contentauth/opensource.contentauth.org/blob/5f88a43e5ce9a5642f99a41f4467aaa15755babb/docs/manifest/writing/assertions-actions.md): `softwareAgent` is a ClaimGeneratorInfo structure in v2
- [S18] AWS, Announcing Content Credentials for Amazon Titan Image Generator (2024-09): <https://aws.amazon.com/about-aws/whats-new/2024/09/content-credentials-amazon-titan-image-generator>; Amazon Nova Canvas user guide: <https://docs.aws.amazon.com/nova/latest/userguide/image-generation.html>
- [S19] Owner's ChatGPT image, single-image panel, 2026-12-22 (issue #98)
