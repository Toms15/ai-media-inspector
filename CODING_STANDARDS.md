# Coding standards

Read by the **reviewer** of every PR. Mechanical rules live in PHPCS, PHPStan, Plugin Check and the test suites; this file holds the judgement calls those checks cannot make. Vocabulary follows `GLOSSARY.md`. Anything that breaks a rule is a **BLOCKER** unless noted otherwise.

## Test budget

The suite must stay fast. CI runs on pull requests only, skips documentation-only changes, and has two jobs: **Checks** (no Docker, about a minute) and **WordPress** (one wp-env start). The weekly **Compatibility** workflow covers the minimum WordPress and the newest PHP for the integration suite; pull requests never run the integration or Playwright suites on a second WordPress or PHP version. Only the unit suite runs more than once, because it takes seconds: on the minimum and the newest PHP in **Checks**, and on libxml 2.9 in **WordPress**, whose XML parser behaves differently on hostile input.

Put each test at the cheapest seam that can see the behaviour:

| Seam | Runs | For |
| --- | --- | --- |
| PHPUnit `unit` | `composer test:unit`, no WordPress, no Docker | Parsers, detectors, status derivation, value objects, CSV escaping: everything in `src/Domain` and `src/Detection` |
| PHPUnit `integration` | wp-env, single site and multisite | Hooks, post meta, REST permissions, upload flow, block rendering, WP-CLI command classes |
| Playwright | wp-env, Chromium | Only what needs a browser: our JavaScript, keyboard use, focus, `aria-live`. One test per user flow, not per variation |

- **No meta-tests.** Don't test the tooling, the workflows, the readme, the lockfile or the build with PHPUnit or Playwright. A broken build fails Plugin Check, and a broken workflow fails CI.
- **Variations go down, not up.** Edge cases (corrupt lengths, encodings, permissions per role) belong in `unit` or `integration`, never in a new browser test.
- **Fixtures are generated in code** (`tests/php/Fixtures`), a few hundred bytes each. The only binary images committed are the shared fixture corpus (`tests/corpus`, ADR 0014), written by `composer corpus` from those builders: a detector case belongs there, checked by the one `CorpusTest`, not in a new PHPUnit case. Any change to the detection rules changes the corpus and bumps its Rules version.
- **No sleeps or retries** to make a test pass. Playwright runs with `retries: 0`.
- A new CI job, matrix entry or Playwright spec file needs a reason in the PR description.

## Local hooks

`npm install` installs Lefthook (`lefthook.yml`). **pre-commit** runs PHPCS on the staged PHP files. **pre-push** runs `composer check` (PHPCS, PHPStan, unit suite) and never needs Docker. Run `npm run test:wp` yourself before asking for review when the change touches WordPress behaviour.

## PHP

- PHP 8.2+, `declare(strict_types=1);` in every PHP file, PSR-4 under `Imprinta\` in `src/` (one class per file, file named after the class).
- Every shipped PHP file starts with `defined( 'ABSPATH' ) || exit;`.
- `src/Domain` and `src/Detection` never call WordPress functions: they are tested by the unit suite, which does not load WordPress. Translatable labels and anything that needs WordPress live in the layers around them (`Admin`, `Rest`, `Frontend`, `Storage`).
- Value objects are immutable (`readonly`), and enums back every fixed vocabulary (statuses, manual choices, confidence).
- PHPStan level 8 stays clean; a `@phpstan-ignore` needs the identifier and a reason.
- `phpcs:ignore` only for a single named sniff, with a `--` reason.

## Reading image files

Image metadata is hostile input.

- Read by offset and length through the bounded reader; never `file_get_contents()` on the whole image when the container can be walked.
- Check every length and offset against the bytes actually available before using it. A false length ends the parse with `error`, never with a warning or an exception that reaches WordPress.
- Cap total metadata read, decompressed size (`zTXt`, compressed `iTXt`) and XML size; the caps are constants.
- XML: no external entities, no DTD, no network (`LIBXML_NONET`, no `LIBXML_NOENT`).
- Never store a prompt or other free text from the file. Record only that it is present. Truncate every stored value to its documented maximum.

Before proposing or accepting a limit against hostile input, answer all four in the PR or the review:

1. **Can it be bypassed** by splitting the content over several attributes, blocks or elements?
2. **Does it refuse real files?** Cite the size the field has in real formats. Example: Google's `GImage:Data` holds a whole base64 image in one attribute, so 256 KiB is too low for it.
3. **What does it cost?** Measure time and memory of the worst input still accepted; for XML, on libxml 2.9 and on a recent version. By hand, never as a timing test.
4. **Is it pinned?** A test must fail if the limit moves by one, up or down: a corpus case for a detection limit, otherwise the cheapest seam. If that needs a large file, say so in the PR.

## Status semantics

- Nothing automatic ever says "not AI". `no_marker` is "No marker found", and the UI invites a manual declaration.
- A known generator name alone gives `review`, never `generated`.
- C2PA presence alone changes no status; the signature is "not verified" unless `c2patool` validated it.
- The manual choice always wins and no scan overwrites it.
- Never claim AI Act compliance in UI, docs or readme.

## Prefixes

| What | Prefix | Example |
| --- | --- | --- |
| Namespace | `Imprinta` | `Imprinta\Detection\PhpDetector` |
| Global functions | `imprinta_` | `imprinta_get_status()` |
| Constants outside the namespace | `IMPRINTA_` | `IMPRINTA_C2PATOOL_PATH` |
| Options, post meta | `imprinta_` / `_imprinta_` | `imprinta_settings`, `_imprinta_status` |
| Hooks the plugin fires | `imprinta_` | `imprinta_known_generators` |
| Script/style handles, REST namespace | `imprinta` | `imprinta-admin`, `imprinta/v1` |
| CSS classes, HTML ids | `imprinta-` | `imprinta-label` |

## Security

- **Escape late**, with the function matching the context, translated strings included.
- **Sanitize early**: request data through `wp_unslash()` and a sanitizer; allow-lists for enums.
- **Nonces and capabilities on the server** for every state-changing request: `upload_files` plus `edit_post` on the attachment for single-media actions, `manage_options` for the scan and the settings.
- Shell: only `proc_open()` with an argument array, a timeout, and the binary from a constant. Never a concatenated command string.
- Raw SQL only through `$wpdb->prepare()`.

## JavaScript and accessibility

- Vanilla JS, ES modules with named exports, registered as script modules, admin only. No jQuery in our code.
- WCAG 2.1 AA: keyboard operable, visible focus, `aria-live` for progress and results, status never conveyed by colour alone.

## Internationalization

All user-facing strings go through the `imprinta-ai-image-provenance` text domain, in English in the source; the Italian translation lives in `languages/`.

## Clean room

Code, comments and assets are original. Flag anything that looks lifted from another metadata parser or C2PA library.
