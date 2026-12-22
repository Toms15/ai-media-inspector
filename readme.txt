=== AI Media Inspector ===
Contributors: toms15
Tags: ai, media, metadata, c2pa, iptc
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds AI-generation markers in image metadata, shows them in the Media Library and can label AI images on the frontend.

== Description ==

AI Media Inspector looks for AI-generation markers in image metadata, stores the result, shows it in the Media Library and can display a label on the frontend.

**"No marker found" does not mean "not AI".** Metadata can be missing, stripped or never written. Only a person can declare an image not AI.

**The plugin supports disclosure; it does not guarantee compliance** with the EU AI Act or any other rule.

= What it reads =

* IPTC Digital Source Type, in XMP, IPTC or a C2PA manifest: "trainedAlgorithmicMedia" means generated, "compositeWithTrainedAlgorithmicMedia" and "compositeSynthetic" mean edited with AI, "composite" and "virtualRecording" need review. "algorithmicMedia" alone is not generative AI.
* AIGC label, the machine-readable label Chinese providers write (GB 45438-2025), in XMP, EXIF or PNG text: it gives "Generated" only when it states generated content with certainty, otherwise "Needs review".
* Generation parameters in PNG text chunks (Stable Diffusion, ComfyUI). The prompt itself is never stored.
* Known AI generator names in software fields: these only ask for a review, never confirm AI.
* C2PA (Content Credentials) presence, shown as provenance information: a C2PA manifest alone is not a sign of AI, since cameras sign photos too. An invisible watermark that the manifest declares is listed in the technical details as information only.

Formats: JPEG, PNG, WebP, AVIF and HEIC/HEIF. Only the metadata containers are read, the file is not changed by the analysis, and an error never blocks an upload.

= Features =

* Analysis of every new upload, on the original file before WordPress scales it. AI markers are also read before other plugins convert, resize or compress it.
* When an optimizer later rewrites a file without its metadata, the AI status found before stays; if the image now points to another file with no marker, it is set to "Needs review". A real replacement is analysed as a new image.
* An "AI analysis" section in the media modal and on the attachment screen: status, what IPTC and C2PA each say (declares AI, present without declaring it, or not found), signature state, technical details with the deciding signal apart, "Analyse again".
* A manual choice (automatic, generated, edited, not AI) that always wins over the analysis and records who made it and when.
* Marker writing, on request: when a person knows an image was generated or edited with AI and the file does not say so, the plugin can add the IPTC Digital Source Type (and, optionally, the AI system used) to a JPEG or PNG. By default it creates a marked copy and never changes the image; writing into the image's own files is an opt-in setting with no backup and no undo. It only adds, never removes or replaces a value, and never writes to a file with C2PA. It records a declaration; it does not certify provenance.
* A status icon over Media Library grid thumbnails for images generated (a star) or edited (a magic wand) with AI, also read by screen readers.
* A status column and filter in the Media Library list view, and a filter by provenance metadata: IPTC and C2PA, IPTC only, C2PA only, or neither.
* Media > AI analysis: what needs attention first (images to review, errors, never analysed, analysed with earlier detection rules), counts per status and per provenance metadata, the ten AI tools mentioned most in the metadata (a name does not prove the tool was used), and a resumable Library scan in batches, with pause, resume, cancel, a final report and a CSV export with the provenance metadata, AI tools and deciding signal of each image.
* Media > AI analysis > How it works, for everyone who can upload media: what is read, what each marker leads to and what the plugin cannot tell.
* `wp aimi scan` for WP-CLI, with `--scope`, `--ids`, `--dry-run` and `--url` on a network.
* A frontend label for images generated or edited with AI, never for those that only need review: added to core Image blocks (off by default) or printed by the theme with `aimi_render_label()`. On Image blocks the label is tied to its image for screen readers.
* Configurable, translatable label texts. Translations come from translate.wordpress.org.
* Single site and multisite, with settings per site.

= Optional signature verifier: an external program =

Without it, every C2PA signature is shown as "Not verified". The optional verifier runs the official `c2patool` program on the server to check signatures.

* It is **off by default**. It runs only when the site owner installs `c2patool` themselves and defines `AIMI_C2PATOOL_PATH` in `wp-config.php` with the binary's absolute path.
* The plugin **neither bundles nor downloads** the binary.
* It starts the binary with PHP's `proc_open()`: with an argument array and **no shell**, a cleaned environment, a 10 second time limit and an 8 MiB output cap.
* It uses the plugin's own settings file, which turns off network hosts, remote manifest fetching, OCSP fetching and identity decoding: it is **configured not to use the network**.
* Tested with c2patool v0.29.1. The official Linux build runs only on x86_64 and needs glibc 2.38 or later. On any failure the signature stays "Not verified".
* The check runs right after the upload in a single WP-Cron event, so it depends on WP-Cron; a check WP-Cron never ran is picked up by the next Library scan.

