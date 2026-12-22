# Provenance metadata is a second axis beside the status, and older Analyses say they predate it

Status: accepted (grilling of 2026-12-18), for 1.1.0; not implemented yet.

People need to find images by the standard metadata they carry, whatever the status: both IPTC and C2PA, IPTC only, C2PA only, or neither. This **Provenance combination** is a separate axis, with its own counts in Media > AI analysis and its own filter in the list view, combinable with the status filter. **Presence is not a declaration of AI**: IPTC counts as present with any Digital Source Type, `digitalCapture` included, and C2PA counts both an embedded store and a Remote manifest reference. "C2PA online only" is an extra filter entry, a subset and not a fifth combination. The single-media section says for each of the two whether it declares AI, is present without declaring it, or is absent.

**Stored, not searched for.** IPTC presence and the recognised AI tool are stored with the Analysis in their own post meta: the first is otherwise only inside the Signals' JSON, and the stored "tool" is the first software found, which may be Photoshop.

**One condition for counts and filter (#54).** The IPTC presence is `_aimi_iptc_present`: `1` when the XMP carries a Digital Source Type, `0` otherwise, one found only inside a C2PA manifest included. `ProvenanceQuery` holds one rule per entry, so a count and the list it links to always agree. The list adds it to its main query with `EXISTS` lookups rather than a meta query, whose joins would multiply the rows; the counts of all the entries come from one pass over the meta rows, grouped by image. "Neither" needs a file read in full: an image never analysed, unsupported, in error, partly read or Provisional is in no combination unless some provenance was found in it. A Rewritten file's kept result from before 1.1.0 has no stored presence: its stored Signals tell.

**The AI tools (#56).** `_aimi_ai_tools` holds a JSON list, since a file can name several tools: the known generators in software fields and in IPTC AI System Used, and the tool names among the AI mentions. Phrases name no tool, and generation parameters are recognised by their structure, not by a name, so neither adds one. Each tool has one name whichever list or spelling matched (`AiTools`: DALL·E is DALL-E, Firefly is Adobe Firefly), so an image counts once per tool, and one software value names one tool, the most specific (ADR 0016). The key is absent when there is none. `AiToolsQuery` starts from the rows that exist and groups equal lists in the database. An Earlier-rules analysis is not counted, and the summary says how many there are. A Rewritten file's kept result from before 1.1.0 has no stored tools: its known generator Signals tell.

**Earlier-rules analyses.** An Analysis with a lower Rules version, or none, is shown as "to analyse again" in the new counts and filters, never as "neither": it was not asked the question. A Rewritten file's kept result is not one: it cannot be redone (ADR 0011). ADR 0011 still holds: the Rules version never makes an Analysis stale, nothing is scanned automatically, and the status and Label stay as they are until someone runs a Library scan. A scan scope for these images, on the page and in WP-CLI, joins the three of ADR 0013.

**Wording that must not overclaim.**
- The page lists what needs attention (to review, errors, never analysed, earlier rules) and, when there is nothing, "No image waiting for review". There is no green "all clear": no marker does not prove no AI.
- The tools summary, the ten most frequent, is titled "AI tools mentioned in the metadata": a name does not prove use.
- In the technical details the deciding Signal stands apart. The other AI Signals are "Confirmations" only when IPTC or C2PA already gives `generated` or `edited`, otherwise "Other AI traces"; Signals that conflict or do not indicate AI go under "Other information".

**CSV.** The new columns (IPTC, C2PA, signature, AI tool, deciding Signal, confidence, Rules version) come after the existing ones, so imports keyed on position keep working. Prompts, free text and C2PA addresses are never exported.

As built (#58): the deciding Signal is given by its kind, container and scope, never its value, since a Known generator Signal keeps the whole software field; the AI tool column holds names of the plugin's lists. An Earlier-rules analysis says "To analyse again" under IPTC and AI tool only: the other columns say what was read then. What was not found is "None found" only when the file was read in full, by the rule of "neither", otherwise "Not known". The AI tool column asks for more, since a tool can also be named in free text or in the C2PA manifest: with a skipped text, an unreadable manifest store, or a Rewritten file's kept result from earlier rules, it says "Not known" unless a name was found. An image never analysed has these cells empty.

**One release.** Detection and interface ship together in 1.1.0, so a library needs only one new scan.

Left out of 1.1.0: filters in the grid view, a filter by tool, and checking files before upload, which is the standalone tool's job (ADR 0014).
