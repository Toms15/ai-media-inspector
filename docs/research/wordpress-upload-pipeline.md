# WordPress upload pipeline: where the original image is, and when

Research for issue #1 (Imprinta – AI Image Provenance). Goal: read the **original uploaded image's** metadata as early as possible, before scaling or optimizer plugins strip it.

- **Baseline:** WordPress **7.2** is the latest stable release. The `api.wordpress.org/core/version-check/1.7/` offer is `"current":"7.2"`, and the newest `wordpress-develop` tag is `7.2.0` (commit `790d8baf`). Every core `file:line` below is at tag [`7.2.0`](https://github.com/WordPress/wordpress-develop/tree/7.2.0).
- **Block-editor JS:** WordPress 7.2 pins Gutenberg commit `616b106293ce00eda335743991c001e58e8f3db3` ([package.json L9-L11](https://github.com/WordPress/wordpress-develop/blob/7.2.0/package.json#L9-L11)). The `upload-media` citations use that commit.
- **Access date:** all sources were read on 2026-12-15.

> ## Impact on decisions in #1
>
> 1. **CRITICAL: client-side media processing is on by default in 7.1+ and also covers the Media Library in 7.2.** In supporting browsers, images are processed in the browser (wasm-vips) and reach the server over REST, not `async-upload.php`.
>    - **Common JPEG/PNG/WebP/AVIF case:** the server still receives the original bytes as the main upload. It then skips scaling, EXIF rotation and sub-sizes. Browser-made `-scaled`, rotated and sub-size files arrive later through `/sideload`. See §4.
>    - **Exception 1, HEIC/HEIF, in every browser on HTTPS (block editor):** besides full processing (Chromium 137+), the block editor has a **HEIC-only canvas mode** that turns on in Safari, Firefox and older Chromium whenever the site is HTTPS or localhost. There the HEIC becomes a canvas-encoded JPEG **with no EXIF, XMP or C2PA**, and that JPEG is the main upload. This is the mainstream iPhone/Safari path, not an edge case. A provisional `no_marker` at `add_attachment` must **not** be shown as final in the UI. See §4.4.
>    - **Exception 1, details:** the first file the server receives is a browser-made JPEG. The original HEIC arrives later through `/sideload` and is stored in `$metadata['source_image']`, not `original_image`. `wp_get_original_image_path()` returns the JPEG. At `add_attachment` the server has not seen the original bytes, and it may never see them if the follow-up sideload fails. See §4.3.
>    - **Exception 2, legacy plupload "Scale images" resize:** if enabled, it can resize in the browser before upload. Not verified for 7.2; see Open questions.
> 2. **`wp_handle_upload` fires once per browser-made sub-size**, because `/sideload` multipart uploads go through `wp_handle_upload()`. It is therefore not a "new original" signal. `add_attachment` fires only once per new attachment. See §4.5.
> 3. **`-scaled` window in the client-side flow:** after the browser sideloads `-scaled`, `_wp_attached_file` points at `-scaled` while `original_image` is not yet in the metadata. That key is written only by `/finalize`, which the dev note calls best-effort. In that window, and permanently if finalize fails, `wp_get_original_image_path()` returns the **scaled** file. See §2 and §4.3.
> 4. **WP-Cron is acceptable only as a best-effort trigger.** It runs on page load. It does not run at all with `DISABLE_WP_CRON` unless a system cron calls it. Its lock times out after 60 s. An event is unscheduled before it runs, so it is never retried. The background `c2patool` pass needs its own state machine (status in post meta) plus a re-scan path. See §6.
> 5. **Replacement detection:** the most-installed replace plugin (Enable Media Replace, 600k installs) and `wp media replace` both call `update_attached_file()`, so the `update_attached_file` filter fires even when the path is unchanged. Both also re-run `wp_generate_attachment_metadata()`.
>    - Core has no "replace media" feature in 7.2.
>    - The `update_attached_file` filter also fires for non-replacements: core `-scaled`/`-rotated`/format conversion and client-side `/sideload`.
>    - Treat it as a "re-check" trigger. Confirm with size+mtime after `clearstatcache()`. See §7.
> 6. **`wp_handle_upload_prefilter` is not universal.** The prefilter hook is dynamic (`{$action}_prefilter`), so sideload paths fire `wp_handle_sideload_prefilter` instead. The final `wp_handle_upload` filter has a fixed name on both paths. See §1.

---

## 1. Classic upload path (`async-upload.php` → `media_handle_upload`)

### Call order

1. [`async-upload.php` L24-L30](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/async-upload.php#L24-L30): for `action=upload-attachment` (the media modal and plupload), it calls `wp_ajax_upload_attachment()`.
   - That function ([ajax-actions.php L2575](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/ajax-actions.php#L2575)) calls `media_handle_upload( 'async-upload', … )` at [L2642](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/ajax-actions.php#L2642).
   - Other `async-upload.php` requests call `media_handle_upload()` directly at [L113](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/async-upload.php#L113).
2. `media_handle_upload()` ([media.php L296](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L296)) calls `wp_handle_upload( $_FILES[...] )` at [L307](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L307).
   - `wp_handle_upload()` ([file.php L1102-L1108](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L1102-L1108)) calls `_wp_handle_upload( …, 'wp_handle_upload' )`.
3. `_wp_handle_upload()` ([file.php L806](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L806)) runs these steps in order:
   - [L837](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L837): `apply_filters( "{$action}_prefilter", $file )`. This becomes **`wp_handle_upload_prefilter`** or **`wp_handle_sideload_prefilter`**. Only `$file['tmp_name']` (PHP temp file) exists here. There is no attachment ID and no final path.
   - [L863](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L863): `{$action}_overrides`.
   - [L988](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L988): `wp_unique_filename()`.
   - [L1014](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L1014): `pre_move_uploaded_file`. A non-null return skips the move entirely, so offload plugins can keep the file off local disk.
   - [L1018](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L1018): `move_uploaded_file()` for uploads, or [L1022-L1023](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L1022-L1023): `copy()` + `unlink()` for sideloads.
   - [L1047](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L1047): `chmod`.
   - [L1070-L1078](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php#L1070-L1078): **`apply_filters( 'wp_handle_upload', ['file','url','type'], 'upload'|'sideload' )`**. The original is now at its final path in `uploads/`, but there is still no attachment ID.
4. Back in `media_handle_upload()`, [L394](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L394) calls `wp_read_image_metadata( $file )` on the moved original (EXIF/IPTC for title and caption).
5. [L428](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L428) calls `wp_insert_attachment( $attachment, $file, … )`.
   - That is a wrapper around `wp_insert_post()` ([post.php L7015](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php#L7015)).
   - Inside `wp_insert_post()`, [L5367](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php#L5367) calls `update_attached_file( $post_id, $file )`, which fires the `update_attached_file` filter and writes `_wp_attached_file`.
   - Then [L5450](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php#L5450) fires **`do_action( 'add_attachment', $post_id )`**.
   - So `add_attachment` fires **after** the file move and after `_wp_attached_file` is set, but **before** `_wp_attachment_metadata` exists and before any `-scaled`/`-rotated` file or sub-size is created.
6. [L447](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L447) runs `wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) )`.

### Inside `wp_generate_attachment_metadata()` ([image.php L579](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L579))

For images, [L588](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L588) calls `wp_create_image_subsizes( $file, $id )` ([L240](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L240)), which does the following:

- **EXIF/IPTC:** [L258](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L258) runs `wp_read_image_metadata()` on the original.
- **Big-image threshold:** [L285](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L285) applies `big_image_size_threshold` (default `2560`). If the image is larger, it is resized, EXIF-rotated ([L330](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L330)) and saved as a **new** file `*-scaled.*` ([L340](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L340)).
- **Format conversion:** if `image_editor_output_format` asks for one, a new file is saved ([L343](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L343)).
- **EXIF rotation only:** otherwise, if only the orientation needs fixing, a new `*-rotated.*` file is saved ([L371-L378](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L371-L378)).
- **Swapping the main file:** in every case the new file becomes the main file via `_wp_image_meta_replace_original()` ([L206-L226](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L206-L226)).
  - That function calls `update_attached_file()` with the new file, so the `update_attached_file` filter fires again.
  - It also sets **`$image_meta['original_image'] = wp_basename( $original_file )`** ([L223](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L223)).
  - The **original file is not deleted or rewritten.** It stays on disk under its uploaded name, and `original_image` points at it.
- **Metadata saves:**
  - Metadata is saved at [L395](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L395), before sub-sizes.
  - `intermediate_image_sizes_advanced` runs at [L410](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L410).
  - `_wp_make_subsizes()` runs at [L412](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L412) and saves metadata after each size.
- **Final filter:** `apply_filters( 'wp_generate_attachment_metadata', $metadata, $id, 'create' )` at [L750](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L750).
- **Save hook:** `wp_update_attachment_metadata()` applies the `wp_update_attachment_metadata` filter ([post.php L7393-L7410](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php#L7393-L7410)).

### Answers

- **Where the original is intact:**
  - From the move in `_wp_handle_upload` (step 3) onward, at the path returned to the `wp_handle_upload` filter.
  - Core never modifies that file afterwards. The derived `-scaled`/`-rotated`/converted file is separate, and `original_image` records the original's basename.
  - Core deletes it only when the attachment is deleted ([`wp_delete_attachment_files()` post.php L7155](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php#L7155)).
  - Third-party code can change the file before or at the `wp_handle_upload` filter, or via `pre_move_uploaded_file`. Optimizers hooking `wp_handle_upload` at default priority run before a later-priority listener.
- **Earliest hook with both an attachment ID and the original path: `add_attachment`.** Read the path there with `get_attached_file( $id )`. At that moment, for the classic path, it is still the original because nothing has been scaled or rotated yet.
- **Earliest hook with the original bytes at their final path, but no ID:** the `wp_handle_upload` filter.
- **Earliest hook overall:** `wp_handle_upload_prefilter` / `wp_handle_sideload_prefilter`, which only has the PHP temp file.

## 2. `wp_get_original_image_path()`

[post.php L8925-L8948](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php#L8925-L8948):

- It returns `false` for non-images.
- Otherwise it takes `get_attached_file( $id, $unfiltered )`.
- If `$image_meta['original_image']` is set, it returns `path_join( dirname( $attached ), $meta['original_image'] )`. If not, it returns the attached file itself.
- It is filtered by **`wp_get_original_image_path`** `( $original_image, $attachment_id )`.
- It does not check that the file exists.

**Caveats:**

- Before `wp_generate_attachment_metadata()` finishes, there is no metadata, so the function returns the attached file. In the classic flow that is the original.
- In the client-side flow there is a window where the attached file is already `-scaled` but `original_image` is not yet in the metadata (§4.3). In that window it returns the scaled file.
- It never returns the HEIC `source_image` (§4.3).

## 3. Other server paths: REST, sideload, WP-CLI

### REST `POST /wp/v2/media`

- `create_item()` ([L510](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L510)) calls `insert_attachment()` ([L814](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L814)), which picks one of three sources:
  - **Multipart upload:** `upload_from_file()` calls **`wp_handle_upload()`** ([L2216](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L2216)).
  - **Raw body:** `upload_from_data()` calls **`wp_handle_sideload()`** ([L2042](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L2042)).
  - **New in 7.1, `url` param:** `upload_from_url()` uses `download_url` and then `wp_handle_sideload()` ([L668](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L668), [L763](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L763)).
- `insert_attachment()` then continues:
  - `wp_read_image_metadata()` ([L862](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L862)).
  - `wp_insert_attachment()` ([L904](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L904)), which fires **`add_attachment`**.
  - `rest_insert_attachment` ([L931](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L931)).
- Back in `create_item()`:
  - `rest_after_insert_attachment` ([L621](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L621)).
  - `wp_after_insert_post` ([L623](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L623)).
  - `X-WP-Upload-Attachment-ID` header ([L630](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L630)).
  - `wp_update_attachment_metadata( wp_generate_attachment_metadata() )` ([L641](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L641)).
- **`generate_sub_sizes` / `convert_format`** (both default `true`, [L298-L308](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L298-L308)).
  - With `generate_sub_sizes=false`, `create_item()` adds filters at [L543-L553](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L543-L553):
    - `intermediate_image_sizes_advanced` and `fallback_intermediate_image_sizes` return `[]`.
    - **`wp_image_maybe_exif_rotate` returns `false`.**
    - **`big_image_size_threshold` returns `false`.**
    - Result: no server-side `-scaled`, no rotation, no sub-sizes. The stored main file is the uploaded file unchanged.
  - `convert_format=false` empties `image_editor_output_format` ([L556-L558](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L556-L558)).
- **`POST /wp/v2/media/{id}/post-process`** with `action=create-image-subsizes` ([L84-L102](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L84-L102), [L1036-L1048](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L1036-L1048)).
  - It calls `wp_update_image_subsizes()` ([image.php L159-L191](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L159-L191)), which works from `wp_get_original_image_path()`.
  - It fires `wp_generate_attachment_metadata` with context **`'update'`** (L185).
  - It is the retry path the editor uses after a PHP fatal error during sub-size creation.

### `media_handle_sideload()` (URL imports, `media_sideload_image()`)

- `media_sideload_image()` ([media.php L1065](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L1065)) runs `download_url` and then `media_handle_sideload()` ([L465](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L465)).
- `media_handle_sideload()` then runs:
  - `wp_handle_sideload()` ([L479](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L479)), which fires `wp_handle_sideload_prefilter` and then the `wp_handle_upload` filter with context `'sideload'`.
  - `wp_read_image_metadata` (L493).
  - `wp_insert_attachment` ([L528](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L528)), which fires `add_attachment`.
  - `wp_update_attachment_metadata( wp_generate_attachment_metadata() )` ([L535](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L535)).

### WP-CLI `wp media import` ([wp-cli/media-command v3.1.2, `Media_Command.php`](https://github.com/wp-cli/media-command/blob/v3.1.2/src/Media_Command.php))

- **Default:** `media_handle_sideload()` ([L746](https://github.com/wp-cli/media-command/blob/v3.1.2/src/Media_Command.php#L746)), so it uses the same hooks as above.
- **With `--skip-copy`:** `wp_insert_attachment()` on the file in place ([L720-L737](https://github.com/wp-cli/media-command/blob/v3.1.2/src/Media_Command.php#L720-L737)), then `wp_generate_attachment_metadata` / `wp_update_attachment_metadata`.
  - **No `wp_handle_upload*` hooks fire**, and the file may be outside `uploads/`.
  - `add_attachment` still fires.

### Hook coverage summary

| Path | `*_prefilter` | `wp_handle_upload` filter | `add_attachment` | `wp_generate_attachment_metadata` |
|---|---|---|---|---|
| Classic async-upload / media modal (plupload) | `wp_handle_upload_prefilter` | yes (`upload`) | yes | yes (`create`) |
| REST multipart | `wp_handle_upload_prefilter` | yes (`upload`) | yes | yes (`create`) |
| REST raw body / `url` | `wp_handle_sideload_prefilter` | yes (`sideload`) | yes | yes (`create`) |
| `media_handle_sideload` / `media_sideload_image` | `wp_handle_sideload_prefilter` | yes (`sideload`) | yes | yes (`create`) |
| WP-CLI import (default) | `wp_handle_sideload_prefilter` | yes (`sideload`) | yes | yes (`create`) |
| WP-CLI import `--skip-copy` | — | — | yes | yes (`create`) |
| Client-side `/sideload` (sub-sizes, scaled, HEIC original) | `wp_handle_upload_prefilter` (multipart) | yes, **once per sub-size** | **no** | only via `/finalize` (`update`) |

**`add_attachment` is the only hook common to every "new attachment" path.**

## 4. Client-side media processing (CRITICAL)

### 4.1 Status

- **Version:** it landed in **WordPress 7.1** ([dev note](https://make.wordpress.org/core/2026/07/22/client-side-media-processing-in-wordpress-7-1/); `@since 7.1.0` on [`wp_is_client_side_media_processing_enabled()` media.php L6593](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6593)).
- **7.1 scope:** the block editor only.
- **7.2 scope:** the Media Library grid, `media-new.php` and every `wp.media` frame that uploads via `wp.Uploader` ([7.2 media dev note](https://make.wordpress.org/core/2026/11/17/media-changes-in-wordpress-7-2/); [`wp_set_up_cross_origin_isolation()` L6685-L6696](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6685-L6696); [`wp_enqueue_media_frame_upload()` L6958](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6958); [`wp_enqueue_media_new_upload()` L6968](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6968)).
- **On by default** where all of these hold:
  - The request is served in a secure context: `is_ssl()` or `localhost` ([L6595-L6596](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6595-L6596)).
  - The browser is Chromium 137+ (Document-Isolation-Policy, [L6657-L6660](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6657-L6660)).
  - The runtime capability checks pass: memory > 2 GB, ≥ 2 cores, not a slow network, CSP allowing `blob:` workers ([7.1 dev note](https://make.wordpress.org/core/2026/07/22/client-side-media-processing-in-wordpress-7-1/)).
- **Fallback, Media Library (7.2):** without Document-Isolation-Policy (Firefox, Safari), the Media Library pipeline is not enqueued ([`_wp_enqueue_media_upload_pipeline_script()` media.php L6908-L6915](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6908-L6915)), so uploads there are processed server-side.
- **Fallback, block editor: not fully server-side.** HEIC files still go through the browser in the HEIC-only canvas mode (§4.4); other formats use the legacy server path.
- **Turning it off:** the filter `wp_client_side_media_processing_enabled` ([L6605](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6605)).

### 4.2 What the server receives (common image types)

In `prepareItem()` ([Gutenberg private-actions.ts L772](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L772)), for vips-supported images that are not too large for wasm memory ([L888](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L888)):

- The browser uploads **the original file** ([L900-L917](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L900-L917): "upload the original and let generateThumbnails() handle threshold scaling as a sideload").
  - `uploadItem` sends `item.file` ([L1099](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1099)) to `POST /wp/v2/media` with `generate_sub_sizes: false` ([L1021](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1021)).
  - UltraHDR JPEGs are also "uploaded unmodified" ([L1052-L1055](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1052-L1055)).
  - The 7.2 dev note confirms "the original image is uploaded first and passes through `wp_handle_upload()`" ([7.2 note](https://make.wordpress.org/core/2026/11/17/media-changes-in-wordpress-7-2/)).
- So `wp_handle_upload`, `add_attachment` and `wp_generate_attachment_metadata ('create')` all see the original bytes.
  - With `generate_sub_sizes=false`, the server creates no `-scaled` or rotated file (§3).
  - The original's own metadata is untouched by the server.
- **Afterwards**, `generateThumbnails()` sideloads browser-made files to **`POST /wp/v2/media/{id}/sideload`** (registered only when the feature is enabled, [L115-L171](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L115-L171)). Each is sent with an `image_size` value:
  - The sub-sizes.
  - **`scaled`**: a browser-made `-scaled` when the image exceeds `bigImageSizeThreshold` ([L1896-L1964](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1896-L1964)).
  - **`original`**: an EXIF-rotated copy ([L1705-L1746](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1705-L1746)).
- Browser-made resized files use `stripMeta: imageStripMeta` ([L1229](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1229)). That comes from the server filter `image_strip_meta`, default `true` ([media.php L6805](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6805)). Derived files therefore lack metadata by default, but the original keeps it.
- **Server side of `scaled` / `original` in `sideload_item()`** ([L3036-L3077](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L3036-L3077)):
  - It calls **`update_attached_file( $id, $path )`** (L3066), so `_wp_attached_file` now points at the browser-made file.
  - It returns `original_image = <untouched upload>` to the client.
  - `/finalize` ([L3345](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L3345)) then writes `$metadata['original_image']` (L3428-L3430) and fires `wp_generate_attachment_metadata` with **`'update'`** ([L3498](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L3498)).
  - The original stays on disk, as in core's server flow.
- **Hooks that do not fire on this path:** `wp_image_editors`, `image_memory_limit` and `image_make_intermediate_size`. Per the 7.1 dev note, "finalize is best-effort: if finalize fails, the error is logged but the upload still succeeds" ([7.1 note](https://make.wordpress.org/core/2026/07/22/client-side-media-processing-in-wordpress-7-1/)).

### 4.3 Where the server does not get the original first (flag)

- **HEIC/HEIF:** the browser converts to JPEG **before upload** and uploads the JPEG as the main file ([L921-L975](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L921-L975), [L989-L1004](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L989-L1004)).
  - Metadata in the JPEG: with vips, "the source EXIF block carries over into the JPEG". That path needs full processing, so it applies only in Chromium 137+, which rarely decodes HEIC itself. With the canvas fallback (§4.4, the common Safari/Firefox path), the JPEG has no metadata ([L928-L930](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L928-L930)).
  - **XMP and C2PA (JUMBF) preservation is not stated.** Assume they are lost in the JPEG.
  - The original HEIC is sideloaded later with `image_size: 'source_original'` ([L1619-L1640](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1619-L1640); server [L3022-L3028](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L3022-L3028)).
  - `/finalize` stores it under **`$metadata['source_image']`**, and "'original_image' keeps pointing at the web-viewable JPEG derivative" ([L3447-L3461](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L3447-L3461)).
  - **Consequences:** at `add_attachment` the plugin sees only the browser JPEG. `wp_get_original_image_path()` never returns the HEIC. If the sideload or finalize fails, the server may never have the original bytes, or may have them on disk with no metadata pointer; the filename is recorded only in `_wp_sideloaded_file` post meta ([L73](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L73)).
- **Animated GIF:** the GIF itself is uploaded unchanged. A video companion is sideloaded as `animated_video` ([L1642-L1667](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1642-L1667)).
- **Scaled window:** between `/sideload scaled` and `/finalize`, `_wp_attached_file` points at `-scaled` and `original_image` is absent, so `wp_get_original_image_path()` returns the scaled file (§2). This is permanent if finalize fails.

### 4.4 HEIC-only canvas mode (block editor, any browser on HTTPS)

- **Trigger** ([`shouldEnableHeicCanvasProcessing()` provider/index.tsx L136-L161](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/block-editor/src/components/provider/index.tsx#L136-L161)): all three of
  1. full client-side processing is **not** available;
  2. `window.__clientSideMediaProcessing` is set. Core sets it on `admin_init` for every HTTPS or localhost request, in every browser, without a Document-Isolation-Policy check ([`wp_set_client_side_media_processing_flag()` media.php L6613-L6618](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php#L6613-L6618), hooked at [default-filters.php L714](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/default-filters.php#L714));
  3. `isHeicCanvasSupported()`, which only tests `createImageBitmap` and `OffscreenCanvas` ([feature-detection.ts L184-L189](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/feature-detection.ts#L184-L189)). Safari, Firefox and older Chromium pass it.
- **Selection:** `useUploadMediaPipeline = isClientSideMediaEnabled || isHeicCanvasEnabled`. In HEIC-only mode only HEIC files go through the pipeline; the rest use the legacy path ([index.tsx L344-L367](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/block-editor/src/components/provider/index.tsx#L344-L367)).
- **What the server receives:** `prepareItem()` decodes the HEIC and, because `isClientSideMediaSupported()` is false, encodes it with the **canvas** encoder. The source comment says it "produces a JPEG without metadata" ([private-actions.ts L928-L930](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L928-L930)). That JPEG is the main upload, with `generate_sub_sizes: ! vipsAvailable` = `true`, so the server scales it and makes sub-sizes ([L995-L1004](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L995-L1004)). A browser that cannot decode HEIC cancels the upload with `HEIC_DECODE_ERROR` ([L940-L964](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L940-L964)).
- **The original HEIC:** the mode still queues `ThumbnailGeneration` and `Finalize` ([L967-L971](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L967-L971)). `generateThumbnails()` queues the `source_original` sideload first, before any vips-specific step ([L1619-L1640](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1619-L1640)). `/sideload` and `/finalize` are registered whenever `wp_is_client_side_media_processing_enabled()` is true ([controller L115-L180](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L115-L180)), the same HTTPS condition that sets the flag. `source_image` is written only by `/finalize`, and `finalizeItem()` runs only when the editor settings provide `mediaFinalize` ([L1998-L2000](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts#L1998-L2000)). The block editor sets `mediaFinalize` from the upload permission alone (`canUser( 'create', attachment )`), with no check on full client-side support ([use-block-editor-settings.js L249-L253, L420](https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/editor/src/components/provider/use-block-editor-settings.js#L420)), so `/finalize` also runs in HEIC-only mode and writes `source_image`. The re-run on `source_image` (§5 item 4, ADR 0004) therefore covers the Safari case too.
- **Consequence:** at `add_attachment` the plugin sees a metadata-free JPEG. The result there is almost always `no_marker` and is **provisional**: the UI must not present it as final. The HEIC metadata is reachable only if the `source_original` sideload and `/finalize` land. **If `/finalize` fails (best-effort), no re-run happens and the provisional result stays final.**

### 4.5 Hook implications

- Each `/sideload` multipart upload goes through `upload_from_file()`, then `wp_handle_upload()` ([L2927](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L2927)). So **`wp_handle_upload_prefilter` and the `wp_handle_upload` filter fire for every browser-made sub-size**.
- `add_attachment` does not fire for sideloads, because no attachment is created.
- To catch the HEIC original:
  - Listen on `wp_generate_attachment_metadata` with context `'update'` and look for `source_image`.
  - Or listen on `rest_request_after_callbacks` for the `/sideload` route with `image_size=source_original`.

## 5. Recommendation: earliest hook for the plugin

1. **Primary trigger: `add_attachment` ($id).**
   - It fires once per new attachment on every path in §3, including client-side and WP-CLI `--skip-copy`. At that point `get_attached_file( $id, true )` is the uploaded file, before any server-side `-scaled`/`-rotated` swap.
   - Do only bounded, cheap work synchronously: hash, size, mtime, an in-process metadata parse. Store the results in post meta.
2. **Defence against earlier optimizers:** optionally snapshot the file in the `wp_handle_upload` filter at a very early priority, keyed by path.
   - Plugins that rewrite the file in their own `wp_handle_upload` callback at default priority 10 run after us. They can still act at `wp_handle_upload_prefilter` or `pre_move_uploaded_file`, which we cannot fully beat.
   - Use the snapshot in `add_attachment` only if the path matches.
   - Ignore calls during a `/wp/v2/media/{id}/sideload` request, since those are browser-made derivatives.
3. **Resolving the original later** (background pass, UI): use `wp_get_original_image_path( $id, true )`.
   - Also check `$meta['source_image']` (HEIC original, client-side flow).
   - Treat "`original_image` missing while the attached file ends in `-scaled`" as an unfinished or failed client-side finalize.
4. **HEIC uploaded via client-side processing:**
   - At `add_attachment` the bytes are a browser JPEG, so the result there is provisional. In the HEIC-only canvas mode (§4.4, Safari/Firefox on any HTTPS site) that JPEG has no metadata at all, so the provisional result will usually be `no_marker`. **The UI must not present it as final** ("processed version only"; decision 12 in #1).
   - Re-run detection when `wp_generate_attachment_metadata` fires with `'update'` and `source_image` is present.
   - Per GLOSSARY, absence of a marker in the derivative is **never** "not AI".
5. **Re-check triggers:**
   - The `update_attached_file` filter (replacement, `-scaled` swaps).
   - `wp_generate_attachment_metadata` (`create` on an existing ID means a replace plugin re-ran it).
6. **Optional site hardening:** a filter on `wp_client_side_media_processing_enabled` to force server-side processing. This is the user's decision; it trades away the browser-side features.

## 6. WP-Cron for the background `c2patool` pass

- **Scheduling:** `wp_schedule_single_event( $ts, $hook, $args, $wp_error )` ([cron.php L50](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L50)).
  - The `pre_schedule_event` filter can short-circuit it ([L102](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L102)).
  - **Duplicate rule:** the same hook with the same `md5(serialize($args))` within ±10 minutes of an existing event returns `false`, or `WP_Error('duplicate_event')` when `$wp_error` is true ([L130-L175](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L130-L175)). Include the attachment ID (and a version/nonce if re-queueing) in `$args`.
  - The `schedule_event` filter returning false gives `schedule_event_false` ([L190-L200](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L190-L200)).
  - The return value comes from `_set_cron_array( $crons, $wp_error )` ([L211](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L211)).
  - Always pass `$wp_error = true` and log failures.
- **Triggering:**
  - `wp_cron` is hooked on `init` ([default-filters.php L419](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/default-filters.php#L419)). Since 6.9 it runs `_wp_cron` on `shutdown` ([cron.php L1030-L1045](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L1030-L1045)).
  - `_wp_cron` exits early under `DISABLE_WP_CRON` ([L1061-L1066](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L1061-L1066)).
  - `spawn_cron()` ([L913](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L913)) honours a lock, `WP_CRON_LOCK_TIMEOUT`, which defaults to 60 s ([default-constants.php L398-L399](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/default-constants.php#L398-L399)).
  - It then sends a non-blocking loopback `wp_remote_post` to `wp-cron.php` with `timeout 0.01` ([L997-L1012](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L997-L1012)).
  - With `ALTERNATE_WP_CRON` it uses a redirect instead ([L950](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php#L950)).
  - The handbook: WP-Cron "is only triggered on page load", and "you can't be 100% sure *when* your task will run" ([Cron handbook](https://developer.wordpress.org/plugins/cron/)). With `DISABLE_WP_CRON`, a system scheduler must request `wp-cron.php` ([handbook: system task scheduler](https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/)).
- **Execution:**
  - `wp-cron.php` calls `ignore_user_abort(true)` and `fastcgi_finish_request()` ([L19-L28](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-cron.php#L19-L28)).
  - It **unschedules each event before running it** ([L156](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-cron.php#L156) then [L191](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-cron.php#L191)). A fatal error or timeout in our callback therefore means **no retry**.
  - It stops if another process took the lock (L194-L197).
- **Assessment:** sound as a **best-effort, "shortly after" trigger**, with these limits:
  - On low-traffic sites it runs only on the next visit.
  - With `DISABLE_WP_CRON` and no system cron, it never runs.
  - A `c2patool` exec longer than 60 s can overlap with another cron runner.
  - The plugin must keep its own per-attachment status (`pending` / `done` / `failed`) in post meta, use a lock per attachment, and offer a manual "re-scan" plus a recurring sweep for stale `pending` items.
  - `wp_schedule_single_event()` returns no job ID, so dedupe by `$args`.
- **Alternative (not core):** Action Scheduler (WooCommerce library) adds persistence, retries and an admin log. It is a dependency decision; mention only.

## 7. Attachment file replacement

- **Core:** WordPress 7.2 has **no replace-media feature**.
  - The REST attachments routes at 7.2.0 are: create/update (`/media`, `/media/{id}`), `/post-process`, `/edit`, and the client-side-only `/sideload` and `/finalize` ([L82-L180](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php#L82-L180)). None of them replaces a file.
  - The 7.2 media dev note lists no such feature.
  - The long-standing request is Trac [#20602](https://core.trac.wordpress.org/ticket/20602), with related [#49096](https://core.trac.wordpress.org/ticket/49096) and [#52372](https://core.trac.wordpress.org/ticket/52372). Trac returned 403 to direct fetches, so ticket status is from the search index only.
- **Core hook:** the `update_attached_file` filter ([post.php L893-L911](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php#L893-L911)) runs **before** `update_post_meta`. It therefore fires even when the value is unchanged, in which case the function returns `false`.
- **Enable Media Replace 5.0.1** (ShortPixel, 600k+ active installs, tested up to 7.2; [plugin page](https://wordpress.org/plugins/enable-media-replace/); source [`classes/Controller/ReplaceController.php`](https://plugins.svn.wordpress.org/enable-media-replace/tags/5.0.1/classes/Controller/ReplaceController.php)):
  - **Modes:** `MODE_REPLACE` (same path and name) and `MODE_SEARCHREPLACE` (new name, URLs rewritten) (L29-L36, L84-L91).
  - **Target:** in `MODE_REPLACE` the target is `wp_get_original_image_path()` (L664-L671, L750-L751).
  - **`run()` (L449-L560):**
    - Fires `wp_handle_replace`.
    - Copies the upload to a temp file in the same directory.
    - `removeCurrent()` calls `wp_delete_attachment_files()` and `unlink`s the `-scaled` file (L926-L943).
    - **Moves** the temp file onto the target path. This gives new contents and a new mtime, and the inode likely changes because it is a move, not an in-place write.
    - Calls **`update_attached_file()`** (L522).
    - Applies the **`wp_handle_upload`** filter with context `'sideload'` (L529-L533).
    - Calls `wp_update_post` for the MIME type if it changed.
    - Calls **`wp_generate_attachment_metadata()`** and then `wp_update_attachment_metadata()` (L557-L560).
- **WP-CLI `wp media replace`** ([L854](https://github.com/wp-cli/media-command/blob/v3.1.2/src/Media_Command.php#L854), [L900-L960](https://github.com/wp-cli/media-command/blob/v3.1.2/src/Media_Command.php#L900-L960)):
  - Calls `wp_handle_sideload()` to a **new** unique path.
  - Deletes the old files, including `original_image`.
  - Calls `wp_update_post` (MIME type), **`update_attached_file()`**, then `wp_generate_attachment_metadata()` and `wp_update_attachment_metadata()`.
- **Assessment for decision 3:**
  - Both confirmed replacers fire `update_attached_file` **and** `wp_generate_attachment_metadata` (context `'create'` on an already-analysed ID). They also fire `wp_handle_upload` with the new file.
  - The filter alone is noisy: it also fires for core's `-scaled`/`-rotated`/converted swap ([image.php L210](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php#L210)), client-side `/sideload` scaled/original, and initial insert.
  - **Recommended:** on those hooks, re-`stat()` the original path from `wp_get_original_image_path()` and compare against the stored size+mtime. Re-hash on mismatch.
  - Call **`clearstatcache( true, $path )`** before `stat`/`filesize`/`filemtime`, because PHP caches stat results within a request. The replacer and our check run in the same request.
  - **Gap:** a plugin or FTP that overwrites bytes directly with no WordPress call fires no hook. Only a periodic sweep or an on-view stat check catches that.

## 8. Do optimizers pass an existing attachment's file through the upload filters?

Checked for #61 on 2026-12-18, in the sources of the stable WordPress.org releases. The plugin takes "the file went through the upload filters" as the sign of a replacement (ADR 0011), so a background optimizer doing the same would be mistaken for one. **None of them does.**

| Plugin | Where it changes files | Upload filters on an existing attachment |
|---|---|---|
| Smush 4.4.1 | Background, started from `wp_generate_attachment_metadata` (10) and `add_attachment`; `update_attached_file` on conversion and restore | No: no call to the upload functions or filters |
| Imagify 2.3.6 | Background, started from `wp_update_attachment_metadata` | No: none |
| ShortPixel 6.6.3 | `wp_generate_attachment_metadata` (4 and 5), queue; `update_attached_file` in its converter | No. `media_handle_sideload()` (`OptimizeController::handleAction()`) saves the result of "remove background" or "scale image", asked for by a person, as a **new** attachment |
| EWWW 8.9.4 | Callback on `wp_handle_upload` (10), `wp_generate_attachment_metadata` (8 and 15), queue; `update_attached_file` on conversion | No: it listens to the filter, never applies it |
| Imsanity 2.9.4 | Callback on `wp_handle_upload` (10), bulk resize | No: same |

Also searched, with the same result: QuickWebP 4.1.5 (callback on `wp_handle_upload_prefilter`), WebP Express 0.25.19 (callback on `wp_handle_upload`), Robin Image Optimizer 2.1.3 and TinyPNG 3.9.1 (no use).

**Enable Media Replace 5.0.1** applies both filters, in this order: `wp_handle_upload_prefilter` on PHP's temporary file (form upload only), its own copy to the target (no `pre_move_uploaded_file`), `update_attached_file()`, `wp_handle_upload`, and `update_attached_file()` again if a callback returned another path, then `wp_generate_attachment_metadata()`. Its bulk operations (background removal, upscaling) go through the same `run()`, so they count as replacements too.

## Open questions

1. **XMP/C2PA in the HEIC→JPEG conversion:** in the canvas mode the JPEG has no metadata at all (§4.4, settled). Still open: does the client-side vips conversion keep XMP or C2PA (JUMBF) boxes in the browser-made JPEG? The source states only "the source EXIF block carries over". Testing needed.
2. **Discrepancy:** the 7.1 dev note mentions a `replace_file` flag for HEIC companions. `replace_file` does not appear in `class-wp-rest-attachments-controller.php` or the pinned `private-actions.ts` at 7.2.0. It may have been renamed to `image_size: 'source_original'`.
3. **Legacy plupload resize:** plupload's client-side resize (`upload_resize` user setting) is still in [plupload/handlers.js L108-L119, L561-L575](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/js/_enqueues/vendor/plupload/handlers.js#L108-L119). The checkbox renderer `media_upload_max_image_resize()` ([admin media.php L3173](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php#L3173)) was not found hooked in `admin-filters.php`. Can it still be enabled in 7.2? If so, the server receives a resized file, not the original.
4. **Unfinished finalize:** how often does `/finalize` fail in practice, leaving `original_image` unset with a `-scaled` attached file? Should the plugin repair the pointer from `_wp_sideloaded_file`, or only read it?
5. **Offload plugins** that use `pre_move_uploaded_file` or remove local files: is the original reachable locally at `add_attachment`? This is out of scope for core and needs per-plugin checks.
6. **Other replace plugins:** only Enable Media Replace and WP-CLI were verified at source level. Other replacers (for example Media Library Assistant, Phoenix Media Rename) were not checked.
7. **Trac #20602 status:** the current status of [#20602](https://core.trac.wordpress.org/ticket/20602) could not be fetched directly (403).

## Sources (all accessed 2026-12-15)

- WordPress version check API: https://api.wordpress.org/core/version-check/1.7/
- wordpress-develop tag 7.2.0: https://github.com/WordPress/wordpress-develop/tree/7.2.0
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/async-upload.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/ajax-actions.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/file.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/media.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-admin/includes/image.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/post.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/media.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/rest-api/endpoints/class-wp-rest-attachments-controller.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/cron.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-cron.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/default-filters.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/default-constants.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/script-loader.php
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/js/_enqueues/vendor/plupload/handlers.js
  - https://github.com/WordPress/wordpress-develop/blob/7.2.0/package.json
- Gutenberg `upload-media` at the commit pinned by 7.2.0: https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/upload-media/src/store/private-actions.ts
- Gutenberg `editor` block-editor settings at the same commit: https://github.com/WordPress/gutenberg/blob/616b106293ce00eda335743991c001e58e8f3db3/packages/editor/src/components/provider/use-block-editor-settings.js
- Make/Core, Client-Side Media Processing in WordPress 7.1: https://make.wordpress.org/core/2026/07/22/client-side-media-processing-in-wordpress-7-1/
- Make/Core, Media changes in WordPress 7.2: https://make.wordpress.org/core/2026/11/17/media-changes-in-wordpress-7-2/
- Make/Core, WordPress 7.1 Field Guide: https://make.wordpress.org/core/2026/08/05/wordpress-7-1-field-guide/
- Plugin Handbook, Cron: https://developer.wordpress.org/plugins/cron/
- Plugin Handbook, Hooking WP-Cron into the system task scheduler: https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/
- Plugin Handbook, Scheduling WP-Cron events: https://developer.wordpress.org/plugins/cron/scheduling-wp-cron-events/
- wp-cli/media-command v3.1.2: https://github.com/wp-cli/media-command/blob/v3.1.2/src/Media_Command.php
- Enable Media Replace plugin page: https://wordpress.org/plugins/enable-media-replace/
- Enable Media Replace 5.0.1 source: https://plugins.svn.wordpress.org/enable-media-replace/tags/5.0.1/classes/Controller/ReplaceController.php and https://plugins.svn.wordpress.org/enable-media-replace/trunk/readme.txt
- WordPress.org Plugins API (install counts): https://api.wordpress.org/plugins/info/1.2/
- Core Trac: https://core.trac.wordpress.org/ticket/20602, https://core.trac.wordpress.org/ticket/49096, https://core.trac.wordpress.org/ticket/52372
