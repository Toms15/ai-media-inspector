# AI Media Inspector

WordPress plugin that looks for AI-generation markers in image metadata (IPTC Digital Source Type, C2PA manifests, generation parameters, known generator names), stores the result, shows it in the Media Library and can display a label on the frontend.

> The absence of markers does not prove an image is not AI-generated: the plugin reports "No marker found", and only a person can declare an image not AI. The plugin supports disclosure; it does not guarantee compliance with the EU AI Act.

**Status:** in development. The specification is [issue #1](https://github.com/Toms15/ai-media-inspector/issues/1).

## Requirements

- WordPress 6.6+, single site or multisite
- PHP 8.2+

## Development

See [docs/development.md](docs/development.md).

## License

GPLv2 or later.
