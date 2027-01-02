# Imprinta – AI Image Provenance

A WordPress plugin that looks for AI-generation markers in image metadata, records what it found, and lets people declare what the file cannot tell.

## Language

**Marker**:
Something in an image file's metadata that says the image was generated or edited with AI: an IPTC Digital Source Type, generation parameters, an AIGC label, an IPTC AI field, a Known generator name, or an AI mention.
_Avoid_: Watermark, tag, flag

**Signal**:
One Marker found in one file, with the container it came from (XMP, EXIF, IPTC, C2PA manifest, PNG text chunk, PNG property chunk, JPEG comment), its Confidence, and its Scope: the file itself (`active`), or a C2PA ingredient that is `parentOf` the file, a `componentOf` it, or whose relationship cannot be told. A Digital Source Type value that is not a Marker, a C2PA `c2pa.ai-disclosure` assertion, a Declared watermark, and an IPTC AI Prompt Writer Name or AI System Version Used may be kept as a Signal for the technical details; they never decide the status.
_Avoid_: Hit, match, finding

**Known generator**:
An AI image tool, or the model or company behind one (`gpt-image`, `OpenAI`), whose name is found in a field that states the software used: XMP Creator Tool and Software, also in a PNG property chunk, EXIF and PNG `Software`, IPTC Originating Program, and the claim generator and the actions' `softwareAgent` of the active C2PA manifest. It asks for a Review and never confirms AI (ADR 0016).
_Avoid_: AI software, detected tool

**AI tool**:
A tool of the plugin's lists that a file's metadata names: in a field that states the software or the AI system used, or as an AI mention. Every spelling of a tool counts as one, and a file can name several, but one software field value names only the most specific (ADR 0016). The name does not prove the tool was used. It is not the Detection result's tool, the first software found, which may be an editor (ADR 0017).
_Avoid_: Tool used, detected tool

**AI mention**:
An unambiguous AI tool name, or a phrase such as "AI generated", found in free text a person may have typed: a description, title, credit, instruction or comment. It asks for a Review and never confirms AI; a negated phrase is not one, and does not mean "not AI" either. Its Signal keeps the field's name and the listed name or phrase that matched, never the text around it (ADR 0016).
_Avoid_: Known generator (that one is in a software field), hint

**AIGC label**:
The machine-readable declaration of AI-generated content that Chinese providers write under GB 45438-2025. It is certain when its `Label` is exactly 1, and gives `generated`; any other value, or a label that cannot be read, is uncertain and gives `review` (ADR 0016). Separate from both IPTC and C2PA.
_Avoid_: Label (alone: that is the frontend notice), Chinese watermark

**IPTC AI field**:
An IPTC property that records how AI was used. Only AI System Used and AI Prompt Information are Markers: they say AI was used, not whether the image was generated or edited. AI Prompt Writer Name and AI System Version Used are information only (ADR 0016).
_Avoid_: Digital Source Type (a different property)

**Confirmation**:
An AI Signal that agrees with an image already `generated` or `edited` by its Digital Source Type in IPTC or C2PA. Without such a declaration it is simply another AI trace.
_Avoid_: Proof

**Container**:
The structure inside the file a Signal was read from: JPEG APP1/APP11/APP13 segments and comments, PNG chunks, WebP chunks, ISOBMFF boxes and items.
_Avoid_: Block, section

**PNG property chunk**:
A PNG text chunk that holds one XMP property under its prefixed name, such as `Iptc4xmpExt:DigitalSourceType`. ImageMagick writes them beside the XMP, and they can outlive it. Each property on a closed list follows the rule it has in XMP; a Digital Source Type found there ranks just below one in XMP (ADR 0016).
_Avoid_: PNG text chunk (alone: those have keywords of their own), raw profile (that one holds a whole XMP, EXIF or IPTC block)

