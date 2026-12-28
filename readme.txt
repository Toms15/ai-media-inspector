=== Imprinta – AI Image Provenance ===
Contributors: toms15
Tags: ai, media, metadata, c2pa, iptc
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds AI-generation markers in image metadata, shows them in the Media Library and can label AI images on the frontend.

== Description ==

Imprinta – AI Image Provenance looks for AI-generation markers in image metadata, stores the result, shows it in the Media Library and can display a label on the frontend.

**"No marker found" does not mean "not AI".** Metadata can be missing, stripped or never written. Only a person can declare an image not AI.

**The plugin supports disclosure; it does not guarantee compliance** with the EU AI Act or any other rule.

= What it reads =

* IPTC Digital Source Type, in XMP or a C2PA manifest: "trainedAlgorithmicMedia" means generated, "compositeWithTrainedAlgorithmicMedia" and "compositeSynthetic" mean edited with AI, "composite" and "virtualRecording" need review. "algorithmicMedia" alone is not generative AI.
* AIGC label, the machine-readable label Chinese providers write (GB 45438-2025), in XMP, EXIF or PNG text: it gives "Generated" only when it states generated content with certainty, otherwise "Needs review".
* Generation parameters in PNG text (Stable Diffusion web UIs, ComfyUI, InvokeAI, NovelAI) and in EXIF (the same tools except InvokeAI), recognised by their structure: "Generated". The prompt itself is never stored.
* The IPTC fields AI System Used and AI Prompt Information, when filled in: they say AI was used, not how, so they ask for a review.
* Known AI generator names in software fields, such as Midjourney, Firefly, Gemini, OpenAI or FLUX, also in the software a C2PA manifest names: these only ask for a review, never confirm AI.
* AI tool names and phrases such as "AI generated", in English and Italian, in titles, descriptions, credits, instructions and comments: these only ask for a review too. The text around them is never stored.
* C2PA (Content Credentials) presence, shown as provenance information: a C2PA manifest alone is not a sign of AI, since cameras sign photos too. An invisible watermark that the manifest declares is listed in the technical details as information only.

Formats: JPEG, PNG, WebP, AVIF and HEIC/HEIF. Only the metadata containers are read, the file is not changed by the analysis, and an error never blocks an upload.

= Features =

* Analysis of every new upload, on the original file before WordPress scales it. AI markers are also read before other plugins convert, resize or compress it.
* When an optimizer later rewrites a file without its metadata, the AI status found before stays; if the image now points to another file with no marker, it is set to "Needs review". A real replacement is analysed as a new image.
* An "AI analysis" section in the media modal and on the attachment screen: status, what IPTC and C2PA each say (declares AI, present without declaring it, or not found), signature state, technical details with the deciding signal apart, "Analyse again".
* A manual choice (automatic, generated, edited, not AI) that always wins over the analysis and records who made it and when.
* Marker writing, on request: when a person knows an image was generated or edited with AI and the file does not say so, the plugin can add the IPTC Digital Source Type (and, optionally, the AI system used) to a JPEG, PNG or WebP. By default it creates a marked copy and never changes the image; writing into the image's own files is an opt-in setting with no backup and no undo. It only adds, never removes or replaces a value, and never writes to a file with C2PA. It records a declaration; it does not certify provenance.
* A status icon over Media Library grid thumbnails for images generated (a star) or edited (a magic wand) with AI, also read by screen readers.
* A status column in the Media Library list view and, in both the list and the grid view, a filter by status and one by provenance metadata: IPTC and C2PA, IPTC only, C2PA only, neither, or to analyse again.
* Media > AI analysis: what needs attention first (images to review, errors, never analysed, analysed with earlier detection rules), counts per status and per provenance metadata, the ten AI tools mentioned most in the metadata (a name does not prove the tool was used), and a resumable Library scan in batches, with pause, resume, cancel, a final report and a CSV export with the provenance metadata, AI tools and deciding signal of each image.
* Media > AI analysis > How it works, for everyone who can upload media: what is read, what each marker leads to and what the plugin cannot tell.
* `wp imprinta scan` for WP-CLI, with `--scope` (`pending`, `errors`, `earlier-rules` or `all`), `--ids`, `--dry-run` and `--url` on a network.
* A frontend label for images generated or edited with AI, never for those that only need review: added to images in content (Image blocks and classic-editor images) and to featured images, with a setting for each, both off by default, or printed by the theme with `imprinta_render_label()`. A label the plugin adds is tied to its image for screen readers.
* Filters for developers: `imprinta_known_generators`, `imprinta_ai_mention_names` and `imprinta_ai_mention_phrases` change the names and phrases looked for, `imprinta_label_html` the label.
* Configurable, translatable label texts, a dark or light label style and three label sizes. Translations come from translate.wordpress.org.
* Single site and multisite, with settings per site.

