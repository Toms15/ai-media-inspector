# Standalone tool: the detector is ported to TypeScript, and a shared fixture corpus keeps the two in step

Status: accepted (grilling of 2026-12-16; the tool is built after the plugin's 1.0)

After the 1.0 the same detection logic is to be offered outside WordPress: an npm-installed CLI and a static web page, both running the analysis on the user's machine. PHP runs in neither a browser nor Node, and JavaScript cannot run inside WordPress without an outside service, so the PHP detector is **ported to TypeScript** for the tool and stays in PHP for the plugin. The port is our own code translated, never code from other metadata or C2PA libraries (clean room rule).

Two implementations of one rule set will drift unless something binds them. The binding is a **fixture corpus**: image files, each with its expected Detection result as JSON (Detected status, Signals, C2PA presence, Signature state, error kind). Both detectors must pass the whole corpus; a change to the detection rules lands as a change to the corpus first, then in both implementations. The corpus can be started from the plugin's existing PHP fixtures before the tool exists.

## Considered options

- **One core in Rust or Go compiled to WebAssembly**, used by the browser and called by the plugin as a binary: a single implementation, but a rewrite of a finished plugin and a toolchain far from the owner's experience.
- **The tool calls a hosted PHP API**: a single implementation, but a server to run and pay for, every image uploaded to it, and no offline use.