**Digital Source Type**:
The IPTC controlled-vocabulary value describing how an image was made. `trainedAlgorithmicMedia` means generated, `compositeWithTrainedAlgorithmicMedia` means edited with AI; `algorithmicMedia` alone does not mean generative AI.
_Avoid_: Source, origin

**C2PA manifest**:
A Content Credentials record embedded in the file (JUMBF). A file's **C2PA presence** is `embedded` when it carries a manifest store, `remote_reference` when it carries only a Remote manifest reference, `none` otherwise; an embedded store always wins over a reference, even when unreadable (ADR 0010). Either says the file carries provenance, **not** that it is AI: cameras sign photos too. The **active manifest** (the last one in the store) describes the file itself; **ingredients** describe the files it was made from. A store can be present but **unreadable**: some manifest in it is Brotli-compressed, or the store is damaged or one of several. Presence is still reported. A compressed manifest gives no Signal, while a readable active manifest beside it still gives its own; the store as a whole is still called unreadable (ADR 0009).
_Avoid_: Signature (for the manifest as a whole), certificate

**Declared watermark**:
An invisible watermark that a file's active C2PA manifest says was inserted, by an action or by a soft binding whose algorithm the C2PA list calls a watermark, kept with that algorithm's name when it is known without doubt. Information only: it is a statement in the Content Credentials, not something seen in the pixels, it is not a Marker, and it never changes the Detected status (ADR 0016).
_Avoid_: Watermark (alone), watermark found, detected watermark

**Provenance combination**:
Which of the two standards a file carries: IPTC and C2PA, IPTC only, C2PA only, or neither. IPTC counts with any Digital Source Type in the file's XMP or in a PNG property chunk (one only inside a C2PA manifest counts as C2PA), and C2PA counts embedded or as a Remote manifest reference. It says the metadata is there, **not** that it declares AI (ADR 0017).
_Avoid_: Marking, AI metadata

**Remote manifest reference**:
An XMP `dcterms:provenance` URI pointing at a C2PA manifest stored outside the file, such as Adobe's cloud. It counts only as an absolute `https` URI of at most 255 bytes, and only when no manifest store is embedded. Information only: never fetched, never a Signal, never changes the Detected status, and shown as plain text, never as a link. Its Signature state is `not_verified` (ADR 0010).
_Avoid_: Remote manifest (alone: the manifest itself is never retrieved), cloud manifest

**Signature state**:
Whether a file's C2PA manifest was signed and checked: `unsigned` exactly when C2PA presence is `none`; `not_verified` whenever no Signature verifier validated it, and always for a Remote manifest reference; otherwise `valid` (trusted issuer), `untrusted` (valid, but from an issuer that could not be verified) or `invalid`, judged on the active manifest alone. `untrusted` is not `invalid`: C2PA still wins. Only `invalid` stops C2PA winning and gives `review` unless a source outside C2PA gives `generated` or `edited`. A failure only in an ingredient's manifest leaves the state as the active manifest's and is recorded as an **ingredient failure**: every Signal from an ingredient then gives `review` at most (ADR 0015).

**Detected status**:
What the last Analysis concluded: `generated`, `edited`, `review`, `no_marker`, `unsupported`, `error`, or `not_scanned` when none has run.
_Avoid_: Result (for the status alone), verdict

**No marker found** (`no_marker`):
The Analysis read the file and found no Marker. It never means the image is not AI.
_Avoid_: Not AI, clean, human-made

**Review** (`review`):
A weak or ambiguous Signal a person should look at, such as a known generator name alone, or an AI Marker only in an ingredient whose relationship to the file cannot be told.
_Avoid_: Suspected, probable

**Manual choice**:
A person's declaration about an image: `auto` (defer to the Detected status), `generated`, `edited` or `not_ai`. It always wins, no scan overwrites it, and it records who made it and when. Only a Manual choice can say `not_ai`.
_Avoid_: Override (in UI text)

**Effective status**:
The Manual choice when it is not `auto`, otherwise the Detected status; a `no_marker` from a Provisional analysis is `provisional` instead, so it is never shown, filtered or counted as a final `no_marker` (ADR 0012). Labels and counts use it.

