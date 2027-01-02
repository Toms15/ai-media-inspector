![Imprinta – AI Image Provenance](.wordpress-org/banner-1544x500.png)

# Imprinta – AI Image Provenance

Formerly AI Media Inspector.

[![Licence: GPLv2 or later](https://img.shields.io/badge/licence-GPLv2%2B-blue.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
![WordPress 6.6+](https://img.shields.io/badge/WordPress-6.6%2B-21759b.svg)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4.svg)
[![WordPress.org plugin version](https://img.shields.io/wordpress/plugin/v/imprinta-ai-image-provenance.svg)](https://wordpress.org/plugins/imprinta-ai-image-provenance/)
[![WordPress.org active installs](https://img.shields.io/wordpress/plugin/installs/imprinta-ai-image-provenance.svg)](https://wordpress.org/plugins/imprinta-ai-image-provenance/)
[![WordPress.org rating](https://img.shields.io/wordpress/plugin/rating/imprinta-ai-image-provenance.svg)](https://wordpress.org/plugins/imprinta-ai-image-provenance/)

WordPress plugin that looks for AI-generation markers in image metadata (IPTC Digital Source Type and AI fields, C2PA manifests, the AIGC label, generation parameters, known generator names, AI mentions in free text), stores the result, shows it in the Media Library and can display a label on the frontend.

> **No marker found does not mean "not AI".** Metadata can be missing, stripped by an optimizer or a social network, or never written. The plugin reports "No marker found", and only a person can declare an image not AI.
>
> **The plugin supports disclosure; it does not guarantee compliance** with the EU AI Act or any other rule. What to disclose, and how, stays the site owner's decision.

The specification is [issue #1](https://github.com/Toms15/imprinta-ai-image-provenance/issues/1); domain terms are defined in [`GLOSSARY.md`](GLOSSARY.md) and implementation decisions in [`docs/adr/`](docs/adr/).

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Updating from 1.0.x](#updating-from-10x)
- [What it does](#what-it-does)
- [Screenshots](#screenshots)
- [Settings](#settings)
- [PHP API](#php-api)
- [Hooks and filters](#hooks-and-filters)
- [Sage (Blade) example](#sage-blade-example)
- [WP-CLI](#wp-cli)
- [Optional signature verifier (c2patool)](#optional-signature-verifier-c2patool)
- [Multisite](#multisite)
- [Uninstall](#uninstall)
- [Privacy and security](#privacy-and-security)
- [Limits](#limits)
- [What is tested](#what-is-tested)
- [Changelog](#changelog)
- [Development](#development)

## Requirements

- WordPress 6.6 or later, single site or multisite
- PHP 8.2 or later
- No other plugin. ACF is not needed.

## Installation

### Standard WordPress

1. Build the plugin zip from a checkout: `npm run zip` writes `build/imprinta-ai-image-provenance.zip` (see [docs/development.md](docs/development.md#build)).
2. In WordPress, go to **Plugins > Add New > Upload Plugin**, upload the zip and activate it.

The distributed plugin has no `vendor/` folder: it loads its own classes.

Activation analyses nothing by itself. New uploads are analysed from then on; to analyse the existing Media Library, run a scan from **Media > AI analysis** or with `wp imprinta scan`.

### Bedrock / Composer

The package is `toms15/imprinta-ai-image-provenance`, of type `wordpress-plugin`, so Bedrock installs it in `web/app/plugins/`. Add the repository and require it:

```json
{
	"repositories": [
		{ "type": "vcs", "url": "https://github.com/Toms15/imprinta-ai-image-provenance" }
	]
}
```

```sh
composer require toms15/imprinta-ai-image-provenance:^1.0
wp plugin activate imprinta-ai-image-provenance
```

With Composer the plugin uses Composer's autoloader. It has no runtime dependencies.

### Translations

The interface is in English, with the text domain `imprinta-ai-image-provenance`. Translations come from translate.wordpress.org as language packs, which WordPress installs in `wp-content/languages/plugins/` and loads by itself; `wp language plugin install imprinta-ai-image-provenance it_IT` installs one by hand.

The repository also carries an Italian translation in `languages/` (`.po` and `.mo`), the starting point for translate.wordpress.org. The plugin does not load it itself: on an install from the repository, Bedrock included, WordPress 6.8 and later find it through the `Domain Path` header (7.2 and later when the plugin is network-activated); earlier versions show the plugin in English until the language pack is installed. A language pack always wins over the bundled file.

The zip built for WordPress.org (`npm run zip`) leaves the `.po` and `.mo` files out and keeps only the template, `languages/imprinta-ai-image-provenance.pot`. Without a language pack it runs in English.

## Updating from 1.0.x

Version 1.1.0 brings new detection rules (**Rules version 1.1**), which find markers that 1.0.x did not look for. Images already analysed stay valid and keep their status, and the label that goes with it, until they are scanned again. Nothing is scanned automatically, so **scan them once after the update**:

- **In the admin** (`manage_options`): in **Media > AI analysis**, "What needs attention" says how many images were analysed with earlier detection rules. Its link selects "Only images analysed with earlier detection rules" in the Library scan; then press **Start scan**.
- **With WP-CLI**: `wp imprinta scan --scope=earlier-rules`, preceded by the same command with `--dry-run` to see which images it would analyse. On a network, run it for each site with `--url`.

The scan never changes a manual choice. Some images may go from "No marker found" to "Generated with AI" or "Needs review"; where the site shows labels, those now "Generated with AI" get one. An image that another plugin rewrote without its metadata keeps its earlier result: its markers are no longer in the file to be read again.

A site that removes `Adobe Firefly` from the `imprinta_known_generators` list must now remove `Firefly`: see [the filter](#imprinta_known_generators-filter).

## What it does

![Media Library grid: a star marks images generated with AI, a magic wand images edited with AI; images without an icon may still be AI](.wordpress-org/screenshot-1.png)

### Analysis

Each new image is analysed while it is uploaded, on every upload path (Media Library, block editor, REST API, sideload, `wp media import`). The plugin reads only the metadata containers, with bounded reads, and never changes the file. An error never blocks the upload. The only time the plugin writes into an image file is [Marker writing](#marker-writing), when a person asks for it.

| Format | Containers read |
| --- | --- |
| JPEG | APP1 (EXIF, XMP, Extended XMP), APP11 (JUMBF/C2PA, also across several segments), APP13 (IPTC), comments (COM) |
| PNG | `iTXt`, `tEXt`, `zTXt` (also compressed), with the XMP, EXIF and IPTC profiles and the single XMP properties ImageMagick keeps there, `eXIf`, `caBX` |
| WebP | `EXIF`, `XMP `, `C2PA` chunks |
| AVIF, HEIC/HEIF | EXIF and XMP items, C2PA box |

Signals, from the strongest; when a file has several, the highest in the list decides the status:

1. **IPTC Digital Source Type**, in the active C2PA manifest, then in XMP: `trainedAlgorithmicMedia` means generated, `compositeWithTrainedAlgorithmicMedia` and `compositeSynthetic` mean edited, `composite` and `virtualRecording` need review. `algorithmicMedia` alone is not generative AI. A PNG converted by ImageMagick can keep the value only in a text chunk of its own (`Iptc4xmpExt:DigitalSourceType`): it counts the same, with medium confidence, just below XMP.
2. **An AIGC label** (GB 45438-2025, written by Chinese providers), in XMP, EXIF `UserComment` or a PNG `AIGC` text chunk: generated, medium confidence, only when its `Label` is 1; any other value or an unreadable label gives "Needs review", and then ranks lower, with the IPTC AI fields (5). It is separate from IPTC and C2PA, and is not the label the plugin can show on the frontend. The codes in it are never stored.
3. **Generation parameters**, recognised by their structure: generated, medium confidence. In PNG text, those of Stable Diffusion web UIs, ComfyUI, InvokeAI and NovelAI; in EXIF (JPEG, WebP, AVIF, HEIC and PNG), those of Stable Diffusion web UIs, ComfyUI and NovelAI. The prompt itself is never stored.
4. **An AI marker in a C2PA ingredient**, a file this one was made from: its own status when this file is an edit of it, "Edited with AI" when a generated or edited ingredient was placed into this file, otherwise "Needs review".
5. **An IPTC AI field** (IPTC 2025.1, in XMP or in the PNG text chunks ImageMagick copies it to), AI System Used or AI Prompt Information, when filled in: "Needs review", because it says AI was used, not whether the image was generated or edited. Only the field's name is stored, and the names of the known tools found in AI System Used. AI Prompt Writer Name and AI System Version Used are information only.
6. **A known generator name** in a software or creator-tool field (XMP Creator Tool and Software, also in the PNG text chunks ImageMagick copies them to, EXIF Software, PNG `Software` text, IPTC Originating Program, and the claim generator and the actions' `softwareAgent` in the active C2PA manifest): "Needs review", never "Generated". The built-in list, which the `imprinta_known_generators` filter can change: Automatic1111, ChatGPT, ComfyUI, DALL-E, DALL·E, Firefly, FLUX, Fooocus, Gemini, GPT-4o, gpt-image, Grok, Ideogram, Imagen, InvokeAI, Kling, Leonardo.Ai, Midjourney, NovelAI, OpenAI, Recraft, Runway, RunwayML, SD.Next, Seedream, Stable Diffusion.
7. **An AI mention in free text** (description, title, headline, credit, instructions, comments): a tool name that is not an ordinary word, such as Midjourney, or a phrase in English or Italian such as "AI generated". "Needs review", never "Generated" (lists in the `imprinta_ai_mention_names` and `imprinta_ai_mention_phrases` filters). "Not AI generated" is ignored, and is no proof that the image is not AI. Only the field and the listed name or phrase are stored, never the text around them.

A C2PA manifest alone is **not** a sign of AI: cameras sign photos too. It is shown as separate provenance information, and its signature is "Not verified" unless the [optional verifier](#optional-signature-verifier-c2patool) checked it. The signals found are listed in the technical details, where up to 32 are kept, the strongest first: the deciding signal; then the other AI signals, called "Confirmations" when IPTC or C2PA already gives "Generated" or "Edited", otherwise "Other AI traces"; then, under "Other information", those that conflict with the detected status, do not count towards it or are not AI markers, each with its reason.

When the active C2PA manifest declares an invisible watermark, such as Adobe TrustMark, the technical details say so, with the name of its algorithm. It is information only: the plugin does not look for the watermark in the pixels, and a declared watermark does not mean the image is AI and never changes the status.

The plugin analyses the original file (`wp_get_original_image_path()`), before WordPress scales it. When only a processed copy was available (a browser-made JPEG of a HEIC, a `-scaled` copy), the result is **provisional** and is never shown or counted as a final "No marker found". When the file is replaced, the analysis becomes stale and is redone.

#### Plugins that convert, resize or compress images

These plugins often rewrite the file without its metadata. The plugin therefore reads every upload before they can change it, and keeps what it found:

- **Changed during the upload:** the result read at the start stands.
- **Changed later, with no marker left:** "Generated", "Edited" and "Needs review" stay, and so does the frontend label. The technical details say that the file was changed after it was read. If the image now points to another file (a conversion, or a crop that drops the metadata), the next analysis gives "Needs review" and the technical details show the earlier result.
- **A marker in the changed file** gives that file its own result.
- **A real replacement** (Enable Media Replace, `wp media replace`) is analysed as a new image, even when the image it replaces was never analysed.

A manual choice always wins.

### Statuses

| Code | Shown as |
| --- | --- |
| `generated` | Generated with AI |
| `edited` | Edited with AI |
| `review` | Needs review |
| `no_marker` | No marker found (never "not AI") |
| `provisional` | Provisional: only a processed version analysed |
| `unsupported` | Unsupported format |
| `error` | Analysis error (missing, unreadable or damaged file) |
| `not_scanned` | Not analysed yet |
| `not_ai` | Not AI (declared by a person) |

The **manual choice** (`auto`, `generated`, `edited`, `not_ai`) is stored apart from the analysis with who made it and when. It always wins, and no scan overwrites it. Only a manual choice can say `not_ai`.

### In the admin

- **Single media item**: an "AI analysis" section in the Media Library modal and on the attachment edit screen, with the status, signal type, confidence, tool, creation date, one row for IPTC and one for C2PA (each says whether it declares AI, is present without declaring it, or was not found), signature state, analysed file, analysis date, any error, a "Technical details" disclosure, the manual choice and an "Analyse again" button. It updates without reloading the page. Other plugins can add fields and content to it ([`imprinta_analysis_section`](#imprinta_analysis_section-action)). It needs `upload_files` and `edit_post` on the attachment.
- **Media Library grid view**: a status icon over the thumbnail of each image whose effective status is "Generated with AI" (a four-pointed star) or "Edited with AI" (a magic wand), read by screen readers with the thumbnail. It follows a manual choice without reloading the page. The toolbar has the same status and provenance filters as the list view, beside the type and date filters.
- **Marker writing**: see [below](#marker-writing).
- **Media Library list view**: an "AI analysis" column, a status filter and a provenance filter, which combine; the grid view has the same two filters, and each keeps the same images in both views. The provenance filter lists images with IPTC and C2PA, IPTC only, C2PA only or neither, those with C2PA online only (a subset), and those to analyse again because earlier detection rules read them. It says which metadata is there, not that it declares AI.
- **Media > AI analysis > Scan** (`manage_options`): it opens with what needs attention (images to review, errors, never analysed, analysed with earlier detection rules), each linked to the filtered library or to the matching scan scope, and correct again when a scan ends; "No image waiting for review" does not mean that no image is AI. Then counts per status and per provenance combination, linked to the filtered library, and a Library scan in batches over REST, with progress, Pause, Resume and Cancel. The scan survives closing the page, is guarded by an expiring lock, and a problematic file never stops it. Scope: images not analysed yet or changed since (default), only errors, only images analysed with earlier detection rules, or all. The page shows how many images were analysed with earlier rules; they keep their status until scanned again, and nothing is scanned automatically. It also lists the ten AI tools mentioned in most images' metadata, among those of the plugin's lists: a name does not prove the tool was used, and there is no filter by tool. A final report and a CSV export, protected against formula injection: one row per image with its status and, in the last columns, IPTC, C2PA, signature, AI tool, deciding signal, confidence and Rules version, never prompts, other text of the file or remote manifest addresses.
- **Media > AI analysis > Settings** (`manage_options`): see [Settings](#settings).
- **Media > AI analysis > How it works** (`upload_files`): what the plugin reads, what each Marker leads to, the precedence between Markers, the four provenance combinations and what the plugin cannot tell, from the Rule catalogue in the code ([ADR 0019](docs/adr/0019-how-it-works-tab-and-rule-catalogue.md)). It shows nothing from the site. People without `manage_options` see only this tab; the single-image section links to it.

### Marker writing

When a person knows that an image was generated or edited with AI and the file does not say so, the "AI analysis" section offers **Add an AI marker to the file** ([ADR 0018](docs/adr/0018-writing-the-digital-source-type.md)). It only adds metadata; it never removes, replaces or "cleans" anything.

- **When**: only while the detected status is neither "Generated with AI" nor "Edited with AI", whatever the manual choice. A manual choice of `generated` or `edited` preselects the origin. The REST route (`POST imprinta/v1/attachments/<id>/write-marker`) applies the same rule. It needs `upload_files` and `edit_post` on the attachment.
- **What**: XMP `Iptc4xmpExt:DigitalSourceType` with the full IPTC URI, `trainedAlgorithmicMedia` (Generated with AI) or `compositeWithTrainedAlgorithmicMedia` (Edited with AI), and, if given, the AI system name in `Iptc4xmpExt:AISystemUsed`. There is no choice for "no AI" or "unknown": IPTC has no value for them, and only a manual choice can say `not_ai`. Writing never changes the manual choice.
- **Adding only**: the same Digital Source Type already in the file means nothing is written, and the section says so. A different one (`digitalCapture`, or `generated` against `edited`) is refused and shown. The AI system name is written only when the field in the file is empty; a different name is refused, shown, and put in the form field. In a PNG this covers every place where the plugin reads these values, ImageMagick's XMP profile and property chunks included.
- **Refused**: files with an embedded C2PA manifest store or a remote manifest reference (writing would break their signature), Extended XMP, more than one XMP packet, XMP too large to rewrite, a JPEG whose index of other pictures (such as a preview) comes before the XMP to change, damaged structures (in a PNG, also a damaged ImageMagick XMP profile or property chunk that may hold one of these values), and a simple-format WebP whose own size is not the one WordPress recorded. JPEG, PNG and WebP (animated too) only; AVIF and HEIC are refused with a message naming the format. A refusal leaves every file as it was.
- **WebP**: a simple-format file becomes an extended-format one, which is where WebP keeps XMP. The image data is not touched. In a marked copy of a lossless WebP, the full-size image stays lossless, but the `-scaled` file and the sizes WordPress makes from it are lossy, because WordPress recognises a lossless WebP only in the simple format.
- **Marked copy** (default): a new Media Library image made from the Original file (never the `-scaled` one), named `<name>-ai.<ext>`, with the source's title, alternative text, caption, description and parent post, and none of the plugin's data. Its sizes are marked too; a size the plugin cannot write (another format) is left without the marker and named in the message. The source image is not changed.
- **Writing into the image's own files**: only when an administrator turns on the setting (off by default). The Original file, the `-scaled` file and every size are written as one transaction: each new file is complete before any is renamed into place, and a failure puts every file back. One file that cannot be written, such as a size in another format made by an optimizer, refuses them all, and the message names it. **No backup is kept and it cannot be undone**; the section asks for a confirmation first.
- **Afterwards**: the marked image is analysed again, and a write record (who, when, which value, which mode, the AI system name) is stored in post meta and shown only under "Technical details". It never reaches the frontend.
- **Label text with the tool name**: with an AI system name and "Name the AI system in the Label" checked, the marked image's label reads "Generated with {name}" or "Edited with {name}" instead of the site's text, on every label path. This changes the text only: whether a label is shown follows the usual rules.

A written marker records what a person declared. It does not certify where the image comes from, and it does not make a site compliant with the AI Act or any other rule.

### On the frontend

A **label** is shown only for images whose effective status is `generated` or `edited`, never for `review`, a provisional result or "No marker found". The theme prints it with the [PHP API](#php-api), or the plugin adds it when the [settings](#settings) say so: to images in content (core Image blocks and classic-editor images), and to featured images ([ADR 0020](docs/adr/0020-automatic-label-contexts.md)).

## Screenshots

The screenshots of the WordPress.org page, in [`.wordpress-org/`](.wordpress-org/).

![Media Library grid with AI status icons](.wordpress-org/screenshot-1.png)

1. Media Library grid: a star marks images generated with AI, a magic wand images edited with AI. Images without an icon may still be AI: "No marker found" does not mean "not AI".

![The AI analysis section in the media modal](.wordpress-org/screenshot-2.png)

2. The "AI analysis" section in the media modal: status, what IPTC and C2PA each say, signature (not verified), and technical details with the deciding signal first.

![A manual choice for an image with no marker](.wordpress-org/screenshot-3.png)

3. A manual choice for an image with no marker, with who made it and when. No scan overwrites it.

![Media Library list view with the AI analysis column, the status filter and the provenance filter](.wordpress-org/screenshot-4.png)

4. The Media Library list view, with the "AI analysis" column, the status filter and the provenance metadata filter.

![The Media > AI analysis screen with a Library scan report](.wordpress-org/screenshot-5.png)

5. Media > AI analysis: what needs attention, images by status and by provenance metadata, the AI tools mentioned in the metadata, and the final report of a Library scan. A name does not prove the tool was used.

![The frontend label on a core Image block](.wordpress-org/screenshot-6.png)

6. The frontend label on a core Image block, for an image generated with AI.

![The How it works tab](.wordpress-org/screenshot-7.png)

7. Media > AI analysis > How it works: what the plugin reads, what each marker leads to and what it cannot tell.

## Settings

Media > AI analysis > Settings, stored per site in the `imprinta_settings` option:

| Setting | Default |
| --- | --- |
| Add the label to images in content | Off |
| Add the label to featured images | Off |
| Text for generated images | Empty: "Generated with AI", translated |
| Text for edited images | Empty: "Edited with AI", translated |
| Load the minimal label style | On |
| Label style: Dark or Light | Dark |
| Label size: Small, Medium or Large | Medium |
| Write the AI marker into the image's own files (see [Marker writing](#marker-writing)) | Off: a marked copy is created instead |
| Delete this site's data when the plugin is deleted | Off |

With the label on images in content, an Image block's image and its link are wrapped together with the label, which sits over the image at the bottom right; the caption stays outside the wrapper, and a block that already has the label is left alone. Images in a Gallery get it the same way; when the Gallery lays its caption over the image, the label moves to the top right. Classic-editor images (`<img class="wp-image-123">`) get the same wrapper, as a `<span>` that takes over the image's alignment class.

Featured images have their own setting because themes often style them in their own way, and the wrapper can change their layout: check the site after turning it on. It covers `the_post_thumbnail()` and the Post Featured Image block. A theme that already prints `imprinta_render_label()` beside its featured image would show two labels: use one or the other.

The minimal style (`assets/css/label.css`) loads only on pages that print a label. It holds the label's style and size, which apply to every label of the site, `imprinta_render_label()` included. Small is not recommended on large images: the label must stay clear and recognisable. Turn the minimal style off to style these classes in the theme; the style and size settings then change only the classes:

| Class | On |
| --- | --- |
| `imprinta-label` | The label (`<span>`) |
| `imprinta-label--generated`, `imprinta-label--edited` | The label, by status |
| `imprinta-label--dark`, `imprinta-label--light` | The label, by the style in the settings |
| `imprinta-label--small`, `imprinta-label--medium`, `imprinta-label--large` | The label, by the size in the settings |
| `imprinta-label-wrap` | The wrapper around an image and its label |

## PHP API

Global functions, available once plugins are loaded. Check with `function_exists()` in a theme that must also run without the plugin.

```php
imprinta_get_status( int $id ): string
```

The effective status code of an attachment (see [Statuses](#statuses)); `not_scanned` for anything that is not an image attachment.

```php
imprinta_get_analysis( int $id ): ?array
```

The stored analysis of an image as plain data, or `null` when there is no analysis or `$id` is not an image attachment. It reads only what is stored: it never opens the file or starts an analysis.

| Key | Type | |
| --- | --- | --- |
| `detected_status` | `string` | What the file says: `generated`, `edited`, `review`, `no_marker`, `unsupported` or `error` |
| `effective_status` | `string` | As `imprinta_get_status()`: the manual choice when there is one, otherwise the detected status, with `provisional` for a provisional `no_marker` |
| `provisional` | `bool` | Whether only a processed version of the upload was read, so the result is not final yet |
| `error` | `string` or `null` | Why the analysis failed, in English, or what a partial read could not read |
| `analysed_at` | `DateTimeImmutable` | When the analysis ran |
| `signature_state` | `string` | C2PA signature: `unsigned` (no C2PA), `not_verified`, `valid`, `untrusted` or `invalid` |
| `ingredient_failure` | `bool` | Whether the signature check failed only for a file the image was made from |
| `signals` | `array` | A list of what was found, at most 32 entries, each with `kind`, `value`, `container`, `confidence` and `scope` (`string`) and `field` (`string`, or `null` unless `kind` is `ai_mention`) |
| `manual_choice` | `array` | `choice` (`string`), `user_id` (`int` or `null`) and `made_at` (`DateTimeImmutable` or `null`); `auto` with two `null` when none was made |
| `write_record` | `array` or `null` | The marker the plugin wrote into the file, if it did: `origin` (`generated` or `edited`), `mode` (`copy` or `original`), `user_id` (`int`), `made_at` (`DateTimeImmutable`), `ai_system` (`string` or `null`) and `names_system` (`bool`, whether the label names it) |
| `versions` | `array` | `detector` (`string`), `rules` and `verifier` (`string` or `null`) |

The values of `kind`, `container`, `confidence` and `scope` are codes, and a later version may add new ones, as it may add keys: ignore those you do not know. Some texts, such as a signal's `value`, come from the file: **escape them on output**. Prompts and raw metadata are never stored, so they are never here. Dates are in UTC.

`no_marker` never means "not AI": only a manual choice can say `not_ai`.

```php
$analysis = imprinta_get_analysis( $id );
if ( null !== $analysis && 'review' === $analysis['effective_status'] && ! $analysis['provisional'] ) {
	foreach ( $analysis['signals'] as $signal ) {
		echo esc_html( $signal['kind'] . ': ' . $signal['value'] );
	}
}
```

```php
imprinta_get_label( int $id ): ?string
```

The label text, plain and **unescaped**, or `null` unless the effective status is `generated` or `edited`. Escape it on output.

```php
imprinta_render_label( int $id ): string
```

The label's HTML, already escaped and passed through `imprinta_label_html`; `''` when the image gets no label. Loads the minimal style when it is on.

```php
// Classic theme template.
$id = get_post_thumbnail_id();
echo '<div class="imprinta-label-wrap">';
echo wp_get_attachment_image( $id, 'large' );
echo imprinta_render_label( $id ); // Escaped by the plugin.
echo '</div>';
```

To tie the label to its image for screen readers, as the automatic label does, wrap `imprinta_render_label()` in an element with a unique `id` and add that `id` to the `aria-describedby` of the image (for example through the `$attr` argument of `wp_get_attachment_image()`), or of the link when the image is inside one; the label stays visible page text.

```php
imprinta_set_manual_choice( int $id, string $choice, int $user_id, array $context = array() ): true|WP_Error
```

Records a person's manual choice about an image, as "Save choice" does: `$choice` is `generated`, `edited`, `not_ai` or `auto` (back to the detected status), `$user_id` the person who declares it. Returns `true`, or a `WP_Error` and stores nothing:

| Error code | When |
| --- | --- |
| `imprinta_invalid_attachment` | `$id` is not an image attachment |
| `imprinta_invalid_choice` | `$choice` is none of the four values |
| `imprinta_invalid_user` | `$user_id` is not an existing user |
| `imprinta_invalid_context` | `$context` does not have the shape below. The message says which value is wrong and why; its key is the `key` in the error's data, `''` when there are too many values |
| `imprinta_manual_choice_refused`, or the code another plugin gives | Refused through [`imprinta_allow_manual_choice`](#imprinta_allow_manual_choice-filter) |

**It does not check capabilities.** Check first that the user may edit the image, and call it only for a decision a person made: an automatic result must never be recorded as `not_ai`.

`$context` carries optional values to the filter and the action below, such as a reason typed by the person. The plugin checks their shape and never stores them: at most 20 values, each a boolean, a finite number or a UTF-8 text of up to 8192 bytes, under a key of up to 64 lowercase letters, digits, `_` and `-` that starts with a letter. No nested arrays. Prefix your keys, because every plugin shares the same context.

```php
if ( user_can( $user_id, 'edit_post', $id ) ) {
	$result = imprinta_set_manual_choice( $id, 'not_ai', $user_id, array( 'my_plugin_reason' => $reason ) );
	if ( is_wp_error( $result ) ) {
		$message = $result->get_error_message(); // Escape it on output.
	}
}
```

## Hooks and filters

### `imprinta_label_html` (filter)

Filters the label's HTML. Return `''` to show no label. The result is printed as is: return escaped HTML. Where the plugin adds the label by itself, `$html` carries an `id` that ties the label to its image for screen readers: keep it, as the example does. A label rebuilt without it is still shown, but no longer tied to the image. A label rebuilt by the filter still follows the style and size settings as long as it keeps the class `imprinta-label`: the plugin adds the status, style or size class when the label has none of that kind. One the filter picks on purpose, such as `imprinta-label--light` on a dark site, is kept. Without `imprinta-label`, the HTML stays exactly as returned.

| Parameter | Type | |
| --- | --- | --- |
| `$html` | `string` | The label's HTML, escaped; with an `id` where the plugin adds it by itself |
| `$attachment_id` | `int` | Attachment ID |
| `$status` | `string` | `generated` or `edited` |
| `$text` | `string` | The label text, unescaped |

```php
add_filter(
	'imprinta_label_html',
	static function ( string $html, int $attachment_id, string $status, string $text ): string {
		// Change the class and keep the rest, the id included.
		$tags = new WP_HTML_Tag_Processor( $html );
		if ( $tags->next_tag() ) {
			$tags->set_attribute( 'class', 'badge badge--' . $status );
		}

		return $tags->get_updated_html();
	},
	10,
	4
);
```

### `imprinta_known_generators` (filter)

Filters the generator names looked for in the fields that state the software used: EXIF Software, XMP CreatorTool and `tiff:Software`, IPTC Originating Program, PNG Software, and the claim generator and the actions' `softwareAgent` in the active C2PA manifest. A value that names several counts as one AI tool: the first product named, or the vendor (`OpenAI`) when it names no product. A name added with this filter always counts as a product, never as a vendor: with "Adobe" added, the value "Adobe Firefly" gives "Adobe" instead of "Adobe Firefly". A name matches as a whole word, ignoring case; a match alone gives "Needs review", never "Generated". The names are also looked for in the IPTC AI System Used field, only to count the image under that AI tool. At most 200 names of up to 100 bytes are kept; returning anything but an array keeps the built-in list.

```php
add_filter(
	'imprinta_known_generators',
	static function ( array $names ): array {
		$names[] = 'My In-House Generator';

		return $names;
	}
);
```

Since 1.1.0 the built-in list holds `Firefly` instead of `Adobe Firefly`. It still matches "Adobe Firefly", but code that removes `Adobe Firefly` from the list must now remove `Firefly`.

The list is read when an image is analysed. Changing it does not make existing analyses stale: run a scan of all images to apply it to them.

### `imprinta_ai_mention_names` and `imprinta_ai_mention_phrases` (filters)

Filter the tool names and the phrases looked for in free text: descriptions, titles, headlines, credits, instructions and comments in XMP, IPTC, EXIF, PNG text and JPEG comments. They are separate from `imprinta_known_generators`: free text gives no context, so add only names that are not ordinary words. Entries match as whole words, ignoring case, and a space also matches a hyphen; a phrase right after a negation in English or Italian is ignored. A match alone gives "Needs review", never "Generated". A name found, unlike a phrase, is also counted under that AI tool in Media > AI analysis. The same limits apply: at most 200 entries of up to 100 bytes (the built-in phrases are 119), and anything but an array keeps the built-in list.

```php
add_filter(
	'imprinta_ai_mention_phrases',
	static function ( array $phrases ): array {
		$phrases[] = 'erzeugt mit KI';

		return $phrases;
	}
);
```

### `imprinta_allow_manual_choice` (filter)

Runs before every save of a manual choice, from the admin or from `imprinta_set_manual_choice()`, and can refuse it. Return a `WP_Error` to refuse: nothing is stored, and the caller receives the error. In the admin its message is shown to the person, so write it for them; the HTTP status is the `status` in the error's data when it is between 400 and 599, otherwise 422. Any value other than `true`, an empty `WP_Error` included, refuses too, with a generic message. To leave the decision as it is, return `$allowed`, which may already be another plugin's refusal.

| Parameter | Type | |
| --- | --- | --- |
| `$allowed` | `true` or `WP_Error` | `true`, or an earlier callback's refusal |
| `$attachment_id` | `int` | Attachment ID |
| `$choice` | `string` | The new choice: `auto`, `generated`, `edited` or `not_ai` |
| `$earlier` | `array` | The record it would replace: `choice` (`string`), `user_id` (`int` or `null`) and `made_at` (`DateTimeImmutable` or `null`). `auto` with two `null` when none was made |
| `$user_id` | `int` | Who declares it |
| `$context` | `array` | The values sent with the choice, **not sanitized**: sanitize them before storing and escape them on output |

```php
add_filter(
	'imprinta_allow_manual_choice',
	static function ( $allowed, int $attachment_id, string $choice, array $earlier, int $user_id, array $context ) {
		if ( true === $allowed && 'not_ai' === $choice && '' === trim( (string) ( $context['my_plugin_reason'] ?? '' ) ) ) {
			return new WP_Error( 'my_plugin_reason_missing', __( 'Say why this image is not AI.', 'my-plugin' ), array( 'status' => 400 ) );
		}

		return $allowed;
	},
	10,
	6
);
```

### `imprinta_manual_choice_saved` (action)

Fires after a manual choice is saved, also when it repeats the earlier one. It does not fire after a refusal.

| Parameter | Type | |
| --- | --- | --- |
| `$attachment_id` | `int` | Attachment ID |
| `$choice` | `string` | The new choice |
| `$earlier` | `array` | The record it replaced, as in the filter |
| `$user_id` | `int` | Who declared it |
| `$made_at` | `DateTimeImmutable` | When, in UTC |
| `$context` | `array` | The values sent with the choice, **not sanitized**, as in the filter |

```php
add_action(
	'imprinta_manual_choice_saved',
	static function ( int $attachment_id, string $choice, array $earlier, int $user_id, DateTimeImmutable $made_at, array $context ): void {
		error_log( "Image $attachment_id: {$earlier['choice']} to $choice by user $user_id at " . $made_at->format( DATE_ATOM ) );
	},
	10,
	6
);
```

### `imprinta_analysis_saved` (action)

Fires after the analysis of an image is stored, or changes without a new read, once everything is stored:

- after every analysis (upload, file replaced, scan, "Analyse again", marker writing), also when the result is the same as before. A signature check that runs as part of the analysis is included: the action fires once, after the check. A marked copy fires first as a new upload, with `write_record` `null`, then again with its `write_record`;
- when the stored result changes without reading the file again: a signature checked later by WP-Cron, a result that becomes provisional or final while the block editor completes an upload;
- for every other attachment that uses the same file, when that file is replaced: once per attachment.

One upload can change the result more than once, for example when another plugin rewrites the file: each change fires the action, and the last one is what stands. Check `provisional` before acting on a result as final. A manual choice does not fire it: use [`imprinta_manual_choice_saved`](#imprinta_manual_choice_saved-action).

| Parameter | Type | |
| --- | --- | --- |
| `$attachment_id` | `int` | Attachment ID |
| `$analysis` | `array` | What is stored now, in the shape [`imprinta_get_analysis()`](#php-api) returns |
| `$earlier` | `array` or `null` | What was stored before, in the same shape; `null` when there was no analysis |

```php
add_action(
	'imprinta_analysis_saved',
	static function ( int $attachment_id, array $analysis, ?array $earlier ): void {
		$before = $earlier['detected_status'] ?? 'not_scanned';
		if ( $before !== $analysis['detected_status'] ) {
			error_log( "Image $attachment_id: $before to {$analysis['detected_status']}" );
		}
	},
	10,
	3
);
```

During an upload it can fire before WordPress has saved the attachment's file and metadata: use the data passed, and keep the callback fast, because a scan runs it for every image. An exception in a callback is caught, so that it never stops an upload or a scan, and reported as a PHP warning when `WP_DEBUG` is on.

If PHP stops during an analysis, the action may not fire for it, and the next one has the result already stored as `$earlier`. A plugin that keeps a history should compare `$analysis` with the last data it recorded, not only with `$earlier`.

### `imprinta_marker_written` (action)

Fires after a [marker writing](#marker-writing) succeeds, in both modes, once the written image is analysed again and its write record is stored: `imprinta_get_analysis( $attachment_id )` already gives the new result. It does not fire after a refusal, or when the file already carried the values and nothing was written.

| Parameter | Type | |
| --- | --- | --- |
| `$source_id` | `int` | Attachment the writing was asked for |
| `$attachment_id` | `int` | Attachment written to: the new marked copy, or the same as `$source_id` when the marker goes into the image's own files |
| `$write_record` | `array` | What was written, by whom and when: the `write_record` that [`imprinta_get_analysis()`](#php-api) returns for `$attachment_id` |

```php
add_action(
	'imprinta_marker_written',
	static function ( int $source_id, int $attachment_id, array $write_record ): void {
		$target = 'copy' === $write_record['mode'] ? "its marked copy $attachment_id" : 'its own files';
		error_log( "Image $source_id: {$write_record['origin']} written to $target by user {$write_record['user_id']}" );
	},
	10,
	3
);
```

[`imprinta_analysis_saved`](#imprinta_analysis_saved-action) fires first, for `$attachment_id`. An exception in a callback is caught, because the files are already written, and reported as a PHP warning when `WP_DEBUG` is on.

### `imprinta_analysis_section` (action)

Prints fields and read-only content in the "AI analysis" section of an image, in the media modal and on the attachment edit screen, between the manual choice and "Save choice". With nothing hooked, the section is unchanged.

| Parameter | Type | |
| --- | --- | --- |
| `$attachment_id` | `int` | Attachment ID of an image the current user can edit |

```php
add_action(
	'imprinta_analysis_section',
	static function ( int $attachment_id ): void {
		printf(
			'<p><label for="my-plugin-reason-%1$d">%2$s</label> <input type="text" id="my-plugin-reason-%1$d" data-imprinta-context="my_plugin_reason" maxlength="500"></p>',
			$attachment_id,
			esc_html__( 'Reason', 'my-plugin' )
		);
	}
);
```

**Fields.** "Save choice" sends the value of every form control that has a `data-imprinta-context` attribute, under that attribute's value, as the `$context` of [`imprinta_allow_manual_choice`](#imprinta_allow_manual_choice-filter) and [`imprinta_manual_choice_saved`](#imprinta_manual_choice_saved-action). The keys and limits are those of [`$context`](#php-api): `my_plugin_reason` is valid, `my_plugin[reason]` is not. Use each key once, except for the radio buttons of one group. Leave out the `name` attribute, which would also submit the field with the edit screen's form; only radio buttons need one, to form a group.

| Control | Value sent |
| --- | --- |
| Checkbox | `true` or `false` |
| Radio button | The `value` of the checked one; nothing when none is |
| Number, range | A number; nothing when empty |
| Multiple select | The chosen values in one text, separated by commas |
| Any other, such as a text or a single select | A text, `''` when empty |
| Disabled, file | Nothing |

**What the person sees.** Changing a field, or a script setting a hidden one, makes "Save choice" available even when the choice stays the same: the choice is then recorded again, with the current user and date. Enter in an added `<input>` presses "Save choice"; a field with its own use for Enter, such as an autocomplete, keeps it by calling `preventDefault()` in a `keydown` listener on the field. A refusal, or a value the plugin does not accept, is announced in the section's live region, and the choice and the fields stay as they were.

**What to know when writing the callback:**

- Escape everything you print: it is shown as is. Give each field a `<label>`, with an `id` that includes the attachment ID, and do not print a `<form>` or a `<script>`.
- It runs for every image the media library loads, so keep it fast.
- It runs again after "Save choice", "Analyse again" and a marker written to the image's own files, and the new HTML replaces the old one unless a field has unsaved changes. Those are REST requests, where `is_admin()` is false: add the hook there too, or the section keeps showing the earlier values of your fields. The plugin does not store the values: print what you saved yourself, if it should be shown.
- Print the initial value of every field from PHP: a value that a script sets when the section appears counts as an unsaved change.
- In your own scripts, listen on `document`, because the HTML is replaced, and use the `input` event: `change` is stopped inside the section, or the media modal would save and redraw it.

### `imprinta_loaded` (action)

Fires once the plugin has registered its hooks, on `plugins_loaded`.

### `IMPRINTA_C2PATOOL_PATH` (constant)

Absolute path of the `c2patool` binary, in `wp-config.php`. See [below](#optional-signature-verifier-c2patool).

The plugin also schedules its own WP-Cron event, `imprinta_verify_signature`, and registers admin-only REST routes under `imprinta/v1`. Both are internal: do not call them from a theme.

## Sage (Blade) example

An anonymous component, `resources/views/components/ai-image.blade.php`:

```blade
@props([
  'id',
  'size' => 'large',
])

@php
  $label = function_exists('imprinta_render_label') ? imprinta_render_label((int) $id) : '';
@endphp

<figure {{ $attributes->class(['ai-image']) }}>
  <div class="imprinta-label-wrap">
    {!! wp_get_attachment_image((int) $id, $size) !!}
    {!! $label !!} {{-- Escaped by the plugin. --}}
  </div>

  @if ($caption = wp_get_attachment_caption((int) $id))
    <figcaption>{{ $caption }}</figcaption>
  @endif
</figure>
```

Use it in a view:

```blade
<x-ai-image :id="get_post_thumbnail_id()" size="full" class="hero__image" />
```

With the minimal style on, `.imprinta-label-wrap` (an inline block as wide as the image) places the label over the image at the bottom right. For an image used as a **CSS background**, the plugin cannot see it: print the label in the theme and place it with the theme's CSS.

```blade
@php($hero = get_post_thumbnail_id())

<section class="hero" style="background-image: url('{{ esc_url(wp_get_attachment_image_url($hero, 'full')) }}')">
  {!! imprinta_render_label($hero) !!}
</section>
```

```css
.hero { position: relative; }
.hero > .imprinta-label { position: absolute; right: 0.5em; bottom: 0.5em; }
```

## WP-CLI

```sh
wp imprinta scan [--scope=<pending|errors|earlier-rules|all>] [--ids=<ids>] [--dry-run]
```

Runs the same Library scan as the admin page, under the same lock.

- `--scope`: `pending` (default: not analysed yet or changed since), `errors`, `earlier-rules` (analysed under a lower Rules version, or none recorded), or `all`.
- `--ids`: only these image attachments, comma-separated; `--scope` still applies. It runs once, outside the page's scan job (which it leaves as it is), still under the lock.
- An image that crashes PHP stops the command. The image being analysed then, or when a run is stopped with Ctrl-C, counts as failed when the scan goes on, even if nothing is wrong with it. Without `--ids`, resume the scan in Media > AI analysis: it goes on after that image (or cancel it there). With `--ids`, run the same command again after two minutes, when the lock has expired.
- `--dry-run`: lists what would be analysed; analyses and saves nothing, and takes no lock.

On a network, pick the site with `--url`:

```sh
wp imprinta scan --scope=all --url=https://example.com/site-2/
```

## Optional signature verifier (c2patool)

The plugin always reads C2PA manifests in PHP, but it does not check their signatures: without a verifier every signature is "Not verified". To check them, install the official [`c2patool`](https://github.com/contentauth/c2patool) binary on the server and point a constant at it in `wp-config.php`:

```php
define( 'IMPRINTA_C2PATOOL_PATH', '/usr/local/bin/c2patool' );
```

**It runs an external program, and it is off by default.** The verifier is used only when the site owner defines `IMPRINTA_C2PATOOL_PATH` and installs `c2patool` themselves. The plugin neither bundles nor downloads the binary. It starts it with PHP's `proc_open()`, only when the constant names an executable file by an absolute path and `proc_open()` is available, and always the same way:

- an **argument array**, never a command string, so **no shell** runs;
- a **cleaned environment**;
- a **10 s time limit** and an **8 MiB output cap**;
- the plugin's own settings file (`config/c2patool/settings.json`), which turns off network hosts, remote manifest fetching, OCSP fetching and identity decoding: the verifier is **configured not to use the network**.

Plugin Check flags `proc_open()` as a discouraged system call; the flag is ignored on that one line (`src/Detection/BoundedProcess.php`), with the reason. The verifier is isolated in a few classes, so it could be removed or moved to an add-on if WordPress.org asks for it.

Tested with **c2patool v0.29.1**; any version is accepted and recorded with each analysis. With v0.29.1 the "no network" settings were checked in a container with no network: files with a time stamp, an OCSP response, CAWG identities (X.509 and `did:web`) and a remote manifest gave the same results as with a network, and a capture with a network showed no connection. Other versions are not checked: a renamed setting would be ignored without an error. The official Linux build runs only on **x86_64** and needs **glibc 2.38 or later** (tested on glibc 2.39, Ubuntu 24.04; on glibc 2.36 it fails with `GLIBC_2.38` not found). Where it cannot start, or on any failure, the signature stays "Not verified" and the rest of the analysis is unchanged.

The signature is judged on the file's own (active) manifest: "Valid", "Valid, issuer not verified" (no trust list is configured, so this is the usual result) or "Invalid". An invalid signature stops the C2PA signals from deciding the status. A failure only in an ingredient's manifest is shown as an ingredient failure, and signals from ingredients then give "Needs review" at most.

**WP-Cron.** The upload is never slowed down: the PHP analysis runs during the upload, and the signature check runs right after it in a single WP-Cron event. WP-Cron runs on page loads, and not at all with `DISABLE_WP_CRON` unless a system cron calls `wp-cron.php`. A check that WP-Cron never ran, or that died while running, is picked up by the next library scan ("not analysed yet or changed"), which runs the check inline, as does "Analyse again". A check that dies twice on the same file is not started again until the file or the Rules version changes, or someone presses "Analyse again" on the image: the technical details say so, and the signature stays "Not verified". A check that ran and failed (the binary exited with an error, timed out or printed an unusable report) is not retried by the scan: its signature stays "Not verified" until the image is analysed again ("Analyse again", or a scan of all images). The signature of a file changed after the upload is not checked until the file is replaced (see Limits). After configuring the constant on a site with existing images, run a scan of all images to check their signatures.

## Multisite

Everything is per site: analyses, manual choices, the Library scan, the settings and the uninstall choice. Nothing is stored network-wide. Use `wp imprinta scan --url=…` for one site from WP-CLI.

## Uninstall

Deleting the plugin (Plugins > Delete) runs `uninstall.php`:

- On a site where **"Delete this site's data when the plugin is deleted"** is on, it removes every `_imprinta_*` post meta (analyses, manual choices and their author and date, internal marks) and the `imprinta_settings`, `imprinta_scan_job`, `imprinta_scan_lock` and `imprinta_scan_one_off` options.
- Where it is off (the default), the data stays, so a reinstall finds it.
- On a network it walks every site and follows each site's own choice.
- On every site it unschedules pending `imprinta_verify_signature` events, whose handler goes with the plugin. A kept analysis then records its check as never run, and a later scan picks it up if the plugin comes back.

Deactivating the plugin deletes nothing.

## Privacy and security

- **No network.** The PHP analysis never fetches anything; a remote C2PA manifest reference is shown as plain text, never retrieved. `c2patool`, when configured, is configured not to use the network.
- **Prompts are not stored.** For generation parameters only their presence is recorded. Every stored value has a length limit.
- **Not in the public REST API.** The `_imprinta_*` post meta is registered with `show_in_rest` off; the plugin's routes need `upload_files` and `edit_post` on the attachment, or `manage_options` for the scan, plus the REST nonce.
- **Image metadata is untrusted input**: reads are bounded, lengths and offsets checked, decompression and XML size capped, and XML parsed without external entities or network access. Output is escaped.

## Limits

- **No visual detection.** The plugin reads metadata only: it does not look at the pixels, does not detect invisible watermarks (such as Google's SynthID), only reports one that a C2PA manifest declares, and calls no external API. An image whose metadata was removed or never written shows "No marker found", which never means "not AI".
- **Metadata already removed cannot be recovered.** A file stripped before the upload, or before this plugin was installed, shows "No marker found", unless the original is still on the server. Another plugin can also register its upload callback at the same priority and run first, and a few upload paths (XML-RPC, some importers) offer no earlier moment to read the file.
- **Files overwritten outside WordPress.** If a different image is written over an AI image by FTP, say, the old AI status stays until a person changes it.
- **Signatures of changed files** are not checked: once another plugin has changed the file, its C2PA signature is "Not verified", even if the manifest is still there. A signature checked before the change stays with the result it belongs to.
- **Free text** is searched for phrases in English and Italian only, unless the [filters](#imprinta_ai_mention_names-and-imprinta_ai_mention_phrases-filters) add others, and up to 64 KiB per text. Names that are ordinary words, such as Gemini or Runway, count only in software fields. In EXIF, the settings of a Stable Diffusion web UI that follow a prompt longer than 64 KiB are not found.
- **AI tools without a name.** Some tools write no name in a field the plugin reads: Gemini, for one, signs its images with a generic library name. Such an image can be "Generated with AI" with no AI tool listed.
- **C2PA manifests outside the file**, behind a remote reference or in a `.c2pa` sidecar file, are never read.
- **Metadata can be wrong.** Markers can be added, removed or forged with ordinary tools. Without the verifier, C2PA signatures are not checked.
- **Not an AI Act compliance guarantee.** The plugin helps a person disclose; it does not decide what must be disclosed.
- **Images the automatic label does not cover** are handled by the theme, with `imprinta_render_label()`: CSS backgrounds, `[gallery]` shortcodes, blocks other than Image (also inside a Gallery) and Post Featured Image, and images a theme or plugin prints with `wp_get_attachment_image()` or from a bare URL.
- **Core Gallery, uncropped.** On a very short image, the caption that core lays over the image already covers most of it, and the label sits over that area.
- **Themes tested.** The label on classic-editor images and featured images was checked on Twenty Twenty-One (a classic theme) and Twenty Twenty-Five (a block theme), on core Image blocks on Twenty Twenty-Five only. On Twenty Twenty-One, the featured image of a single post moves down by 20 pixels. The lightbox hover rule of WordPress 6.6 was simulated in tests, not checked on a real install.
- **WPML** is not integrated yet ([#15](https://github.com/Toms15/imprinta-ai-image-provenance/issues/15)). Each media duplicate is analysed on its own, and a manual choice does not carry over to the other duplicates.
- **c2patool on upload depends on WP-Cron**: see [above](#optional-signature-verifier-c2patool). Without WP-Cron, signatures are checked by the next scan or by "Analyse again".
- **Remote storage.** An image whose file is not on the server (for example offloaded to S3) gets "Analysis error" with a message saying so. The plugin never downloads it. An AI status found before is not lost: it comes back, under the rules above, when the file can be read again and the image is analysed.
- **C2PA manifests compressed with Brotli** are reported as "present, not readable" and give no signal.
- **Formats.** JPEG, PNG, WebP, AVIF and HEIC/HEIF only; anything else is "Unsupported format". No video or audio. The plugin writes into a file only on request ([Marker writing](#marker-writing)), and only into JPEG, PNG and WebP.
- **Marker writing in place has no undo.** With the setting on, the files are changed for good: no backup is kept. A marker added by mistake must be removed with another tool; the plugin never removes one.
- **Sizes made by other plugins.** Marker writing covers the sizes WordPress lists in the attachment metadata. Extra files made by other plugins (WebP or AVIF copies, CDN variants) are not written.

## What is tested

**Automatically**, on every pull request (see [Test budget](CODING_STANDARDS.md#test-budget)):

- PHPCS (WordPress Coding Standards adapted to PSR-4), PHPStan level 8 and Plugin Check.
- **Unit suite** (no WordPress): the parsers, the XMP writer against hostile files (false lengths, DTD and entities, Extended XMP, multiple packets, the cap on compressed `iTXt`, C2PA), the PHP detector against the shared fixture corpus (`tests/corpus`: generated and edited via XMP and C2PA, a camera C2PA manifest without AI, generation parameters in PNG text and EXIF, AIGC labels, IPTC AI fields, AI mentions and negated ones, declared watermarks, no metadata, unsupported format, damaged files with false lengths, known generator only, software agents, ingredients, signature states), status derivation, staleness, the `c2patool` verifier against a fake executable, settings, CSV escaping.
- **Integration suite**, on a single site and on a network: the upload flow and its hooks, stale analyses after a file replacement, the manual choice kept after a new analysis, the public function, filter and action of the manual choice, the public analysis data and its action, what other plugins add to the single-media section, REST permissions, Marker writing (copy, in place with rollback, refusals, permissions, label text), the signature pass on WP-Cron, the Library scan (cursor, lock, pause and resume, one bad file), WP-CLI, the Media Library column and filters, the provenance counts, the AI tools summary, the frontend label on Image blocks, classic-editor images and featured images, per-site settings, uninstall, the Italian translation.
- **Playwright** (Chromium): the single-media section, also with a field added by another plugin, and the Library scan, by keyboard, and "What needs attention" refreshed when a scan ends, and the frontend label as the description of its image.

**By hand only**, because the CI environment cannot provide them:

- **WPML**: a real WPML install, to confirm duplicates are analysed separately (the plugin does no more).
- **Real C2PA files** from cameras, editing tools and AI generators. The corpus is generated in code from the specifications; files written by real tools, and new versions of those tools, need a check by hand.
- **Real files with non-standard traces** (generation parameters, AIGC labels, IPTC AI fields): the corpus follows the published formats, not samples from the tools.
- **Screen readers**, and right-to-left languages in the admin.
- **The real `c2patool` binary**: the automated tests use a fake executable. v0.29.1 was checked by hand (see above); other versions and platforms are not.
- **Remote storage such as S3**: the "file not on the server" case is tested with a missing file, not with a real offload plugin.
- **Themes**: the look of the label on classic and block themes, and with the WordPress 6.6 lightbox on a real install.

## Changelog

The same entries as `readme.txt`, which WordPress.org shows.

### 1.1.0

- New detection rules (Rules version 1.1): the plugin now recognises more images whose file declares AI outside the IPTC Digital Source Type and C2PA. **Updating from 1.0.x:** images already analysed keep their status until you scan them again, and nothing is scanned automatically. Go to Media > AI analysis, choose "Only images analysed with earlier detection rules" and press Start scan, or run `wp imprinta scan --scope=earlier-rules`. Manual choices are not changed.
- Generation parameters are also read in EXIF (Stable Diffusion web UIs, ComfyUI, NovelAI) and in the PNG text of InvokeAI and NovelAI: "Generated with AI". The prompt is never stored.
- The AIGC label that Chinese providers write (GB 45438-2025) is read: "Generated with AI" when it says so with certainty, otherwise "Needs review".
- The IPTC fields AI System Used and AI Prompt Information, when filled in, give "Needs review".
- AI tool names and phrases such as "AI generated", in English and Italian, in titles, descriptions, credits, instructions and comments give "Needs review".
- More known generator names in software fields: FLUX, Gemini, GPT-4o, gpt-image, Grok, Kling, OpenAI, Recraft, Runway, RunwayML, SD.Next and Seedream. The software named by the actions of a C2PA manifest is read too. They give "Needs review", never more.
- An invisible watermark declared in a C2PA manifest, such as Adobe TrustMark, is shown in the technical details as information only: it is not looked for in the pixels and never changes the status.
- The "AI analysis" section of an image says what IPTC and C2PA each declare, and the technical details keep the deciding signal apart from confirmations, other AI traces and other information.
- In the media modal, the grey values in the technical details, such as the signal value and the SHA-256, are darker and easier to read (WCAG AA contrast).
- The reason of an analysis error is shown in the language of the admin, no longer only in English.
- When a request from the admin cannot reach the server, the message is shown in the language of the admin, not in the browser's own words.
- Media > AI analysis opens with what needs attention: images to review, errors, never analysed, and analysed with earlier detection rules.
- Images are counted by provenance metadata (IPTC and C2PA, IPTC only, C2PA only, neither), with a matching filter in the Media Library. The status and provenance filters work in both the list view and the grid view.
- The ten AI tools mentioned in most images are listed. A software field that names both a company and its product counts as one tool, the product; `gpt-image` and `GPT-4o` are shown as OpenAI. A name does not prove the tool was used.
- A "How it works" tab, for everyone who can upload media, explains what is read, what each marker leads to and what the plugin cannot tell.
- A scan scope for images analysed with earlier detection rules, on the page and in WP-CLI (`--scope=earlier-rules`).
- The CSV report has new last columns: IPTC, C2PA, signature, AI tool, deciding signal, confidence and Rules version.
- Marker writing also covers WebP, animated images included.
- The label can be added to more images. The setting for Image blocks now covers images in content, so it also labels images added with the classic editor: sites that already have it on will see those labels after the update. A new setting, off by default, labels featured images, on classic and block themes. As on Image blocks, the label is tied to its image for screen readers.
- For developers: new filters `imprinta_ai_mention_names` and `imprinta_ai_mention_phrases`. In the list passed to `imprinta_known_generators`, `Firefly` replaces `Adobe Firefly` and still matches it: a site that removes `Adobe Firefly` from the list must now remove `Firefly`.

### 1.0.1

- Marker writing, on request: when you know an image was generated or edited with AI and the file does not say so, the plugin can add the IPTC Digital Source Type (and, optionally, the AI system used) to a JPEG or PNG. It makes a marked copy by default; writing into the image's own files is an opt-in setting, with no backup and no undo.
- A status icon over Media Library grid thumbnails shows which images were generated or edited with AI, also to screen readers.
- The frontend label on Image blocks is now tied to its image, so screen readers announce it with the image. Themes can do the same with `imprinta_render_label()`.
- AI markers in images that other plugins convert, resize or compress on upload are now read from the original file, before those plugins can strip them.
- When an optimizer later rewrites a file without its metadata, the AI status found before stays, and the technical details say the file changed. If the image now points to another file with no marker (after a conversion, say), it is set to "Needs review", and the technical details show the earlier result. A real replacement is still analysed as a new image.

### 1.0.0

- First release: metadata analysis on upload, Media Library section, column and filter, Library scan, WP-CLI command, frontend label, optional c2patool signature verifier, uninstall option.

## Development

See [docs/development.md](docs/development.md).

## License

GPLv2 or later.
