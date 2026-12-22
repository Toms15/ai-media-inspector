# How a C2PA manifest declares an invisible watermark

Research for #52. Baseline: **C2PA Technical Specification 2.5 (October 2026)**, the latest version at the access date, compared with 1.4, 2.0, 2.1, 2.2, 2.3 and 2.4, whose manifests are still in circulation. All sources were accessed on **2026-12-22**. Only the specification and the algorithm list were used, no C2PA reader; nothing was checked against a file written by a real tool.

> **Summary**
>
> - Two things can declare a watermark: an **action** (`c2pa.watermarked`, `c2pa.watermarked.bound`, `c2pa.watermarked.unbound`) and a **soft binding assertion** (`c2pa.soft-binding`), whose `alg` names the algorithm.
> - **A soft binding is not always a watermark**: it can be a fingerprint, and the assertion does not say which. Only the C2PA algorithm list does.
> - Neither says anything about AI.

## 1. The actions

| Action | Meaning in 2.5 | Since |
|---|---|---|
| `c2pa.watermarked` | "[DEPRECATED] An invisible watermark was inserted into the digital content for the purpose of creating a soft binding." | 2.0 ([2.0 §18.12][20-actions]); deprecated in 2.3 ([2.3 §18.15.5][23-wm]) |
| `c2pa.watermarked.bound` | "An invisible watermark was inserted into the digital content for the purpose of creating a soft binding." | 2.3 ([2.3 §18.15.1][23-actions]) |
| `c2pa.watermarked.unbound` | "An invisible watermark was inserted into the digital content without creating a soft binding." | 2.3 |

Source for the wording: [2.5 §16.4.1.1][25-actions]. 1.4 has no such action. An invisible watermark is "information incorporated in a substantially human imperceptible way into the digital content", for example to identify the asset or point to a manifest ([2.5 §2.4.3][25-invisible]).

With `c2pa.watermarked.bound`, "a soft binding assertion shall also be included in the C2PA Manifest to describe the inserted watermark", and the action "should reference one or more of these corresponding soft binding assertions using the `relatedAssertions` field" ([2.5 §16.4.1.5][25-wm]). The reference is a recommendation, and new in 2.4 ([2.4 §18.15.5][24-wm]). For `c2pa.watermarked` the soft binding has been required since 2.0 ([2.0 §18.12.5][20-wm]). A validator rejects a claim with either action and no `c2pa.soft-binding` ([2.5 §14.10.4.2.4][25-val]). `c2pa.watermarked.unbound` has no field for the algorithm.

## 2. The soft binding assertion

- The label is `c2pa.soft-binding`, in every version from 1.4 ([1.4 §19.10][14-sb]) to 2.5 ([2.5 §16.3.7.1][25-sb]). Several instances take the usual `__N` suffix.
- `alg` is a text string, "identifying the soft binding algorithm and version of that algorithm" ([2.5 §16.3.7.2][25-sbschema]). The schema gives it no maximum length. `blocks[].value` holds the binding's value, which the plugin has no use for.
- A soft binding describes "a fingerprint computed from the digital content **or** an invisible watermark embedded within the digital content" ([2.5 §12.2.3.1][25-softb]). No field of the assertion tells the two apart.

## 3. The algorithm list

`alg` "should be among those algorithms listed" in the C2PA soft binding algorithm list ([2.5 §12.2.3.2][25-ref]), a JSON file at <https://sbal.c2pa.org>. Each entry has a `type`, "either 'watermark' or 'fingerprint'" ([2.5 §16.3.7.4][25-list]). In 2.1 and 2.2 a listed algorithm was mandatory ("shall", [2.1 §9.3.1][21-ref]); 1.4 and 2.0 had no list, "no soft binding algorithms defined" ([1.4 §10.3.1][14-pre], [2.0 §9.3.1][20-pre]), and the example in 1.4 uses `phash`.

The list read here is commit [`f789761`][list-commit] of `c2pa-org/specifications` (2026-12-14, CC BY 4.0), with 87 entries: 20 fingerprints and 67 watermarks, 35 of them for images. Examples:

