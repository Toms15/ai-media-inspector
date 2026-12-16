# AI Media Inspector

WordPress plugin that looks for AI-generation markers in image metadata (IPTC Digital Source Type, C2PA manifests, generation parameters, known generator names), stores the result, shows it in the Media Library and can display a label on the frontend.

> The absence of markers does not prove an image is not AI-generated: the plugin reports "No marker found", and only a person can declare an image not AI. The plugin supports disclosure; it does not guarantee compliance with the EU AI Act.

**Status:** in development. The specification is [issue #1](https://github.com/Toms15/ai-media-inspector/issues/1).

## Requirements

- WordPress 6.6+, single site or multisite
- PHP 8.2+

## Limits

- **Remote storage**: an image whose file is not on the server (for example offloaded to S3) gets the status "error" with a message saying so. The plugin never downloads it.
- **WPML**: not integrated in 1.0. Each media duplicate is analysed on its own, and a manual choice does not carry over to the other duplicates.

## Development

See [docs/development.md](docs/development.md).

## License

GPLv2 or later.
