# Provenance metadata is a second axis beside the status, and older Analyses say they predate it

Status: accepted (grilling of 2026-12-18), for 1.1.0; not implemented yet.

People need to find images by the standard metadata they carry, whatever the status: both IPTC and C2PA, IPTC only, C2PA only, or neither. This **Provenance combination** is a separate axis, with its own counts in Media > AI analysis and its own filter in the list view, combinable with the status filter. **Presence is not a declaration of AI**: IPTC counts as present with any Digital Source Type, `digitalCapture` included, and C2PA counts both an embedded store and a Remote manifest reference. "C2PA online only" is an extra filter entry, a subset and not a fifth combination. The single-media section says for each of the two whether it declares AI, is present without declaring it, or is absent.

**Stored, not searched for.** IPTC presence and the recognised AI tool are stored with the Analysis in their own post meta: the first is otherwise only inside the Signals' JSON, and the stored "tool" is the first software found, which may be Photoshop.

**One condition for counts and filter (#54).** The IPTC presence is `_aimi_iptc_present`: `1` when the XMP carries a Digital Source Type, `0` otherwise, one found only inside a C2PA manifest included. `ProvenanceQuery` holds one rule per entry, so a count and the list it links to always agree. The list adds it to its main query with `EXISTS` lookups rather than a meta query, whose joins would multiply the rows; the counts of all the entries come from one pass over the meta rows, grouped by image. "Neither" needs a file read in full: an image never analysed, unsupported, in error, partly read or Provisional is in no combination unless some provenance was found in it. A Rewritten file's kept result from before 1.1.0 has no stored presence: its stored Signals tell.

**Earlier-rules analyses.** An Analysis with a lower Rules version, or none, is shown as "to analyse again" in the new counts and filters, never as "neither": it was not asked the question. A Rewritten file's kept result is not one: it cannot be redone (ADR 0011). ADR 0011 still holds: the Rules version never makes an Analysis stale, nothing is scanned automatically, and the status and Label stay as they are until someone runs a Library scan. A scan scope for these images, on the page and in WP-CLI, joins the three of ADR 0013.

**Wording that must not overclaim.**
- The page lists what needs attention (to review, errors, never analysed, earlier rules) and, when there is nothing, "No image waiting for review". There is no green "all clear": no marker does not prove no AI.
- The tools summary, the ten most frequent, is titled "AI tools mentioned in the metadata": a name does not prove use.
- In the technical details the deciding Signal stands apart. The other AI Signals are "Confirmations" only when IPTC or C2PA already gives `generated` or `edited`, otherwise "Other AI traces"; Signals that conflict or do not indicate AI go under "Other information".

**CSV.** The new columns (IPTC, C2PA, signature, AI tool, deciding Signal, confidence, Rules version) come after the existing ones, so imports keyed on position keep working. Prompts, free text and C2PA addresses are never exported.

**One release.** Detection and interface ship together in 1.1.0, so a library needs only one new scan.

Left out of 1.1.0: filters in the grid view, a filter by tool, and checking files before upload, which is the standalone tool's job (ADR 0014).
