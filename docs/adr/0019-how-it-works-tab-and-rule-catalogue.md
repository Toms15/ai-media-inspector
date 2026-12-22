# A "How it works" tab, open to everyone who uploads media, explains the rules from one Rule catalogue

Status: accepted (grilling of 2026-12-21), for 1.1.0; implemented in #88.

With 1.1 the plugin reads many traces (IPTC, C2PA, EXIF and PNG generation parameters, the AIGC label, IPTC AI fields, known generators, AI mentions), and the people who see a status in the Media Library had no place in WordPress to learn why. The README explains it, but they do not read it.

**Open to everyone who uploads, with each tab guarded on its own.** Media > AI analysis is registered with `upload_files`. A person with `manage_options` sees Scan, Settings and How it works, Scan first; a person with only `upload_files` sees only How it works, which is their default. Scan and Settings each check `manage_options` again: a direct `?tab=scan` or `?tab=settings` shows How it works to anyone else, and the scan's REST routes keep their own check. Opening the page must never widen access to scanning or settings. The single-image panel links to the tab; there is no contextual Help, so the explanation lives in one place.

**Rules, not data.** The tab is documentation: a card per Signal kind (the kind, where it is read, what it leads to, what is stored), the precedence ladder, the four Provenance combinations (ADR 0017), and what the plugin cannot tell. It shows no counts or images from the site: those belong to the Scan tab. It never shows a prompt or a real value as an example.

**One Rule catalogue.** The tab's content comes from a catalogue in the code with an exhaustive `match` over `SignalKind`, so a Signal kind without a description fails PHPStan and the tests. A detection ticket that adds or changes a kind updates its entry in the same PR. A hand-written page was rejected: it would drift from the Detector with nothing to notice.

**Wording that must not overclaim.** The "What it cannot tell" section says the plugin reads metadata only (no pixels, no invisible watermarks such as SynthID, no network), that `no_marker` never means not AI, that only a Manual choice can say `not_ai`, and that the plugin supports AI Act disclosure without guaranteeing compliance.

Left out: the standalone tool (ADR 0014). The Italian translation and the WordPress.org screenshot of the tab came with the 1.1.0 delivery (#59).
