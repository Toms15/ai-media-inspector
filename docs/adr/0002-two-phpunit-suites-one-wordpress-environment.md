# Two PHPUnit suites and one WordPress environment

Sortline's CI ran its whole suite, Playwright included, twice per pull request (latest and minimum WordPress) in one serial job, and part of its browser suite tested tooling rather than the plugin. It took 6–8 minutes per push.

Here most of the logic (file parsing, status derivation) is pure PHP, so it lives in a `unit` suite that loads no WordPress and needs no Docker; it runs in the pre-push hook and in a one-minute CI job. Only WordPress behaviour goes to the `integration` suite, which runs in wp-env's single environment with its own table prefix, so one environment start serves Plugin Check, PHPUnit and Playwright. The minimum WordPress and the newest PHP run weekly, not per pull request. To keep this split, `src/Domain` and `src/Detection` must not call WordPress.