= Optional signature verifier: an external program =

Without it, every C2PA signature is shown as "Not verified". The optional verifier runs the official `c2patool` program on the server to check signatures.

* It is **off by default**. It runs only when the site owner installs `c2patool` themselves and defines `IMPRINTA_C2PATOOL_PATH` in `wp-config.php` with the binary's absolute path.
* The plugin **neither bundles nor downloads** the binary.
* It starts the binary with PHP's `proc_open()`: with an argument array and **no shell**, a cleaned environment, a 10 second time limit and an 8 MiB output cap.
* It uses the plugin's own settings file, which turns off network hosts, remote manifest fetching, OCSP fetching and identity decoding: it is **configured not to use the network**.
* Tested with c2patool v0.29.1. The official Linux build runs only on x86_64 and needs glibc 2.38 or later. On any failure the signature stays "Not verified".
* The check runs right after the upload in a single WP-Cron event, so it depends on WP-Cron; a check WP-Cron never ran is picked up by the next Library scan.

= Privacy =

The plugin sends nothing to any external service and never downloads files. Prompts found in images are not stored, only the fact that they are present. The analysis data is kept in hidden post meta and is not exposed by the public REST API.

= Limits =

* No visual detection: pixels are not examined, invisible watermarks (such as SynthID) are not detected (one that a C2PA manifest declares is only reported), and no external API is called.
* Phrases in free text are looked for in English and Italian only (the filters can add others), and tool names that are ordinary words, such as Gemini or Runway, count only in software fields.
* Some AI tools write no name the plugin can read: an image can be "Generated with AI" with no AI tool listed.
* A C2PA manifest stored outside the file (a remote reference or a sidecar file) is never read.
* Metadata removed before the upload, or before this plugin was installed, cannot be recovered unless the original file is still on the server. Another plugin may still run first on upload.
* A different image written over an AI image outside WordPress (by FTP, say) keeps the old AI status until a person changes it.
* CSS backgrounds, `[gallery]` shortcodes, blocks other than Image and Post Featured Image, and images a theme or plugin prints in its own way must be labelled by the theme, with `imprinta_render_label()`.
* WPML is not integrated yet: each media duplicate is analysed on its own, and a manual choice does not carry over to the other duplicates.
* Files kept only on remote storage (such as S3) are not downloaded: they get an analysis error.
* Marker writing works on JPEG, PNG and WebP only, not on AVIF or HEIC. Written into the image's own files, it cannot be undone. Extra files made by other plugins (WebP copies, CDN variants) are not written.
* The label on classic-editor images and featured images was checked on Twenty Twenty-One and Twenty Twenty-Five, on core Image blocks on Twenty Twenty-Five only. Other themes may need a look, above all with the label on featured images. In an uncropped core Gallery, on a very short image the core caption already covers most of it, and the label sits over that area.

== Installation ==

1. Upload the plugin through Plugins > Add New > Upload Plugin, or into `wp-content/plugins/`, and activate it.
2. New uploads are analysed from then on. To analyse existing images, go to Media > AI analysis and start a scan, or run `wp imprinta scan`.
3. Optional: in Media > AI analysis > Settings, turn on the label for images in content, for featured images or for both, and adjust its texts, style and size.
4. Optional: install `c2patool` on the server and define `IMPRINTA_C2PATOOL_PATH` to check C2PA signatures.

