# CLAUDE.md

## Agent skills

### Issue tracker

Issues live in GitHub Issues for `Toms15/imprinta-ai-image-provenance` (via the `gh` CLI). See `docs/agents/issue-tracker.md`.

### Triage labels

Default canonical labels: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: one `GLOSSARY.md` and `docs/adr/` at the repo root. See `docs/agents/domain.md`.

## Ground rules for every agent

- **Clean room:** write original code only; never copy code from other plugins or libraries with similar features (metadata parsers, C2PA readers).
- **Never claim compliance:** the plugin supports AI Act disclosure, it does not guarantee it. "No marker found" never means "not AI": only a person can declare an image not AI (see `GLOSSARY.md`).
- **Untrusted input:** image metadata is hostile input: bounded reads, checked lengths and offsets, capped decompression, no external entities, no network.
- **Secrets:** keep any credentials in a git-ignored `.env`; read it only programmatically, and keep its values out of output, logs and commits.
- **Tickets:** implementers and reviewers finish per `docs/agents/definition-of-done.md`; reviewers also apply `CODING_STANDARDS.md`.
- **Tests stay light:** follow "Test budget" in `CODING_STANDARDS.md`; CI must not grow into a slow, serial, duplicated run.

## Workflow

### Commits

Conventional commits, concise (`feat(detector): read XMP from JPEG APP1`). Do not add `Co-Authored-By` trailers (or any AI attribution) to commit messages.

### Agent orchestration

Main session only: you are the orchestrator; follow `docs/agents/orchestration.md`.
