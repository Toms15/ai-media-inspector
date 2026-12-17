# c2patool CLI: reading and validating C2PA manifests

Research for #3 (input to the decisions in #1). Every source was accessed on 2026-12-15. Nothing here was installed or run: all findings come from source, docs and the spec.

> **Impact on decisions in #1**
>
> - **Decision 1** (*if c2patool says the C2PA signature is invalid, C2PA does not win and status is `review`*): **this works, with one condition.** An invalid signature does **not** change the exit code. c2patool exits 0 and writes `"validation_state": "Invalid"` in the JSON on stdout: the default read prints the JSON and returns `Ok` whatever the state ([main.rs L1020-L1035](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1020-L1035)). The only test that asserts this ([integration.rs L955-L966](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L955-L966), `external_manifest_default_read_rejects_mismatch`) uses `--external-manifest` with a mismatched sidecar, not a tampered embedded manifest; confirm the embedded case with a fixture (Open question 8). The plugin must parse `validation_state` and must not rely on the exit code. A missing trust list is a separate problem. By default no trust anchors are configured, so a correctly signed file comes back as `Valid` (with `signingCredential.untrusted`), not `Trusted`. Decision 1 must say whether "untrusted" counts as "invalid". Recommendation: no. Treat it as its own `untrusted` state (see §5). **Accepting this changes `GLOSSARY.md`**, whose Signature state today is only `not_verified` | `valid` | `invalid`.
>   - **Ingredients can demote a sound active manifest.** `validation_state` is `Invalid` whenever any **ingredient delta** has a non-tolerated failure, even if the active manifest itself validates ([validation_results.rs L421-L488](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L421-L488)). Under decision 1 a broken ingredient manifest therefore turns an otherwise valid AI marker into `review`. Option: read `validation_results.activeManifest.failure` separately from `ingredientDeltas` (Open question 9).
> - **Decision 4** (*c2patool runs in a WP-Cron single event after upload*): **this works.** The default read is **not offline**: remote manifests are fetched by default. The plugin must pass its own `--settings` file that turns off remote fetches and network hosts (§6), apply its own process timeout, and never use `--info`, `--tree` or `--certs`, because those modes ignore `--settings`. Prebuilt Linux binaries exist only for x86_64 glibc, so the PHP fallback will often be the path that actually runs.

## 1. Version, release date, distribution

