# The Label is added by itself to images in content and, on request, to featured images

Status: accepted (owner's decisions of 2026-12-23 on #152), for 1.1.0.

Until now only the core Image block got the Label by itself. An image from the classic editor or a featured image got none unless the theme printed it, so a site could believe it labelled its AI images while many had no Label.

**Where, and through what.** The plugin adds the Label only where WordPress names the attachment and the place is known:

| Images | Hook | Setting |
| --- | --- | --- |
| Core Image block | `render_block_core/image` | `auto_label` |
| Classic-editor images in content (`<img class="wp-image-123">`), Classic blocks included | `wp_content_img_tag`, context `the_content` | `auto_label` |
| Featured images, the Post Featured Image block included | `post_thumbnail_html` | `auto_label_featured` |

Both settings are off by default. Featured images have their own because themes often style them in their own way (absolute position, `object-fit`), and the wrapper can change their layout: on Twenty Twenty-One, the margin above a single post's featured image no longer collapses with its figure's, and the image moves down by 20 pixels.

**Left out.**

- **`wp_get_attachment_image()`.** Its filter also runs for menus, widgets, sliders, WooCommerce and the admin: too broad, with a high risk of breaking layouts.
- **Bare URLs**, such as a hero inside `<picture>` or a CSS background. Finding them would mean buffering the whole page and mapping URLs back to attachments: slow, fragile, and bad for caches and for placement.
- **`[gallery]` shortcodes.** Their images carry no `wp-image-N` class.
- **Images of other blocks**, such as Cover or Media & Text. They carry the class too, but often as a background or a grid cell, which a wrapper would break. For the same reason a Cover block that uses the featured image gets no Label.

There the theme keeps using `imprinta_render_label()` or `imprinta_get_label()`.

**Classic images take two steps.** `wp_content_img_tag` receives the `<img>` tag alone, and core puts one result in the place of every identical tag. From there the link and the wrapper around the image cannot be seen, and two copies of an image would share one `id`. So that filter only notes the attachment ID on the tag, in a `data-imprinta-image` attribute, and a pass over the content right after it (`the_content`, priority 13) adds the Label and removes the notes. The same pass runs again at the end of `the_content`, for blocks that a later callback renders. `render_block` first notes which images belong to a Classic block and which to another block. An image already inside the plugin's wrapper is skipped, whether the Image block or the theme printed it: never two Labels on one image. A featured image that is also in the content gets one Label in each place.

**Same look, same tie (#43).** One class, `LabelWrap`, builds the wrapper for every path. The Label describes the image, or the link when the link holds nothing but the image; `alt` stays the author's, and `imprinta_label_html` applies. Two differences follow from the place:

- In content the wrapper is a `<span>`, because a `<div>` would end the paragraph the image sits in. It takes over the image's alignment class (`alignright`), since it now stands where the image stood.
- A link that holds more than the image, or that a classic theme prints around its featured image, stays outside the wrapper. The Label is then part of the link's own text, and the description stays on the image. The link of the Post Featured Image block is inside the wrapper, as on the Image block.

**Pages only.** The new paths work once `template_redirect` has fired and the request is not a feed. The admin, the editor, REST, WP-Cron (so emails sent from it) and WP-CLI never fire it. Generated excerpts are safe because core removes its image filter while it builds one. The Image block keeps the behaviour it had since 1.0.0: it does not apply this check.

The Rules version does not change: nothing here touches detection. The standalone tool (ADR 0014) has no frontend and needs no twin change.