**Analysis**:
One run of a Detector on one attachment's file, stored as `_imprinta_*` post meta with the path of the file it read, that file's size, mtime and hash (for a Rewritten file, those of the file now on disk), the detector version and the Rules version (ADR 0011). An Analysis stored before the Rules version was recorded shows it as unknown.
_Avoid_: Check, inspection

**Stale analysis**:
An Analysis whose file (the one it read, ADR 0011) has since changed or is gone, judged on size and mtime after `clearstatcache()` (the hash is recomputed only when the file is analysed again); `update_attached_file` is only a signal to check. A Provisional analysis is also stale once the Original file is known. It must be redone, but a result with a Marker can outlive the redo: see Rewritten file. The detector version and the Rules version never make an Analysis stale, and neither does a missing Rules version; after an update, a "scan all" can be run by hand.
_Avoid_: Outdated, expired

**Rewritten file**:
A file changed after its Markers were read, by something that is no Replacement: usually a plugin that converts, resizes or compresses images and drops the metadata. With no Marker of its own, it keeps the earlier result, marked as read before the change; if the attachment is pointed to another file after the upload, the result is `review` instead, even when the old file is still there (ADR 0011). Its signature is never checked.
_Avoid_: Optimized file, stripped file

**Replacement**:
A new image put in the place of an attachment's file, recognized because the new file passes through the WordPress upload filters. It is analysed as a new image, and the earlier result is dropped.
_Avoid_: Rewrite, update

**Earlier-rules analysis**:
An Analysis made under a Rules version lower than the current one, or with none recorded. It stays valid and is not a Stale analysis; it is worth redoing because newer rules may find more. A Rewritten file's kept result is not one: it cannot be redone (ADR 0011).
_Avoid_: Stale analysis, outdated analysis

**Original file**:
The file as uploaded, before WordPress scaled it (`wp_get_original_image_path()`). An optimizer may have rewritten it in place: see Rewritten file. When only a processed version is available, the Analysis says so.

**Provisional analysis**:
An Analysis that read only a processed version of the upload, or may have: a browser-made JPEG of a HEIC, an upload from the block editor's upload queue with no marker before `/finalize`, or a `-scaled` copy with no Original file. Its result, `no_marker` above all, is never shown or counted as final; it becomes final when the Original file is analysed, or when `/finalize` shows there was no HEIC original; a HEIC-derived upload (`convert_format` sent) becomes final only once its HEIC is analysed (ADR 0011).
_Avoid_: Partial analysis (a partial read is something else, ADR 0008)

**Detector**:
The component that reads a file's metadata into a Detection result: the PHP detector, and the TypeScript port of the standalone tool (ADR 0014). There is one Detector per runtime; `c2patool` is not one (see Signature verifier).
_Avoid_: c2patool detector

**Signature verifier**:
An optional component that checks the signature of a file's C2PA manifest and sets the Signature state (and any ingredient failure) on the Detector's Detection result; it reads no Signals. Today the only one is the official `c2patool` binary. When it is absent or fails, the Signature state stays `not_verified` and the rest of the result is unchanged (ADR 0015).
_Avoid_: Validator (alone), c2patool detector

**Detection result**:
The immutable output of a Detector, with the Signature state a Signature verifier may set: Detected status, Signals, tool, AI tools, creation date, whether the XMP or a PNG property chunk carries a Digital Source Type, C2PA presence (`embedded`, `remote_reference` or `none`; whether an embedded store was readable; the Remote manifest reference's URI), Signature state and ingredient failure, detector version (or the Signature verifier's version beside it), Rules version, free-text fields that could not be read and PNG chunks with a wrong CRC, both skipped (information only, ADR 0016, ADR 0008), error. The error comes with `error`, or with `generated`, `edited` or `review` after a **partial read**: one container was damaged, but an intact one gave an AI Signal (ADR 0008).

