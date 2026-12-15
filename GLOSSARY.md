# AI Media Inspector

A WordPress plugin that looks for AI-generation markers in image metadata, records what it found, and lets people declare what the file cannot tell.

## Language

**Marker**:
Something in an image file's metadata that says the image was generated or edited with AI: an IPTC Digital Source Type, generation parameters, or a known generator name.
_Avoid_: Watermark, tag, flag

**Signal**:
One Marker found in one file, with the container it came from (XMP, EXIF, IPTC, C2PA manifest, PNG text chunk), its Confidence, and its Scope.
_Avoid_: Hit, match, finding

**Container**:
The structure inside the file a Signal was read from: JPEG APP1/APP11/APP13 segments, PNG chunks, WebP chunks, ISOBMFF boxes and items.
_Avoid_: Block, section

**Digital Source Type**:
The IPTC controlled-vocabulary value describing how an image was made. `trainedAlgorithmicMedia` means generated, `compositeWithTrainedAlgorithmicMedia` means edited with AI; `algorithmicMedia` alone does not mean generative AI.
_Avoid_: Source, origin

**C2PA manifest**:
A Content Credentials record embedded in the file (JUMBF). Its presence says the file carries provenance, **not** that it is AI: cameras sign photos too. The **active manifest** describes the file itself; **ingredients** describe the files it was made from.
_Avoid_: Signature (for the manifest as a whole), certificate

**Signature state**:
Whether a C2PA manifest's signature was checked: `not_verified` whenever `c2patool` did not validate it, otherwise `valid` or `invalid`.

**Detected status**:
What the last Analysis concluded: `generated`, `edited`, `review`, `no_marker`, `unsupported`, `error`, or `not_scanned` when none has run.
_Avoid_: Result (for the status alone), verdict

**No marker found** (`no_marker`):
The Analysis read the file and found no Marker. It never means the image is not AI.
_Avoid_: Not AI, clean, human-made

**Review** (`review`):
A weak or ambiguous Signal a person should look at, such as a known generator name alone, or an AI Marker only in an ingredient.
_Avoid_: Suspected, probable

**Manual choice**:
A person's declaration about an image: `auto` (defer to the Detected status), `generated`, `edited` or `not_ai`. It always wins, no scan overwrites it, and it records who made it and when. Only a Manual choice can say `not_ai`.
_Avoid_: Override (in UI text)

**Effective status**:
The Manual choice when it is not `auto`, otherwise the Detected status. Labels and counts use it.

**Analysis**:
One run of a Detector on one attachment's file, stored as post meta with the file's hash and the detector version.
_Avoid_: Check, inspection

**Stale analysis**:
An Analysis whose file has since changed (different path or hash) or whose detector version is older than the current one. It must be redone.
_Avoid_: Outdated, expired

**Original file**:
The file as uploaded, before WordPress scaled it or an optimizer rewrote it (`wp_get_original_image_path()`). When only a processed version is available, the Analysis says so.

**Detector**:
The component that turns a file into a Detection result. The PHP detector reads the file itself; the optional `c2patool` detector calls the official binary and falls back to the PHP detector.

**Detection result**:
The immutable output of a Detector: Detected status, Signals, tool, creation date, C2PA presence, Signature state, detector version, error.

**Library scan**:
A batched run of Analyses over many attachments, paged by an ID cursor, resumable, guarded by a lock.
_Avoid_: Bulk scan, crawl

**Label**:
The frontend notice shown for an image whose Effective status is `generated` or `edited`. Never shown for `review`.
_Avoid_: Badge, disclaimer
