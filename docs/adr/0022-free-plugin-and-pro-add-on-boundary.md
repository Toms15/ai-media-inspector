# The Free plugin detects, decides and shows on one site; the Pro add-on manages, proves and integrates

Status: proposed (owner's decisions of 2027-01-02), before any Pro code exists.

A paid Pro add-on is planned for web agencies that look after many client sites. WordPress.org forbids locked or trial features in a hosted plugin (Guideline 5), and moving a feature out of a free plugin costs users and reviews. So the line between the two is drawn once: the Free plugin stays complete for one site and one person, able to detect Markers, record a Manual choice, write a Marker and show the Label. The Pro add-on adds what an agency needs to run that across many sites and people and to show what was done: history and evidence, review workflow, reports for clients, multi-site operation, integrations. **No feature of the Free plugin ever moves to the Pro add-on.** The Pro add-on is a separate plugin that extends the Free one through its public hooks and API, and works only while the Free plugin is installed and active; the Free plugin carries no Pro code and no locked or greyed-out control, only a plain description and link.

## Consequences

- For now the Pro add-on does not use the network for its features either. Licence checks and updates are decided later, with the licensing question (see `docs/research/freemium-licensing-wordpress-org.md`), and will need their own decision against the "no network" promise.
- The Pro add-on lives in its own private repository, not in this public one. Its code, tests, specs and tickets stay there, so the WordPress.org zip and this repository's CI can never pick up paid code. Public hooks and API the Pro add-on needs are added here, as ordinary changes to the Free plugin, and this ADR and `GLOSSARY.md` stay here as the description of the boundary.
- Work that needs human judgement or a specific theme (setup, first library review, theme integration, training) is sold as a service, not built into the Pro add-on.