On Bedrock, the plugin can be installed with Composer as `toms15/imprinta-ai-image-provenance` from its GitHub repository; that copy also carries an Italian translation, which WordPress 6.8 and later load (7.2 and later when network-activated).

== Frequently Asked Questions ==

= An image shows "No marker found". Is it not AI? =

Not necessarily. Many tools write no marker, and many sites, optimizers and social networks strip metadata. If you know AI was used, declare it with the manual choice.

= I updated from 1.0.x. Do I have to scan my library again? =

Yes, if you want the new detection rules to apply to images you already have. They keep the status they had until then, and nothing is scanned automatically.

1. Go to Media > AI analysis. "What needs attention" says how many images were analysed with earlier detection rules, and its link selects them.
2. Under "Images to analyse", check that "Only images analysed with earlier detection rules" is selected, and press Start scan.

With WP-CLI: `wp imprinta scan --scope=earlier-rules`, adding `--url` for each site of a network. A manual choice is never changed. Some images may go from "No marker found" to "Generated with AI" or "Needs review"; where the site shows labels, those now "Generated with AI" get one.

= An image "Needs review". What should I do? =

The file holds a clue that is not enough to decide, such as an AI tool's name in a software field or "AI generated" in a caption. Look at the technical details, then declare the image with the manual choice.

= Does the plugin make my site compliant with the AI Act? =

No. It helps you find and disclose AI-generated or AI-edited images; what to disclose, and how, remains your decision.

= Why does an image with Content Credentials (C2PA) not show as AI? =

C2PA records provenance, and cameras and editing tools sign images too. An AI Digital Source Type inside it gives "Generated" or "Edited"; the name of a known AI generator in it only asks for a review. The section says for C2PA, and for IPTC, whether it declares AI or is present without declaring it.

= How do I show the label in my theme? =

Use `imprinta_render_label( $attachment_id )`, which returns escaped HTML or an empty string. `imprinta_get_label()` returns the plain text and `imprinta_get_status()` the status code. The `imprinta_label_html` filter changes the HTML. To tie the label to its image for screen readers, wrap it in an element with a unique `id` and add that `id` to the image's `aria-describedby`, or to the link's when the image is inside one.

= What happens to the data when I delete the plugin? =

It stays, unless "Delete this site's data when the plugin is deleted" is on in Media > AI analysis > Settings. On a network, each site follows its own setting.

== Screenshots ==

1. Media Library grid: a star marks images generated with AI, a magic wand images edited with AI. Images without an icon may still be AI: "No marker found" does not mean "not AI".
2. The "AI analysis" section in the media modal: status, what IPTC and C2PA each say, signature (not verified), and technical details with the deciding signal first.
3. A manual choice for an image with no marker, with who made it and when. No scan overwrites it.
4. The Media Library list view, with the "AI analysis" column, the status filter and the provenance metadata filter.
5. Media > AI analysis: what needs attention, images by status and by provenance metadata, the AI tools mentioned in the metadata, and the final report of a Library scan. A name does not prove the tool was used.
6. The frontend label on a core Image block, for an image generated with AI.
7. Media > AI analysis > How it works: what the plugin reads, what each marker leads to and what it cannot tell.

== Changelog ==

