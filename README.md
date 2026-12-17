# AI Media Inspector

WordPress plugin that looks for AI-generation markers in image metadata (IPTC Digital Source Type, C2PA manifests, generation parameters, known generator names), stores the result, shows it in the Media Library and can display a label on the frontend.

> The absence of markers does not prove an image is not AI-generated: the plugin reports "No marker found", and only a person can declare an image not AI. The plugin supports disclosure; it does not guarantee compliance with the EU AI Act.

**Status:** in development. The specification is [issue #1](https://github.com/Toms15/ai-media-inspector/issues/1).

## Requirements

- WordPress 6.6+, single site or multisite
- PHP 8.2+

## Optional signature verifier (c2patool)

The plugin always reads C2PA manifests in PHP, but it does not check their signatures: without a verifier every signature is "Not verified". To check them, install the official [`c2patool`](https://github.com/contentauth/c2patool) binary on the server (tested with **v0.29.1**; any version is accepted and recorded with each analysis) and point a constant at it in `wp-config.php`:

```php
define( 'AIMI_C2PATOOL_PATH', '/usr/local/bin/c2patool' );
```

The verifier is used only when the constant names an executable file by an absolute path and PHP can start processes (`proc_open`). It is run with separate arguments, a cleaned environment and the plugin's own settings file (`config/c2patool/settings.json`), which turns off network hosts, remote manifest fetching, OCSP fetching and identity decoding: the verifier is **configured not to use the network**. With v0.29.1 this was checked in a container with no network: files with a time stamp, an OCSP response, CAWG identities (X.509 and `did:web`) and a remote manifest gave the same results as with a network, and a capture with a network showed no connection. Other versions are not checked: a renamed setting would be ignored without an error. The official Linux build runs only on x86_64 and needs glibc 2.38 or later (tested on glibc 2.39, Ubuntu 24.04; on glibc 2.36 it fails with `GLIBC_2.38` not found); where it cannot start, the signature stays "Not verified". Each check has a 10 s time limit and an 8 MiB output cap; on any failure the signature stays "Not verified" and the rest of the analysis is unchanged.

The signature is judged on the file's own (active) manifest: "Valid", "Valid, issuer not verified" (no trust list is configured, so this is the usual result) or "Invalid". An invalid signature stops the C2PA signals from deciding the status. A failure only in an ingredient's manifest is shown as an ingredient failure, and signals from ingredients then give "Needs review" at most.

**WP-Cron.** The upload is never slowed down: the PHP analysis runs during the upload, and the signature check runs right after it in a single WP-Cron event. WP-Cron runs on page loads, and not at all with `DISABLE_WP_CRON` unless a system cron calls `wp-cron.php`. A check that WP-Cron never ran, or that died while running, is picked up by the next library scan ("Never analysed and stale"), which runs the check inline, as does "Analyse again". A check that ran and failed (the binary exited with an error, timed out or printed an unusable report) is not retried by the scan: its signature stays "Not verified" until the image is analysed again ("Analyse again", or a scan of all images). A check skipped because the file changed after the upload is redone with the new analysis, since the scan analyses changed files again. After configuring the constant on a site with existing images, run a scan of all images to check their signatures.

## Limits

- **Remote storage**: an image whose file is not on the server (for example offloaded to S3) gets the status "error" with a message saying so. The plugin never downloads it.
- **WPML**: not integrated in 1.0. Each media duplicate is analysed on its own, and a manual choice does not carry over to the other duplicates.

## Development

See [docs/development.md](docs/development.md).

## License

GPLv2 or later.