= Privacy =

The plugin sends nothing to any external service and never downloads files. Prompts found in images are not stored, only the fact that they are present. The analysis data is kept in hidden post meta and is not exposed by the public REST API.

= Limits =

* No visual detection: pixels are not examined, invisible watermarks (such as SynthID) are not detected (one that a C2PA manifest declares is only reported), and no external API is called.
* Metadata removed before the upload, or before this plugin was installed, cannot be recovered unless the original file is still on the server. Another plugin may still run first on upload.
* A different image written over an AI image outside WordPress (by FTP, say) keeps the old AI status until a person changes it.
* Images used as CSS backgrounds or outside the core Image block must be labelled by the theme, with `aimi_render_label()`.
* WPML is not integrated yet: each media duplicate is analysed on its own, and a manual choice does not carry over to the other duplicates.
* Files kept only on remote storage (such as S3) are not downloaded: they get an analysis error.
* Marker writing works on JPEG and PNG only. Written into the image's own files, it cannot be undone. Extra files made by other plugins (WebP copies, CDN variants) are not written.
* The label on core Image blocks was checked on Twenty Twenty-Five (a block theme) only; classic themes were not checked on a real install. In an uncropped core Gallery, on a very short image the core caption already covers most of it, and the label sits over that area.

== Installation ==

1. Upload the plugin through Plugins > Add New > Upload Plugin, or into `wp-content/plugins/`, and activate it.
2. New uploads are analysed from then on. To analyse existing images, go to Media > AI analysis and start a scan, or run `wp aimi scan`.
3. Optional: in Media > AI analysis > Settings, turn on the label for core Image blocks and adjust its texts.
4. Optional: install `c2patool` on the server and define `AIMI_C2PATOOL_PATH` to check C2PA signatures.

On Bedrock, the plugin can be installed with Composer as `toms15/ai-media-inspector` from its GitHub repository; that copy also carries an Italian translation.

== Frequently Asked Questions ==

= An image shows "No marker found". Is it not AI? =

Not necessarily. Many tools write no marker, and many sites, optimizers and social networks strip metadata. If you know AI was used, declare it with the manual choice.

= Does the plugin make my site compliant with the AI Act? =

No. It helps you find and disclose AI-generated or AI-edited images; what to disclose, and how, remains your decision.

= Why does an image with Content Credentials (C2PA) not show as AI? =

C2PA records provenance, and cameras and editing tools sign images too. Only an AI Digital Source Type inside it counts as an AI marker.

= How do I show the label in my theme? =

Use `aimi_render_label( $attachment_id )`, which returns escaped HTML or an empty string. `aimi_get_label()` returns the plain text and `aimi_get_status()` the status code. The `aimi_label_html` filter changes the HTML. To tie the label to its image for screen readers, wrap it in an element with a unique `id` and add that `id` to the image's `aria-describedby`, or to the link's when the image is inside one.

= What happens to the data when I delete the plugin? =

It stays, unless "Delete this site's data when the plugin is deleted" is on in Media > AI analysis > Settings. On a network, each site follows its own setting.

== Screenshots ==

1. Media Library grid: a star marks images generated with AI, a magic wand images edited with AI. Images without an icon may still be AI: "No marker found" does not mean "not AI".
2. The "AI analysis" section in the media modal: status, signals, C2PA presence (provenance information, signature not verified) and technical details.
3. A manual choice for an image with no marker, with who made it and when. No scan overwrites it.
4. The Media Library list view, with the "AI analysis" column and the status filter.
5. Media > AI analysis: images by status and the final report of a Library scan.
6. The frontend label on a core Image block, for an image generated with AI.

== Changelog ==

= 1.0.1 =
* Marker writing, on request: when you know an image was generated or edited with AI and the file does not say so, the plugin can add the IPTC Digital Source Type (and, optionally, the AI system used) to a JPEG or PNG. It makes a marked copy by default; writing into the image's own files is an opt-in setting, with no backup and no undo.
* A status icon over Media Library grid thumbnails shows which images were generated or edited with AI, also to screen readers.
* The frontend label on Image blocks is now tied to its image, so screen readers announce it with the image. Themes can do the same with `aimi_render_label()`.
* AI markers in images that other plugins convert, resize or compress on upload are now read from the original file, before those plugins can strip them.
* When an optimizer later rewrites a file without its metadata, the AI status found before stays, and the technical details say the file changed. If the image now points to another file with no marker (after a conversion, say), it is set to "Needs review", and the technical details show the earlier result. A real replacement is still analysed as a new image.

= 1.0.0 =
* First release: metadata analysis on upload, Media Library section, column and filter, Library scan, WP-CLI command, frontend label, optional c2patool signature verifier, uninstall option.