= 1.1.0 =
* New detection rules (Rules version 1.1): the plugin now recognises more images whose file declares AI outside the IPTC Digital Source Type and C2PA. **Updating from 1.0.x:** images already analysed keep their status until you scan them again, and nothing is scanned automatically. Go to Media > AI analysis, choose "Only images analysed with earlier detection rules" and press Start scan, or run `wp imprinta scan --scope=earlier-rules`. Manual choices are not changed.
* Generation parameters are also read in EXIF (Stable Diffusion web UIs, ComfyUI, NovelAI) and in the PNG text of InvokeAI and NovelAI: "Generated with AI". The prompt is never stored.
* The AIGC label that Chinese providers write (GB 45438-2025) is read: "Generated with AI" when it says so with certainty, otherwise "Needs review".
* The IPTC fields AI System Used and AI Prompt Information, when filled in, give "Needs review".
* AI tool names and phrases such as "AI generated", in English and Italian, in titles, descriptions, credits, instructions and comments give "Needs review".
* More known generator names in software fields: FLUX, Gemini, GPT-4o, gpt-image, Grok, Kling, OpenAI, Recraft, Runway, RunwayML, SD.Next and Seedream. The software named by the actions of a C2PA manifest is read too. They give "Needs review", never more.
* An invisible watermark declared in a C2PA manifest, such as Adobe TrustMark, is shown in the technical details as information only: it is not looked for in the pixels and never changes the status.
* The "AI analysis" section of an image says what IPTC and C2PA each declare, and the technical details keep the deciding signal apart from confirmations, other AI traces and other information.
* In the media modal, the grey values in the technical details, such as the signal value and the SHA-256, are darker and easier to read (WCAG AA contrast).
* The reason of an analysis error is shown in the language of the admin, no longer only in English.
* When a request from the admin cannot reach the server, the message is shown in the language of the admin, not in the browser's own words.
* Media > AI analysis opens with what needs attention: images to review, errors, never analysed, and analysed with earlier detection rules.
* Images are counted by provenance metadata (IPTC and C2PA, IPTC only, C2PA only, neither), with a matching filter in the Media Library. The status and provenance filters work in both the list view and the grid view.
* The ten AI tools mentioned in most images are listed. A software field that names both a company and its product counts as one tool, the product; `gpt-image` and `GPT-4o` are shown as OpenAI. A name does not prove the tool was used.
* A "How it works" tab, for everyone who can upload media, explains what is read, what each marker leads to and what the plugin cannot tell.
* A scan scope for images analysed with earlier detection rules, on the page and in WP-CLI (`--scope=earlier-rules`).
* The CSV report has new last columns: IPTC, C2PA, signature, AI tool, deciding signal, confidence and Rules version.
* Marker writing also covers WebP, animated images included.
* The label can be added to more images. The setting for Image blocks now covers images in content, so it also labels images added with the classic editor: sites that already have it on will see those labels after the update. A new setting, off by default, labels featured images, on classic and block themes. As on Image blocks, the label is tied to its image for screen readers.
* The admin JavaScript always loads from the domain of the page, also on a multisite whose sites have their own domains.
* For developers: new filters `imprinta_ai_mention_names` and `imprinta_ai_mention_phrases`. In the list passed to `imprinta_known_generators`, `Firefly` replaces `Adobe Firefly` and still matches it: a site that removes `Adobe Firefly` from the list must now remove `Firefly`.

= 1.0.1 =
* Marker writing, on request: when you know an image was generated or edited with AI and the file does not say so, the plugin can add the IPTC Digital Source Type (and, optionally, the AI system used) to a JPEG or PNG. It makes a marked copy by default; writing into the image's own files is an opt-in setting, with no backup and no undo.
* A status icon over Media Library grid thumbnails shows which images were generated or edited with AI, also to screen readers.
* The frontend label on Image blocks is now tied to its image, so screen readers announce it with the image. Themes can do the same with `imprinta_render_label()`.
* AI markers in images that other plugins convert, resize or compress on upload are now read from the original file, before those plugins can strip them.
* When an optimizer later rewrites a file without its metadata, the AI status found before stays, and the technical details say the file changed. If the image now points to another file with no marker (after a conversion, say), it is set to "Needs review", and the technical details show the earlier result. A real replacement is still analysed as a new image.

= 1.0.0 =
* First release: metadata analysis on upload, Media Library section, column and filter, Library scan, WP-CLI command, frontend label, optional c2patool signature verifier, uninstall option.

== Upgrade Notice ==

= 1.1.0 =
New detection rules. Images already analysed keep their status until you scan them again: go to Media > AI analysis, choose "Only images analysed with earlier detection rules" and press Start scan. Manual choices are not changed.