| `alg` | Type | Media |
|---|---|---|
| `com.adobe.trustmark.P`, `.Q`, `.C`, `.F` | watermark | image |
| `com.digimarc.validate.1` | watermark | audio, video, text, image |
| `com.adobe.icn.dense` | fingerprint | image |
| `io.iscc.v0` | fingerprint | text, image, audio, video, application |

The longest name in it has 42 bytes.

## 4. What the specification leaves open, and the reading chosen

| Open point | Conservative reading |
|---|---|
| A soft binding does not say whether it is a watermark. | Alone, it declares one only when the list gives its `alg` the type `watermark`. A listed fingerprint never counts. An unlisted `alg` alone is not reported. |
| With an action and several soft bindings, `relatedAssertions` is optional, so the one that describes the watermark may not be marked. | Listed watermarks are named. Without one, an unlisted `alg` is named only when it is the only one left after the fingerprints; otherwise, or when another soft binding could not be read, the watermark is reported without a name. `relatedAssertions` is not followed: it would only add a name in that last case. |
| The CDDL comment lets a missing `alg` come from `alg_soft` in the enclosing structure, while the schema and [2.5 §16.3.7.3][25-req] require `alg` itself. | A soft binding without `alg` gives no name, and counts as one that could not be read. |
| The list grows. | The entries are copied into the code, because the plugin makes no network request; an algorithm added later is unlisted until the copy is updated. |
| An update manifest may carry only `c2pa.edited.metadata`, `c2pa.opened`, `c2pa.published` and `c2pa.redacted` actions ([2.5 §11.3.3][25-update]), so the watermark action of an updated file is in its parent. | Only the active manifest is read (#52), so such a watermark is not reported. |

Not a declaration about this file, and not read: `softBindingsMatched` and `softBindingAlgorithmsMatched` in an ingredient, which say how the ingredient's manifest was found ([2.5 §16.4.1.10][25-lookup]), and the `c2pa.watermarked*` roles of a region of interest.

[14-sb]: https://spec.c2pa.org/specifications/specifications/1.4/specs/C2PA_Specification.html#_soft_binding_2
[14-pre]: https://spec.c2pa.org/specifications/specifications/1.4/specs/C2PA_Specification.html#_pre_defined
[20-pre]: https://spec.c2pa.org/specifications/specifications/2.0/specs/C2PA_Specification.html#_pre_defined
[20-actions]: https://spec.c2pa.org/specifications/specifications/2.0/specs/C2PA_Specification.html#_actions
[20-wm]: https://spec.c2pa.org/specifications/specifications/2.0/specs/C2PA_Specification.html#_watermarking
[21-ref]: https://spec.c2pa.org/specifications/specifications/2.1/specs/C2PA_Specification.html#_list_of_allowed_soft_binding_algorithms
[23-actions]: https://spec.c2pa.org/specifications/specifications/2.3/specs/C2PA_Specification.html#_description_14
[23-wm]: https://spec.c2pa.org/specifications/specifications/2.3/specs/C2PA_Specification.html#_watermarking
[24-wm]: https://spec.c2pa.org/specifications/specifications/2.4/specs/C2PA_Specification.html#_watermarking
[25-invisible]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_invisible_watermark
[25-update]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_update_manifests
[25-softb]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_general_3
[25-ref]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_referenced_list_of_soft_binding_algorithms
[25-val]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_c2pa_actions_validation
[25-sb]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_description_11
[25-sbschema]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_schema_and_example_8
[25-req]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_requirements
[25-list]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_soft_binding_algorithm_list
[25-actions]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_description_12
[25-wm]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_watermarking
[25-lookup]: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_soft_binding_lookup
[list-commit]: https://github.com/c2pa-org/specifications/blob/f7897617d9a7e68ac77a0d8dadd90b28d85352ed/supplemental-ui/softbinding-alg-list/softbinding-algorithm-list.json