**Rules version**:
The version of the detection rules, carried by the shared fixture corpus: image files with the Detection result each must give. A Detector states the Rules version whose corpus it passes, and a Detection result reports it beside the detector version. Two Detectors on the same Rules version must give the same Detection result for the same file (ADR 0014).
_Avoid_: Detector version (that one names an implementation, not the rules)

**Rule catalogue**:
The description, in the plugin's code, of every Signal kind: where it is read, what it leads to and what is stored. It is the single source of the "How it works" tab, and a kind without an entry fails the checks (ADR 0019). It describes the rules; the Detector applies them.
_Avoid_: Help text, rule list

**Library scan**:
A batched run of Analyses over many attachments, paged by an ID cursor, resumable, guarded by a lock.
_Avoid_: Bulk scan, crawl

**Label**:
The frontend notice shown for an image whose Effective status is `generated` or `edited`. Never shown for `review`.
_Avoid_: Badge, disclaimer

**Status icon**:
The indicator over a thumbnail in the admin Media Library grid for an image whose Effective status is `generated` or `edited`, with a different glyph for each and its status read by screen readers. Shown by the same rule as the Label, but it is not a Label: it never reaches the frontend.
_Avoid_: Badge

**Marker writing**:
Adding an IPTC Digital Source Type (`generated` or `edited`), and optionally the AI system used, to a JPEG, PNG or WebP at a person's request, only when the Detected status is neither `generated` nor `edited`. It only adds: it never replaces or removes a value, and never writes to a file with C2PA (ADR 0018).
_Avoid_: Tagging, stamping, certifying

**Marked copy**:
A new attachment made from an image's Original file by Marker writing, with the source's texts and none of its plugin data. The default mode; writing to the attachment's own files is an opt-in setting (ADR 0018).
_Avoid_: Duplicate, clone

**Write record**:
Who did a Marker writing, when, which value and in which mode. Shown only in the admin, never on the frontend (ADR 0018).
_Avoid_: Signature, certificate

**Free plugin**:
The plugin distributed on WordPress.org. Complete for one site: it detects Markers, records Manual choices, writes Markers and shows the Label. Nothing in it is locked, and none of its features ever moves to the Pro add-on (ADR 0022).
_Avoid_: Lite, basic version

**Pro add-on**:
A separate paid plugin, for agencies looking after many sites, that extends the Free plugin with history and evidence, review workflow, client reports, multi-site operation and integrations. It works only while the Free plugin is installed and active, and never replaces it (ADR 0022).
_Avoid_: Premium version, Pro plugin

**History**:
The Pro add-on's append-only record of everything that happened to an image's AI status: each Analysis and its result, each Manual choice with who, when, the earlier value and the Reason, each Marker writing. Entries are added, never edited from the interface (ADR 0022).
_Avoid_: Log, audit log, changelog

**Reason**:
The text a person gives for a Manual choice, required by the Pro add-on when the site asks for it, above all for `not_ai`. It is part of the History.
_Avoid_: Note, comment, justification

**Review queue**:
The Pro add-on's list of images waiting for a person's decision (Detected status `review`, or an Upload declaration answered "don't know"), each optionally assigned to a reviewer.
_Avoid_: Inbox, to-do list

**Upload declaration**:
The Pro add-on's question to the person who uploaded an image without a `generated` or `edited` Detected status: generated with AI, edited with AI, not AI, or don't know. Any answer but "don't know" becomes a Manual choice with its Reason; "don't know" sends the image to the Review queue.
_Avoid_: Upload form, self-certification

**Client report**:
A periodic summary of one site's images by status, the decisions taken in the period and by whom, what waits for review and how many AI images carry the Label, branded with the agency's name. It reports what was declared and decided; it never certifies compliance.
_Avoid_: Compliance report, audit certificate

**Policy profile**:
An exportable set of the plugin's site settings (Label, Upload declaration, Reason, reports) that an agency applies to many sites at once.
_Avoid_: Preset, template

