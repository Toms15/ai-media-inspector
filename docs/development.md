# Development

How to set up, test and release Imprinta – AI Image Provenance. For what the plugin does, see the [README](../README.md); domain terms are defined in [`GLOSSARY.md`](../GLOSSARY.md), test rules in [`CODING_STANDARDS.md`](../CODING_STANDARDS.md#test-budget).

## Requirements

- PHP 8.2+ and Composer
- Node.js 22 and npm
- Docker (only for the WordPress checks)

## Setup

```sh
composer install
npm install            # also installs the Git hooks (Lefthook)
npx playwright install chromium
```

## Checks

| Command | Needs | What it runs |
| --- | --- | --- |
| `composer check` | PHP only | PHPCS (WordPress Coding Standards adapted to PSR-4), PHPStan (level 8), PHPUnit `unit` |
| `composer lint:fix` | PHP only | Fixes what PHPCS can |
| `npm run env:start` / `env:stop` | Docker | Starts/stops WordPress at <http://localhost:8890> (`admin` / `password`) |
| `npm run plugin-check` | wp-env | Builds `build/imprinta-ai-image-provenance` and runs Plugin Check on it |
| `npm run test:unit:wp-env` | wp-env | PHPUnit `unit`, corpus included, in the `wordpress` container, which has libxml 2.9 (`cli` has a newer one) |
| `npm run test:integration` | wp-env | PHPUnit `integration` on a single site |
| `npm run test:multisite` | wp-env | The same on a network |
| `npm run test:e2e` | wp-env | Playwright smoke tests |
| `npm run test:wp` | wp-env | Plugin Check, both integration runs, Playwright |
| `npm test` | wp-env | `composer check` and `npm run test:wp`; not `test:unit:wp-env` |

Plugin Check fails on any error or warning, except the `PrefixAllGlobals` codes: it expects a prefix derived from the slug, while the plugin uses `imprinta` (set by the spec), which PHPCS already enforces (`bin/plugin-check.mjs`).

wp-env runs a single WordPress environment. The integration suite shares its database with its own table prefix (`tests/php/wp-tests-config.php`), so it never touches the site the browser tests use, and only one environment starts.

Port 8890 avoids clashing with other wp-env projects on 8888. Set `WP_ENV_PORT` to use another one, and `WP_ENV_PHP_VERSION` / `WP_ENV_CORE` to try another PHP or WordPress.

## Git hooks

- **pre-commit**: PHPCS on the staged PHP files.
- **pre-push**: `composer check`. No Docker.

Skip them once with `LEFTHOOK=0` or `--no-verify`. Personal overrides go in the git-ignored `lefthook-local.yml`.

## CI

| Workflow | When | Jobs |
| --- | --- | --- |
| `ci.yml` | Pull requests, except documentation-only changes | **Checks** (PHP 8.2: `composer check`; PHP 8.5: unit suite), then **WordPress** (one wp-env start: unit suite on libxml 2.9, after a check that the container still has it, Plugin Check, integration single site and multisite, Playwright) |
| `compat.yml` | Weekly and on demand | Integration suite on the minimum WordPress (PHP 8.2) and on the latest WordPress with PHP 8.5 |
| `deploy.yml` | Version tags, and by hand as a dry run | Publishes the release to WordPress.org (see [Releasing to WordPress.org](#releasing-to-wordpressorg)) |

`ci.yml` skips documentation-only changes with `paths-ignore`. If its jobs ever become required status checks on `main`, replace that with a path filter inside the jobs, or such pull requests will wait for checks that never start.

Plugin Check floats on purpose (`plugin-check.latest-stable.zip` in `.wp-env.json`): WordPress.org reviews with the latest release, so a new check that fails should show up here first.

## Build

| Command | What it does |
| --- | --- |
| `npm run build` | Copies the distributable plugin to `build/imprinta-ai-image-provenance`: git-tracked files minus `.distignore` |
| `npm run zip` | The same, plus `build/imprinta-ai-image-provenance.zip` |

The distributed plugin has no `vendor/`: `src/autoload.php` loads the classes. On Bedrock, `composer require` uses Composer's autoloader instead.

`.wordpress-org/` holds the files for the plugin's WordPress.org page (banners, icons, `screenshot-<n>.png`); it is left out of the plugin. It may be missing (git keeps no empty folders): then the deploy leaves the plugin's WordPress.org `assets/` as it is, so banners or icons uploaded there by hand survive. Once the folder exists, it is mirrored to `assets/` (a `.gitkeep` left out). Careful: a committed `.wordpress-org/` that holds only `.gitkeep` counts as existing, with nothing to mirror, so the next release empties `assets/` on WordPress.org, deleting the banners and icons uploaded there by hand. Commit the folder only together with its images.

## WordPress.org assets

The icon, banners and screenshots in `.wordpress-org/` are made by two scripts in `bin/wporg-assets/`, run by hand and committed with their output. Neither runs in CI.

| Command | Needs | What it does |
| --- | --- | --- |
| `npm run wporg-assets` | Playwright's Chromium, ImageMagick (`magick`) | Renders `icon.svg` and `banner.svg` of `bin/wporg-assets/` to `icon.svg`, `icon-256x256.png`, `icon-128x128.png`, `banner-1544x500.png` and `banner-772x250.png` |
| `npm run screenshots` | wp-env | Takes `screenshot-1.png` … `screenshot-7.png`, in the order of the readme's `== Screenshots ==` |

- The banner's `<text>` elements are drawn with the stroke lettering of `lettering.mjs`, not with a font, so a re-render gives the same PNGs anywhere; a character it lacks stops the render. The banners are reduced to 256 colours; the icons keep full alpha.
- WordPress.org writes the plugin name over the banner's bottom-left corner: keep it empty. Every image shows an inspection, never a verdict: no check marks, shields, "verified", robots or C2PA/Content Credentials logo, and nothing that reads as "no marker means not AI" or as AI Act compliance.
- `npm run screenshots` runs on this checkout's wp-env only: its URL comes from WP-CLI (`siteurl`), so `WP_BASE_URL` is ignored. It **deletes the wp-env site's Media Library and posts**, which are not put back. While it runs, the admin is in English, the site is called "Example Site" without avatars, the Label is on for Image blocks and the theme is Twenty Twenty-Five; the language (site and admin), title, avatars, the plugin's settings and the theme are restored at the end, also when it fails. The images are drawn on a canvas (landscapes and patterns, no people) and carry the metadata of a case of the fixture corpus (`tests/corpus`), with the corpus's "Test Tool" renamed to the made-up "Fernquill" in the uploaded copies only. The browser reaches only the local site. When a screenshot changes, update its caption in `readme.txt` and `README.md`.

## Releasing to WordPress.org

`.github/workflows/deploy.yml` publishes a release to the plugin's SVN repository (`https://plugins.svn.wordpress.org/imprinta-ai-image-provenance`) when a version tag is pushed: the zip built by `npm run zip` goes to `trunk/` and `tags/<version>/`, and `.wordpress-org/`, when it exists, goes to `assets/` (a mirror: a file removed here is removed there; without the folder `assets/` is not touched). Nothing else triggers a deploy; the workflow has no `pull_request` trigger.

### The wizard

`bin/wporg-wizard.sh` walks the owner through the steps only they can take, in two phases, because the review takes weeks. Run it from a clean, up-to-date `main`; the branch to submit or release is an argument, `release/1.0` by default, and can be `main` or any `release/*` branch:

```sh
bash bin/wporg-wizard.sh submit [branch]    # build the branch's zip, log in, submit it for review
bash bin/wporg-wizard.sh release [branch]   # after approval: everything below, up to the plugin page
```

The wizard never switches your checkout: it reads the branch as it is on origin (a local copy of it must match) and builds it in a temporary `git worktree`, removed when the wizard exits, failures included. Both phases check the branch's version with `bin/release-check.mjs` and its CI (below).

`submit` builds the zip into `build/`, guides the login as the readme's `Contributors` account and the upload. Fixes the reviewer asks for go on the release branch through a pull request, then back to `main`; re-run `submit` from `main` to rebuild the zip. `release` checks the SVN repository exists and `tags/<version>` is free, creates [the `wordpress-org` environment](#the-wordpress-org-environment) with its tag rule if missing, sets `SVN_USERNAME` and `SVN_PASSWORD` as its secrets (the password typed hidden), offers the rulesets of **Who can release** and a dry run, then pushes the bare version tag and follows the deploy. It asks before every step that changes GitHub or WordPress.org, writes nothing to `.env` and prints no secret. Re-run it after a failed deploy: it finds the tag already pushed and offers to replace the secrets and re-run that deploy instead.

CI runs on pull requests only, so the wizard looks for the pull request merged as the branch's last commit and requires its CI run to have passed. A pull request without a run is accepted only if it changed nothing but files `ci.yml` ignores (`**.md`, `docs/**`, `LICENSE`); the wizard then checks the commit before it the same way, so a red code change can't hide behind documentation.

The rulesets are recognised by what they do (target, refs, rules), not by name: an existing ruleset that covers the same refs with at least the same rules counts.

The wizard has no tests in CI (see "No meta-tests" in `CODING_STANDARDS.md`).

### The `wordpress-org` environment

The deploy needs the credentials of the WordPress.org account with commit access to the plugin, as two secrets of a GitHub Environment named `wordpress-org` that only version tags can deploy to. To set it up (Settings > Environments > New environment):

1. Name it `wordpress-org`.
2. Under **Deployment branches and tags**, choose **Selected branches and tags** and add one rule of type **Tag** with the pattern `*.*.*`, the shape of a release tag (no branch rules).
3. Under **Environment secrets**, add:

   | Secret | Value |
   | --- | --- |
   | `SVN_USERNAME` | The WordPress.org username |
   | `SVN_PASSWORD` | Its SVN password (WordPress.org profile > Account & Security > SVN credentials) |

Don't store them as repository secrets as well: those would be readable by a workflow on any branch.

A tag push runs in that environment; a dry run doesn't. Only the commit step receives the secrets, and only on a tag push; `bin/wporg-svn.sh` passes the password to `svn` on stdin, doesn't cache it, and prints neither.

**Who can release.** The real boundary is who can push a `*.*.*` tag and who can push to `main` or `release/*`: a tag runs the `deploy.yml` and `bin/require-release-branch.sh` of the commit it points to, so someone who can push a tag and a branch could bring their own versions of both. The tag rule of the environment and the branch check don't stop that. Close it on GitHub:

- a tag ruleset (Settings > Rules > Rulesets, target tags `*.*.*`) that lets only the maintainers create, update or delete release tags;
- a branch ruleset on `main` (the default branch) and `release/*`: changes only through pull requests, no force pushes, no deletion. CI is not a required check, because `ci.yml` skips documentation-only pull requests, which would then wait forever; the wizard checks CI before tagging instead;
- optionally, **Required reviewers** on the `wordpress-org` environment, so every deploy waits for a maintainer's approval before it gets the secrets.

### To release

1. Bump the version in `imprinta-ai-image-provenance.php` (the `Version` header and the `VERSION` constant) and the `Stable tag` in `readme.txt`, and add the version to the readme's Changelog and Upgrade Notice.
2. Merge that to `main`, or to a `release/*` branch for fixes to a release already out (`release/1.0`, say), and wait for CI to pass.
3. Tag that commit with the bare version (no `v`) and push the tag:

   ```sh
   git tag 1.0.1
   git push origin 1.0.1
   ```

   Push one release tag at a time and let its run finish: GitHub keeps only one run waiting behind a running deploy, so a third tag pushed meanwhile cancels the waiting one. Re-run any deploy that shows as cancelled. Dry runs queue separately and never displace a release.

The workflow first checks that the tagged commit is on `main` or on a `release/*` branch (`bin/require-release-branch.sh`), then checks the tag against the plugin's `Version` header, `VERSION` constant and readme `Stable tag`, inside the built zip, and fails naming each one that differs. It also fails if `tags/<version>/` already exists on WordPress.org, so a pushed tag never overwrites a release. All of this happens before anything is committed to SVN. To check a version locally:

```sh
node bin/release-check.mjs 1.0.1
```

**Dry run.** Running the workflow by hand (Actions > Deploy to WordPress.org > Run workflow, optionally with a version; it defaults to the plugin's `Version` header) does everything but the commit: builds the zip, checks the version, checks out the SVN repository, stages trunk, the tag and assets, and prints the changes a commit would send and the files of `tags/<version>/` and `assets/`. It never gets the SVN secrets. Until WordPress.org has approved the plugin and created its repository, it prepares against an empty local repository instead (with a warning). The same steps run locally (they need Subversion: `brew install subversion`), against the real repository or a local one:

```sh
npm run zip
svnadmin create /tmp/wporg-repo
svn mkdir --quiet -m 'Empty plugin repository' file:///tmp/wporg-repo/trunk file:///tmp/wporg-repo/tags file:///tmp/wporg-repo/assets
bash bin/wporg-svn.sh prepare build/imprinta-ai-image-provenance.zip file:///tmp/wporg-repo 1.0.1 /tmp/wporg-svn
```

The workflow and these scripts have no tests in CI (see "No meta-tests" in `CODING_STANDARDS.md`): the dry run is how to check them.
