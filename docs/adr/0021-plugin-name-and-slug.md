# The plugin is named Imprinta – AI Image Provenance, slug `imprinta-ai-image-provenance`

Status: accepted (owner's decisions of 2026-12-26, after the WordPress.org review of the 1.0.1 submission), for 1.1.0.

The WordPress.org Plugins Team pended the submission of "AI Media Inspector" (slug `ai-media-inspector`). Their tooling flagged the name as possibly that of another service, and as lacking a distinctive term. We found no service with that exact name, but the closest one, OPSWAT's *AI Content Inspector*, follows the same pattern in the same field, and the second point stands on its own: three generic words that only describe the function. The directory asks for a distinctive term at the start of the name, and a slug cannot change after approval.

**The name.** **Imprinta – AI Image Provenance**: a coined word first, then what the plugin is about. *Imprinta* recalls *imprint* and the Italian *impronta*, the traces a file carries inside it, which is what the plugin reads. "Provenance" says that it reads what the file declares; it does not judge pixels or promise disclosure (see `GLOSSARY.md`: no Marker found never means not AI). "AI" stays in the name because that is what people search the directory for.

**Everything follows the slug.** The plugin was never published, so nothing needs migrating, and the whole rename happens now, before it would:

| What | Before | After |
| --- | --- | --- |
| Slug, text domain, main file | `ai-media-inspector` | `imprinta-ai-image-provenance` |
| PHP namespace | `AiMediaInspector\` | `Imprinta\` |
| Functions, options, hooks | `aimi_` | `imprinta_` |
| Attachment meta | `_aimi_` | `_imprinta_` |
| Constants | `AIMI_` | `IMPRINTA_` |
| Script and style handles, CSS classes | `aimi-` | `imprinta-` |
| REST namespace | `aimi/v1` | `imprinta/v1` |
| WP-CLI command | `wp aimi` | `wp imprinta` |
| GitHub repository | `Toms15/ai-media-inspector` | `Toms15/imprinta-ai-image-provenance` |

The full word is the prefix: it is unique by construction, where four-letter abbreviations collide with other plugins. Development installs lose their `_aimi_` meta and are analysed again. The version stays 1.1.0 and the changelog keeps its 1.0.1 and 1.1.0 entries; only README.md says "formerly AI Media Inspector". The standalone tool (ADR 0014) takes the same name when it is built.

The 1.1.0 from `main` is what goes back to review; `release/1.0` is no longer the fallback and can be deleted after approval.

## Considered options

- **Keep "AI Media Inspector" and dispute the finding.** No exact match exists, but the name stays generic, and another review round costs weeks with the risk of rejection.
- **The owner's name or handle first** ("Toms15 AI Image Disclosure", "Costantini AI Image Disclosure"), the pattern the reviewers suggest: the safest choice, refused by the owner.
- **Veritag.** A Shopify app *VeriTag – Authenticity Lookup* (2025) and a pending VERITYTAG trademark for digital authentication software: too close a field.
- **Lumentrail.** One letter from *Lumenrail*, a lighting brand.
- **"AI Image Disclosure" as the descriptive part.** Dropped for "AI Image Provenance", which says what the plugin reads rather than an outcome it cannot guarantee.
- **Roots "Mark", "Origin" and the acronym AIM.** Already taken in this niche of the directory (Ropemark, SEO'n'AI AI Image check&mark, OriginMark AI, One Step AI Image Marker, AIM Transparency).
- **Rename only what WordPress.org sees** (name, slug, text domain), keeping `AiMediaInspector\` and `aimi_` inside: less work today, but a code base that names a plugin that no longer exists, and a full rename later would need data migrations.
