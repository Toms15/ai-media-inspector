# Development

How to set up and test AI Media Inspector. For what the plugin does, see the [README](../README.md); domain terms are defined in [`GLOSSARY.md`](../GLOSSARY.md), test rules in [`CODING_STANDARDS.md`](../CODING_STANDARDS.md#test-budget).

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
| `npm run plugin-check` | wp-env | Builds `build/ai-media-inspector` and runs Plugin Check on it |
| `npm run test:integration` | wp-env | PHPUnit `integration` on a single site |
| `npm run test:multisite` | wp-env | The same on a network |
| `npm run test:e2e` | wp-env | Playwright smoke tests |
| `npm run test:wp` | wp-env | Plugin Check, both integration runs, Playwright |
| `npm test` | wp-env | Everything |

Plugin Check fails on any error or warning, except the `PrefixAllGlobals` codes: it expects a prefix derived from the slug, while the plugin uses `aimi` (set by the spec), which PHPCS already enforces (`bin/plugin-check.mjs`).

wp-env runs a single WordPress environment. The integration suite shares its database with its own table prefix (`tests/php/wp-tests-config.php`), so it never touches the site the browser tests use, and only one environment starts.

Port 8890 avoids clashing with other wp-env projects on 8888. Set `WP_ENV_PORT` to use another one, and `WP_ENV_PHP_VERSION` / `WP_ENV_CORE` to try another PHP or WordPress.

## Git hooks

- **pre-commit**: PHPCS on the staged PHP files.
- **pre-push**: `composer check`. No Docker.

Skip them once with `LEFTHOOK=0` or `--no-verify`. Personal overrides go in the git-ignored `lefthook-local.yml`.

## CI

| Workflow | When | Jobs |
| --- | --- | --- |
| `ci.yml` | Pull requests, except documentation-only changes | **Checks** (PHP 8.2: `composer check`; PHP 8.5: unit suite), then **WordPress** (one wp-env start: Plugin Check, integration single site and multisite, Playwright) |
| `compat.yml` | Weekly and on demand | Integration suite on the minimum WordPress (PHP 8.2) and on the latest WordPress with PHP 8.5 |

`ci.yml` skips documentation-only changes with `paths-ignore`. If its jobs ever become required status checks on `main`, replace that with a path filter inside the jobs, or such pull requests will wait for checks that never start.

Plugin Check floats on purpose (`plugin-check.latest-stable.zip` in `.wp-env.json`): WordPress.org reviews with the latest release, so a new check that fails should show up here first.

## Build

| Command | What it does |
| --- | --- |
| `npm run build` | Copies the distributable plugin to `build/ai-media-inspector`: git-tracked files minus `.distignore` |
| `npm run zip` | The same, plus `build/ai-media-inspector.zip` |

The distributed plugin has no `vendor/`: `src/autoload.php` loads the classes. On Bedrock, `composer require` uses Composer's autoloader instead.