- **c2patool has moved out of `c2pa-rs/cli/`.** Commit [40d0218 "chore: Remove c2patool from this repo…" (#2617)](https://github.com/contentauth/c2pa-rs/commit/40d0218b53) (2026-09-10) says "c2patool now lives in its own repository (contentauth/c2patool)". The [c2pa-rs README](https://github.com/contentauth/c2pa-rs/blob/main/README.md) says the same.
- **Latest release: `v0.29.1`, published 2026-12-11** on [contentauth/c2patool releases](https://github.com/contentauth/c2patool/releases/tag/v0.29.1) and marked Latest. Its [CHANGELOG](https://github.com/contentauth/c2patool/blob/v0.29.1/CHANGELOG.md) dates it "11 December 2026" and lists "Bump c2pa dependency to 0.92.8". The lockfile resolves `c2pa` 0.92.8 ([Cargo.lock](https://github.com/contentauth/c2patool/blob/v0.29.1/Cargo.lock)). The release before it was v0.29.0 (2026-11-12).
- c2pa-rs still has a `c2patool-v0.27.23` tag (2026-11-10). Its notes say it is a v0.90 maintenance backport ([release](https://github.com/contentauth/c2pa-rs/releases/tag/c2patool-v0.27.23)), and it is not the current line. The [README](https://github.com/contentauth/c2patool/blob/v0.29.1/README.md#L50-L51) says the old releases are on c2pa-rs, tagged `c2patool-vX.Y.Z`.
- **Binaries** are attached to each GitHub release: `universal-apple-darwin.zip`, `x86_64-pc-windows-msvc.zip`, `x86_64-unknown-linux-gnu.tar.gz`, plus SBOM JSON ([release assets](https://github.com/contentauth/c2patool/releases/tag/v0.29.1); [README L40-48](https://github.com/contentauth/c2patool/blob/v0.29.1/README.md#L40-L48)). It is also available through Homebrew (`brew install c2patool`, [README L32-38](https://github.com/contentauth/c2patool/blob/v0.29.1/README.md#L32-L38)) and crates.io. There is **no linux-arm64 and no musl build**, and only glibc is tested ([support-tiers.md](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/support-tiers.md)).

## 2. CLI syntax for reading (v0.29.1)

The argument definitions are in [`src/main.rs` L82-196](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L82-L196). The syntax is `c2patool <ASSET_PATH> [OPTIONS] [SUBCOMMAND]` ([usage.md L5-14](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md#L5-L14)).

| Invocation | What it prints | Source |
|---|---|---|
| `c2patool <file>` | Summary manifest-store JSON (`Reader::json_checked`) on stdout | [main.rs L1492-1495](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1492-L1495), [L1020-1035](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1020-L1035) |
| `-d` / `--detailed` | Detailed, C2PA-formatted JSON (conflicts with `--crjson`) | [L112-114](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L112-L114) |
| `--crjson` | The standardized crJSON format | [L116-118](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L116-L118) |
| `--info` | Plain-text summary, **not JSON**. Built from an ingredient with a default context, so `--settings` is ignored | [L160-162](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L160-L162), [L1091-1098](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1091-L1098), [info.rs L19-80](https://github.com/contentauth/c2patool/blob/v0.29.1/src/info.rs#L19-L80) |
| `--certs` | PEM chain of the active manifest's signer. Uses `C2paContext::new()`, so `--settings` is ignored | [L149-151](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L149-L151), [L1100-1115](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1100-L1115) |
| `--tree` | Text tree. Uses `Reader::default()`, so `--settings` is ignored | [L145-147](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L145-L147), [L1117-1120](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1117-L1120), [tree.rs L86-88](https://github.com/contentauth/c2patool/blob/v0.29.1/src/tree.rs#L86-L88) |
| `--external-manifest <file.c2pa>` | Validates against a sidecar instead of the embedded or remote manifest | [L131-135](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L131-L135) |
| `-o <dir>` | Writes the report and thumbnails to a folder instead of stdout (not wanted here) | [usage.md L63-69](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md#L63-L69) |

**stdout vs stderr.** The JSON report goes to stdout with `println!` ([L1031](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1031)). `main()` returns `anyhow::Result<()>` ([L1046](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1046)), so errors go to stderr; the integration tests assert error text on `.stderr` ([tests L63-70](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L63-L70)). Logging defaults to the `error` level and can be raised with `RUST_LOG` ([L1067-1068](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1067-L1068)). The plugin should clear `RUST_LOG` in the child environment.

**Settings file (the only switch for network and trust).** Use `--settings <path>`, or the env var `C2PATOOL_SETTINGS`. The default path is `<config_dir>/c2pa/c2pa.toml` ([L187-205](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L187-L205)). Points to know:
- If the file does not exist, defaults are used **silently** ([L805-810](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L805-L810)). The plugin must check that its file exists.
- The file needs a `.json` or `.toml` extension ([c2pa settings/mod.rs L1024-1032](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L1024-L1032)). The format is `{"version": 1, "trust": …, "core": …, "verify": …}` ([context-settings.md L280-304](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/docs/context-settings.md#L280-L304)). This repo file is the source of the opensource.contentauthenticity.org "Configuring SDK settings" page; the rendered page did not return content to the fetch tool.
- **Trust sidecars** named `c2pa-trust-list.pem`, `c2pa-trust-store.cfg` and the like, placed in the same directory as the settings file, are loaded automatically and turn on trust checks ([L682-755](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L682-L755), [L57-70](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L57-L70)). So the plugin should keep its settings file in a dedicated directory.
- **There is no `--no-remote` or offline flag.** Offline behavior comes only from settings (§6).

**Trust options.**
- The `trust` subcommand takes `--trust_anchors`, `--allowed_list`, `--trust_config` and `--trust_list_uri`. Each also has an env var: `C2PATOOL_TRUST_ANCHORS`, `C2PATOOL_ALLOWED_LIST`, `C2PATOOL_TRUST_CONFIG`, `C2PATOOL_TRUST_LIST_URI` ([L241-259](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L241-L259)).
- Values can be a **file path or a URL**. A URL is fetched with `reqwest::blocking::get` on every run ([L540-559](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L540-L559); [usage.md L293-294](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md#L293-L294)). The plugin should pass a local PEM path only, and clear the `C2PATOOL_*` env vars.
- `init trust` downloads the official C2PA trust list next to the settings file one time ([usage.md L296-316](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md#L296-L316)).
- Example for the plugin: `c2patool <file> --settings <dir>/c2pa.json trust --trust_anchors <dir>/C2PA-TRUST-LIST.pem`. Note that the subcommand comes after the path ([usage.md L323-327](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md#L323-L327)).

## 3. Output shape (default `c2patool <file>`)

These are the serde definitions in c2pa 0.92.8, the version the v0.29.1 binary uses:

- **Top level** ([reader.rs L89-106](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/reader.rs#L89-L106)), with `skip_serializing_none`:
  - `active_manifest`: label string
  - `manifests`: map keyed by manifest label
  - `validation_status`: array of **error** statuses only ([reader.rs L653-668](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/reader.rs#L653-L668), [L959](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/reader.rs#L959))
  - `validation_results`
  - `validation_state`
- **`validation_results`** ([validation_results.rs L113-138](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L113-L138)) has these keys:
  - `activeManifest` holds `{success[], informational[], failure[]}` ([StatusCodes L60-66](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L60-L66)).
  - `ingredientDeltas` is a list of `{ingredientAssertionURI, validationDeltas: {success, informational, failure}}` ([L735-742](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L735-L742)).
  - `specVersion` and `trustListUri` are also present.
  - This matches the spec CDDL `validation-results-map` ([spec 2.3 §15.2](https://spec.c2pa.org/specifications/specifications/2.3/specs/C2PA_Specification.html#_standard_status_codes)).
- **A status entry** is `{code, url?, explanation?}` ([validation_status.rs L36-60](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_status.rs#L36-L60)).
- **`validation_state`** is the enum `Invalid` / `Valid` / `Trusted`, serialized as those exact strings ([validation_results.rs L38-55](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L38-L55); tests match `"validation_state": "Valid"` in [integration.rs L951](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L951)).
- **Manifest** ([manifest.rs L55-141](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/manifest.rs#L55-L141)) has these fields:
  - `claim_generator` (legacy v1) and `claim_generator_info[]`
  - `title`, `format` (MIME), `instance_id`, `thumbnail`
  - `ingredients[]`: omitted when empty
  - `assertions[]`, each `{label, data, instance?, kind?, created?}` ([manifest_assertion.rs L37-52](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/manifest_assertion.rs#L37-L52))
  - `credentials`, `redactions`, `signature_info`, `label`, `claim_version`
- **`signature_info`** ([manifest.rs L732-763](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/manifest.rs#L732-L763)) has `alg`, `issuer`, `common_name`, `cert_serial_number`, `time` and `revocation_status`. The `cert_chain` is **not** serialized; only `--certs` prints it.

Illustrative skeleton, derived from the struct definitions above. It is **not** real tool output, and values are placeholders:

```json
{
  "active_manifest": "urn:c2pa:<uuid>",
  "manifests": {
    "urn:c2pa:<uuid>": {
      "claim_generator_info": [{ "name": "<generator>", "version": "<x.y>" }],
      "title": "<file name>",
      "format": "image/jpeg",
      "instance_id": "xmp:iid:<uuid>",
      "ingredients": [],
      "assertions": [
        { "label": "c2pa.actions.v2", "data": { "actions": [ { "action": "c2pa.created", "digitalSourceType": "<IPTC URI>" } ] } }
      ],
      "signature_info": {
        "alg": "Es256",
        "issuer": "<issuer O>",
        "common_name": "<signer CN>",
        "cert_serial_number": "<decimal>",
        "time": "<RFC 3339>"
      },
      "label": "urn:c2pa:<uuid>",
      "claim_version": 2
    }
  },
  "validation_status": [
    { "code": "signingCredential.untrusted", "url": "self#jumbf=/c2pa/urn:c2pa:<uuid>/c2pa.signature", "explanation": "<text>" }
  ],
  "validation_results": {
    "activeManifest": {
      "success": [ { "code": "claimSignature.validated" }, { "code": "claimSignature.insideValidity" }, { "code": "assertion.dataHash.match" } ],
      "informational": [ { "code": "signingCredential.ocsp.skipped" } ],
      "failure": [ { "code": "signingCredential.untrusted" } ]
    },
    "specVersion": "<semver>"
  },
  "validation_state": "Valid"
}
```

## 4. Exit codes

| Case | Exit | Output | Source |
|---|---|---|---|
| Manifest read, any validation outcome (`Trusted` / `Valid` / `Invalid`) | **0** | JSON on stdout | [main.rs L1020-1035](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1020-L1035) (default read prints JSON and returns `Ok` for any state); [tests L955-966](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L955-L966) (`Invalid` with `.success()`, but via `--external-manifest` with a mismatched sidecar, not a tampered embedded manifest); [L470-498](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L470-L498) (untrusted with `.success()`) |
| No manifest found | non-zero | stderr has `No claim found` (from `Error::JumbfNotFound`) | [main.rs L303-305](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L303-L305); [tests L63-70](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L63-L70) |
| Unsupported format | non-zero | `Unsupported file type` | [main.rs L307](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L307) |
| Missing file | non-zero | stderr has `os error` | [tests L47-52](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L47-L52) |
| Remote-only manifest while fetching is off | non-zero | `must fetch remote manifests from url …` | [store_io.rs L1162-1183](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/store/store_io.rs#L1162-L1183); [error.rs L161-165](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/error.rs#L161-L165) |
| JSON formatting failure (deep or malformed CBOR) | non-zero | `Error formatting output: …` | [main.rs L1020-1035](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1020-L1035) |

- Every error path returns `Err` from `main()`. Rust's `Termination` for an error result reports `EXIT_FAILURE` ([std docs](https://doc.rust-lang.org/std/process/trait.Termination.html)); in practice that is 1, but the source does not pin a specific number.
- The tests only assert `.failure()`, meaning non-zero. **No distinct exit codes exist**, so the plugin has to tell errors apart by the stderr text. That text is not a stable API.
- **A validation failure never changes the exit code** for a single file. Only the `fragment` subcommand exits with an error on invalid files ([main.rs L1474-1491](https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs#L1474-L1491)).

## 5. How signature validity is reported

**Spec** (latest published: C2PA 2.5, October 2026):
- **Valid manifest** ([§13.3.5](https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_valid_manifest)) requires all of:
  - the manifest is Well-Formed;
  - the claim signature gets `claimSignature.validated`;
  - the validity period check gets `claimSignature.insideValidity`;
  - the credential is not rejected with `signingCredential.ocsp.revoked`.
- **Trusted manifest** ([§13.3.6](https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_trusted_manifest)) means Valid **plus** `signingCredential.trusted`.

Codes in the [success](https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_success_codes), [informational](https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_informational_codes) and [failure](https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_failure_codes) tables:

| Code | Kind | Spec meaning (short) |
|---|---|---|
| `claimSignature.validated` | success | the claim signature validated |
| `claimSignature.insideValidity` | success | signed within the credential's validity period |
| `signingCredential.trusted` | success | the signing credential is trusted |
| `assertion.dataHash.match` | success | the asset's byte-range hash matches |
| `timeStamp.validated` / `timeStamp.trusted` | success | the time stamp is well-formed / its TSA is on the trust list |
| `signingCredential.ocsp.skipped` | informational | the validator chose not to do online OCSP |
| `signingCredential.ocsp.inaccessible` | informational | OCSP was attempted, no response |
| `timeStamp.untrusted` | informational | the TSA is not on the trust list |
| `claimSignature.mismatch` | failure | the claim signature failed to validate |
| `claimSignature.missing` | failure | the signature cannot be found |
| `claimSignature.outsideValidity` | failure | signed outside the credential's validity period (this is how "expired" shows up in the spec) |
| `signingCredential.untrusted` | failure | the credential is not on any trust list |
| `signingCredential.invalid` | failure | the credential is not valid for signing |
| `signingCredential.ocsp.revoked` | failure | revoked |
| `assertion.dataHash.mismatch` | failure | **content modified** since signing |
| `manifest.inaccessible` | failure | a remote manifest could not be reached |

`signingCredential.expired` is **not** in the 2.5 tables. It exists only as an SDK constant ([validation_results.rs L1219-1221](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L1219-L1221)).

**How c2pa 0.92.8 computes `validation_state`** ([validation_results.rs L421-488](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L421-L488)):
- **`Valid`** requires `claimSignature.validated` **and** `claimSignature.insideValidity` in success, and every failure must be "tolerated". Tolerated means `signingCredential.untrusted` or any `cawg.x509.*` / `cawg.identity.*` code ([L167-171](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L167-L171)). The same rule applies to ingredient deltas.
- **`Trusted`** requires `Valid`, plus `signingCredential.trusted`, plus **no** failures at all.
- Anything else is **`Invalid`**. That includes a hash mismatch, which means a modified asset ([reader test L1407-1409](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/reader.rs#L1407-L1409)), and the case where validation is disabled ([L41-45](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs#L41-L45)).

**Trust is off in practice by default.** `verify.verify_trust` defaults to `true` ([settings/mod.rs L760-774](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L760-L774)), but `trust.anchors` defaults to none ([L262-288](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L262-L288)). So a well-signed file without a configured trust list yields `signingCredential.untrusted` and therefore `Valid`. With a matching trust list it yields `Trusted` ([tests L470-498](https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs#L470-L498); [usage.md L410-411](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md#L410-L411)).

**Recommended mapping for the plugin** (a proposal; it rests on the code above). The `untrusted` row adds a fourth value to the GLOSSARY's **Signature state** (`not_verified` | `valid` | `invalid`); adopting it means a GLOSSARY change:

| c2patool result | Plugin `signature` |
|---|---|
| exit 0, `validation_state` = `Trusted` | `valid` |
| exit 0, `Valid` (failures limited to `signingCredential.untrusted` and CAWG codes) | `untrusted` (new; GLOSSARY change) |
| exit 0, `Invalid` | `invalid`. This triggers decision 1: C2PA does not win, status `review`. Keep the failure codes for display. |
| non-zero with `No claim found` | no C2PA manifest. **This is not "not AI"** (GLOSSARY ground rule). Fall through to the other detectors. |
| non-zero with any other error, a timeout, a missing binary, a remote-only manifest not fetched, or unparseable stdout | `not_verified`. Use the PHP fallback. |

- Key on `validation_state`, not on the presence of `validation_status`. The latter holds only errors and is omitted when there are none.
- Treat `Valid` as "intact but signer unknown". It is not proof of who the signer is.

## 6. Network access by default and how to stay offline

Defaults in c2pa 0.92.8 ([settings/mod.rs L760-774](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L760-L774); [context-settings.md L316-400](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/docs/context-settings.md#L316-L400)):

- **Remote manifests: ON.** `verify.remote_manifest_fetch: true`, and c2patool is built with the `fetch_remote_manifests` feature ([Cargo.toml L61-67](https://github.com/contentauth/c2patool/blob/v0.29.1/Cargo.toml#L61-L67)). The docs say: "When verifying an asset, remote manifests are automatically fetched" ([usage.md L243](https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md#L243)). When fetching is off, a remote-only asset errors out instead ([store_io.rs L1168-1176](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/store/store_io.rs#L1168-L1176)). The spec allows not retrieving, in which case the asset is treated as having no manifest ([spec 2.5 §14.5](https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#_locating_the_active_manifest)).
- **OCSP: OFF.** `verify.ocsp_fetch: false` and `ocsp_fetch_should_override: false`. The SDK uses stapled OCSP or certificate-status assertions instead ([settings/mod.rs L691-720](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L691-L720)). In the spec, online OCSP is a "may" ([§14.9.2](https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html#ocsp_online)).
- **Time stamps.** The `time_stamp_request_*` settings apply to signing (requesting a time stamp). For reading, the embedded token is validated. I found no TSA call on the read path (see Open questions).
- **CAWG identity (`did:web`).** `core.decode_identity_assertions: true` by default ([settings/mod.rs L455-461](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L455-L461)). The HTTP timeout setting lists "CAWG `did:web` resolution" among the SDK's HTTP requests ([L578-587](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L578-L587)). The CAWG identity assertion **does not respect `allowed_network_hosts`** ([L462-465](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L462-L465); [issue #1645](https://github.com/contentauth/c2pa-rs/issues/1645), still open).
- **Trust lists given as URLs** are fetched on every run (§2).
- **Default limits.** HTTP requests time out after 10 s each (`core.http_request_timeout_in_ms`). Remote manifests are capped at 10 MiB. Brotli-decompressed manifests are capped at 32 MB ([L555-587](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L555-L587), [L733-744](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L733-L744)).

**Offline settings file for the plugin** (built from the documented keys; tested with v0.29.1, see Open question 4):

```json
{
  "version": 1,
  "core": { "allowed_network_hosts": [], "decode_identity_assertions": false },
  "verify": { "remote_manifest_fetch": false, "ocsp_fetch": false, "ocsp_fetch_should_override": false }
}
```

- `allowed_network_hosts: []` means "all traffic is blocked" ([L485](https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs#L485)). `decode_identity_assertions: false` covers the CAWG gap that the allow-list misses.
- Pass trust anchors as a **local** PEM path.
- Run the binary with an explicit `--settings`, a cleaned environment (no `C2PATOOL_*`, no `RUST_LOG`), an argument array, and a process timeout.
- **Never** use `--info`, `--tree` or `--certs`. They build a default context and would still fetch remote manifests.

## Open questions

1. **Decision 1 scope.** Should `untrusted` (`Valid`) also block "C2PA wins"? Without a bundled trust list, every legitimately signed file is `untrusted`. Related: should the plugin ship and refresh the official C2PA trust list PEM? That would mean a network fetch outside the scan, at an admin's request.
2. **Hosting coverage.** There are no linux-arm64 or musl binaries, and shell exec is often disabled on shared hosting. We need to estimate how often the PHP fallback will be the real path.
3. **Stable machine-readable errors.** Exit codes are only zero or non-zero, and messages such as `No claim found` are not a documented contract. Pin a version and add a fixture test per message, or ask upstream for distinct exit codes.
4. **Network-free reading.** I did not confirm from source that reading a time-stamped manifest makes no TSA or AIA network call when `ocsp_fetch` is false. Also unconfirmed: whether `decode_identity_assertions: false` fully stops CAWG `did:web` resolution. Verify with a network-isolated run in CI before claiming "offline".
   **Answered for v0.29.1 (2026-12-17, manual run reported on PR #41).** With the settings above, the plugin's argv and a cleaned environment, files with a time stamp (`timeStamp.validated`), an OCSP response, CAWG X.509 and `did:web` identities and a remote manifest gave byte-identical reports with `--network none` and with a network, and a capture with a network saw no TCP or UDP packet. With c2patool's defaults the same capture saw the remote manifest fetch and the `did:web` resolution. Each key works alone: `allowed_network_hosts: []` blocked both the remote manifest and `did:web` in 0.92.8 (so the allow-list gap above did not show), `remote_manifest_fetch: false` makes a remote-only file exit 1 (`not_verified`), `decode_identity_assertions: false` stops `did:web`, and `ocsp_fetch: true` would reach OCSP responders. An unknown or misspelt key is ignored without an error; malformed JSON exits 1. The x86_64 Linux build needs glibc 2.38 or later: it runs on glibc 2.39 (Ubuntu 24.04) and fails on 2.36 (Debian bookworm) with `GLIBC_2.38` not found.
5. **`signingCredential.expired`.** It is not in spec 2.5. Is it ever emitted by 0.92.8, or does an expired certificate always show up as `claimSignature.outsideValidity`?
6. **Output size and time bounds** for hostile files. The JSON can be large (base64 thumbnails and assertions). Decide whether to cap stdout bytes and use `--crjson` or the default format.
7. **Licensing and distribution.** c2patool is MIT/Apache-2.0. Can the plugin bundle the binary, or should the admin provide the path? This affects WordPress.org plugin directory rules.
8. **Tampered embedded asset exits 0.** The source path (main.rs L1020-1035) says yes, but the only test uses `--external-manifest`. Confirm with a fixture: a JPEG whose embedded manifest no longer matches the pixels.
9. **Ingredient failures vs the active manifest.** Should a non-tolerated failure only in `ingredientDeltas` (active manifest clean) still count as `invalid` for decision 1, or should the plugin judge `validation_results.activeManifest` alone and treat ingredient failures as an ingredient signal?
   **Answered by ADR 0015** (judge `activeManifest` alone; a non-tolerated failure only in `ingredientDeltas` sets the ingredient failure flag). In the manual run on PR #41 with c2patool v0.29.1 (c2pa 0.92.8), `adobe-20220124-E-uri-CIE-sig-CA.jpg` gave `validation_state: Invalid` with `assertion.hashedURI.mismatch` in `ingredientDeltas` and a sound active manifest, so `untrusted` with the flag. `CIE-sig-CA.jpg` (c2pa-rs fixture, an ingredient with a bad signature) gives **no** ingredient failure: the broken ingredient signature is recorded in the ingredient assertion itself (its own validation results), not in `ingredientDeltas`, so the state is `untrusted` without the flag. This matches ADR 0015, which keys the flag on `ingredientDeltas` only.

## Sources (all accessed 2026-12-15)

- contentauth/c2patool v0.29.1 release: https://github.com/contentauth/c2patool/releases/tag/v0.29.1
- c2patool `src/main.rs` @ v0.29.1: https://github.com/contentauth/c2patool/blob/v0.29.1/src/main.rs
- c2patool `src/info.rs`, `src/tree.rs` @ v0.29.1: https://github.com/contentauth/c2patool/blob/v0.29.1/src/info.rs, https://github.com/contentauth/c2patool/blob/v0.29.1/src/tree.rs
- c2patool `docs/usage.md` @ v0.29.1: https://github.com/contentauth/c2patool/blob/v0.29.1/docs/usage.md
- c2patool README, CHANGELOG, Cargo.toml, Cargo.lock, support-tiers @ v0.29.1: https://github.com/contentauth/c2patool/blob/v0.29.1/README.md, https://github.com/contentauth/c2patool/blob/v0.29.1/CHANGELOG.md, https://github.com/contentauth/c2patool/blob/v0.29.1/Cargo.toml, https://github.com/contentauth/c2patool/blob/v0.29.1/docs/support-tiers.md
- c2patool `tests/integration.rs` @ v0.29.1: https://github.com/contentauth/c2patool/blob/v0.29.1/tests/integration.rs
- c2pa-rs commit removing c2patool: https://github.com/contentauth/c2pa-rs/commit/40d0218b53
- c2pa-rs legacy tag c2patool-v0.27.23: https://github.com/contentauth/c2pa-rs/releases/tag/c2patool-v0.27.23
- c2pa-rs @ c2pa-v0.92.8:
  - `sdk/src/reader.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/reader.rs
  - `sdk/src/validation_results.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_results.rs
  - `sdk/src/validation_status.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/validation_status.rs
  - `sdk/src/manifest.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/manifest.rs
  - `sdk/src/manifest_assertion.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/manifest_assertion.rs
  - `sdk/src/settings/mod.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/settings/mod.rs
  - `sdk/src/store/store_io.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/store/store_io.rs
  - `sdk/src/error.rs`: https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/sdk/src/error.rs
- c2pa-rs `docs/context-settings.md` @ c2pa-v0.92.8 (source of the opensource.contentauthenticity.org settings page): https://github.com/contentauth/c2pa-rs/blob/c2pa-v0.92.8/docs/context-settings.md
- c2pa-rs issue #1645 (CAWG ignores resolvers and settings): https://github.com/contentauth/c2pa-rs/issues/1645
- C2PA Technical Specification 2.5: https://spec.c2pa.org/specifications/specifications/2.5/specs/C2PA_Specification.html
- C2PA Technical Specification 2.3 (CDDL for validation results): https://spec.c2pa.org/specifications/specifications/2.3/specs/C2PA_Specification.html
- Rust std `Termination`: https://doc.rust-lang.org/std/process/trait.Termination.html
