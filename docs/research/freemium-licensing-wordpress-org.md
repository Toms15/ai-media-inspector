# Freemium with a paid Pro add-on: WordPress.org rules, licensing services, EU duties

Research for Imprinta – AI Image Provenance (`imprinta-ai-image-provenance`). The question: can the free plugin stay on WordPress.org while a paid "Pro" add-on is sold off-site with license keys in tiers (free, 1 site, N sites, unlimited) and per-site activation tracking? What would that change in the plugin's "no network" promise?

- **Baseline:** the Detailed Plugin Guidelines as served on the access date ("Last modified: March 11, 2026"), the Plugin Check plugin at `trunk` commit [`84f497c`](https://github.com/WordPress/plugin-check/tree/84f497c6411967a2a56a7a8926c8455d97f8a2d4) (latest release 2.2.0, 2026-11-06), the wordpress.org meta mirror at [`594d544`](https://github.com/WordPress/wordpress.org/tree/594d544332e134db39ad058c039a92275fe860fb), and WordPress core at tag [`7.2.0`](https://github.com/WordPress/wordpress-develop/tree/7.2.0).
- **Access date:** all sources were read on 2026-12-30.
- **Kind of source:** official guideline text, WordPress.org source code, posts by the plugin review team on make.wordpress.org/plugins (first-party), vendor pricing and documentation pages, and EU and Italian tax authority pages. Vendor pages are first-party for what the vendor offers. They are only the vendor's own claim about WordPress.org compliance or GDPR roles. Nothing here is legal or tax advice. Each point a lawyer or *commercialista* must confirm is listed under Open questions.

> ## Impact on decisions
>
> 1. **The free plugin can stay network-free, and that is also the safest compliance position.** WordPress.org recommends exactly this model: "add-on plugins, hosted outside of WordPress.org, in order to exclude the premium code" ([G5](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)). If the license field, key checks, updater and any telemetry all live in the **Pro add-on**, then nothing changes in readme.txt ("The plugin sends nothing to any external service"), in the README "No network" bullet or in the How it works tab. Those sentences then need to say "this plugin" and must not be read as covering Pro. See §1.2 and §4.
> 2. **Upsells are allowed, within limits.** They may appear on the plugin's own settings screen or as a link in its Plugins-list row ([review checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)). They must be "limited in scope and used sparingly", and any site-wide notice must be dismissible ([G11](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)). Not allowed: locked or greyed-out features inside the free plugin ([G5](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)) and wording that implies users "must pay to unlock included features" ([G9](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)).
> 3. **The free plugin must never ship an updater.** It must update only from WordPress.org ([common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/#update-checker)). Plugin Check, which this repo already runs in CI, raises an **error** on updater libraries and on the `site_transient_update_plugins` string. It raises a **warning** on the `pre_set_site_transient_update_*` and `auto_update_plugin` hooks ([`Plugin_Updater_Check.php`](https://github.com/WordPress/plugin-check/blob/84f497c6411967a2a56a7a8926c8455d97f8a2d4/includes/Checker/Checks/Plugin_Repo/Plugin_Updater_Check.php)). A 2017 review-team post still allows a hosted plugin to carry "in-situ code for updates that is used by their add-on plugins" ([make/plugins 2017](https://make.wordpress.org/plugins/2017/03/16/clarification-of-guideline-8-executable-code-and-installs/)), but today's automated check flags that same code. Put the updater in Pro. The Pro add-on is not hosted on WordPress.org, so it may update itself from the vendor's server.
> 4. **Telemetry from the free plugin means opt-in, off by default, and disclosed in the readme.** "Plugins may not contact external servers without *explicit* and authorized consent" ([G7](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)). "Collection of user data must be 'opt-in' only and have the relevant option set to disabled by default" ([checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)). The readme must say what is sent, when and to whom, with links to the terms and privacy policy ([common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/)). This would break the current "no network" promise, so it needs a new ADR. A "free tier key" that tells the owner which sites run the *free* plugin is this same telemetry under another name.
> 5. **WordPress.org will not tell the owner which sites run the free plugin.** It publishes a rounded active-install count ("Fewer than 10", then floored to 10, 100, 1,000 …), daily downloads and version shares ([`class-template.php`](https://github.com/WordPress/wordpress.org/blob/594d544332e134db39ad058c039a92275fe860fb/wordpress.org/public_html/wp-content/plugins/plugin-directory/class-template.php)). The team says "we don't store that raw data for more than 2 days" ([make/plugins 2021](https://make.wordpress.org/plugins/2021/08/27/inaccurate-stats-have-been-corrected/)). The owner learns which sites run **Pro** only from Pro activations.
> 6. **Lemon Squeezy is no longer an option.** It "closed new store sign-ups" on 2026-11-16 and "will stop processing payments on March 31, 2027" ([Lemon Squeezy blog](https://www.lemonsqueezy.com/blog/saying-goodbye-to-lemon-squeezy)). Its successor, Stripe Managed Payments, is available to Italian businesses but has **no license keys** ([comparison](https://docs.lemonsqueezy.com/migration/comparison)).
> 7. **Who handles EU VAT decides the shortlist.** **Freemius** is the only option checked that combines merchant of record (MoR), license keys with per-site activations, staging detection and a WordPress updater. It costs 3.8% + $0.50, plus 2.3% for WordPress products, plus gateway fees ([Freemius pricing doc](https://freemius.com/help/documentation/getting-started/our-pricing/)). **EDD + Software Licensing** and **WooCommerce + Kestrel API Manager** give a self-hosted license server with good activation management, but are not an MoR: the owner then collects and remits VAT through the Union OSS once EU cross-border B2C sales pass €10,000 a year ([EC explanatory notes](https://vat-one-stop-shop.ec.europa.eu/document/download/774b31ca-03c6-4fb1-8209-9e447aeeb1e9_en?filename=Explanatory+Notes_revised_1Jan2027_0.pdf)). **Paddle** is an MoR without license keys ([Paddle migration plan](https://developer.paddle.com/migrate/paddle-classic/plan/)). See §2 and §3.
> 8. **Per-site activation data is personal data, and the owner is its controller.** Vendor DPAs put the developer in the controller role: "the customer is the controller", Freemius "the processor" ([Freemius DPA](https://freemius.com/terms/dpa/)). The owner therefore needs a privacy notice for Pro, a DPA with the vendor, and a lawful basis per purpose: license checks and telemetry are different purposes. See §3.2.

---

## 1. WordPress.org rules for a free plugin with a paid add-on

### 1.1 The guideline text

All quotes are from the [Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/), "Last modified: March 11, 2026".

**Guideline 5, Trialware is not permitted.**

> Plugins may not contain functionality that is restricted or locked, only to be made available by payment or upgrade. Functionality may not be disabled after a trial period or quota is met. In addition, plugins that provide sandbox only access to APIs and services are also trial, or test, plugins and not permitted.
>
> Paid functionality in services is permitted (see guideline 6: serviceware), provided all the code inside a plugin is fully available. We recommend the use of add-on plugins, hosted outside of WordPress.org, in order to exclude the premium code. […]
>
> Attempting to upsell the user on ad-hoc products and features is acceptable, provided it falls within bounds of guideline 11 (hijacking the admin experience).

**Guideline 6, Software as a Service is permitted.** It lists these among the things not allowed:

> A service that exists for the sole purpose of validating licenses or keys while all functional aspects of the plugin are included locally is not permitted.
>
> Creation of a service by moving arbitrary code out of the plugin so that the service may falsely appear to provide supplemented functionality is prohibited.
>
> Storefronts that are not services. A plugin that acts only as a front-end for products to be purchased from external systems will not be accepted.

**Guideline 7, Plugins may not track users without their consent.**

> In the interest of protecting user privacy, plugins may not contact external servers without *explicit* and authorized consent. This is commonly done via an 'opt in' method, requiring registration with a service or a checkbox within the plugin settings. Documentation on how any user data is collected, and used, should be included in the plugin's readme, preferably with a clearly stated privacy policy.
>
> Some examples of prohibited tracking include:
> - Automated collection of user data without explicit confirmation from the user.
> - Intentionally misleading users into submitting information as a requirement for use of the plugin itself.
> - […]
> - Undocumented (or poorly documented) use of external data (such as blocklists).
> - Third-party advertisement mechanisms which track usage and/or views.
>
> An exception to this policy is Software as a Service, such as Twitter, an Amazon CDN plugin, or Akismet. By installing, activating, registering, and configuring plugins that utilize those services, consent is granted for those systems.

**Guideline 8, Plugins may not send executable code via third-party systems.**

> Externally loading code from documented services is permitted, however all communication must be made as securely as possible. Executing outside code within a plugin when not acting as a service is not allowed, for example:
> - Serving updates or otherwise installing plugins, themes, or add-ons from servers other than WordPress.org's
> - Installing premium versions of the same plugin
> - […]
>
> Management services that interact with and push software down to a site are permitted, provided the service handles the interaction on it's own domain and not within the WordPress dashboard.

**Guideline 9, no illegal, dishonest or morally offensive behaviour.** Among its examples:

> - Implying users must pay to unlock included features
> - Implying that a plugin can create, provide, automate, or guarantee legal compliance
> - Utilizing the user's server or resources without permission […]
> - Intentionally attempting to exploit loopholes in the guidelines

(The compliance line matches the project rule "Never claim compliance" in `CLAUDE.md`, and it applies to Pro marketing that links from the free plugin.)

**Guideline 11, Plugins should not hijack the admin dashboard.**

> Upgrade prompts, notices, alerts, and the like must be limited in scope and used sparingly, be that contextually or only on the plugin's setting page. Site wide notices or embedded dashboard widgets *must* be dismissible or self-dismiss when resolved. […]
>
> Advertising within the WordPress dashboard should be avoided, as it is generally ineffective. […] Remember: tracking referrals via those ads is not permitted (see guideline 7) […]
>
> Developers are welcome and encouraged to include links to their own sites or social networks, as well as locally (within the plugin) including images to enhance that experience.

**Others that apply:**

- **G2:** developers "must comply to the terms of use for all third party services and APIs utilized by their plugins". **G3:** "The only version of the plugin that WordPress.org distributes is the one in the directory" ([guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)).
- **G10:** credit links on the public site "must be optional and default to not show". That matters only if Pro were to add a "Provenance by Imprinta" badge to the front-end label ([guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)).
- **G12:** "affiliate links must be disclosed", and the readme must not spam ([guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)).

**The review team's own working documents** say the same thing, more concretely:

- **Review checklist** ([make/plugins handbook](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/), first published 2016-11-01):
  - "Don't phone home without informed user consent."
  - "Collection of user data must be 'opt-in' only and have the relevant option set to disabled by default."
  - "Upselling is permitted from plugin settings screen or a link on their entry on the plugin list page."
  - "Any remote calls (such as serviceware calling it's own servers to process spam) must be disclosed in the readme."
  - "Any external requirements such as registration with a service must be documented in the readme and the Settings page."
  - Under Not Permitted: "Tracking usage without explicit opt-in consent" and "Remote loading data when not absolutely necessary."
- **Common issues** ([developer.wordpress.org](https://developer.wordpress.org/plugins/wordpress-org/common-issues/), last updated 2026-03-20):
  - **Update checker:** "We do not permit plugins to phone home to other servers for updates, as we are providing that service for you with WordPress.org hosting. […] We also ask that plugins not interfere with the built-in updater".
  - **Undocumented 3rd party:** the readme must "Clearly explain that your plugin is relying on a 3rd party as a service and under what circumstances", "Provide a link to the service" and "Provide a link to the service terms of use and/or privacy policies". It adds: "This is true even if you are the 3rd party service."

### 1.2 Answers for Imprinta

**May the free plugin contain upsell links, a "Pro" page or teaser, a license-key field?**

- **Upsell links: yes.** They belong on the plugin's own settings screen or in its row on the Plugins list ([checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)). They must stay sparse and contextual, and site-wide notices must be dismissible ([G11](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)). UTM links to the developer's own site are allowed ([checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)). Ad links with referral tracking are not ([G11](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)).
- **A "Pro" tab or teaser:** allowed as an upsell on the plugin's own page ([G5](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/), last paragraph). The limit is G5's "functionality that is restricted or locked" and G9's "Implying users must pay to unlock included features".
  - *Interpretation, not stated in the guidelines:* a page that describes what the separate add-on does is an upsell. Disabled controls for Pro features inside the free plugin's Settings look like locked included features and invite a G5/G9 objection. The safe design is a plain description and a link, with no disabled form fields.
- **A license-key field: allowed in principle, but it belongs in Pro.**
  - The 2017 review-team post on G8 says: "we allow plugins to have the in-situ code for updates that is used by their add-on plugins. The plugin we host has to use WordPress.org to update itself" ([make/plugins 2017](https://make.wordpress.org/plugins/2017/03/16/clarification-of-guideline-8-executable-code-and-installs/)).
  - But a key field in the free plugin is only useful if the free plugin then calls a license server (G7 consent and readme disclosure) or carries updater code for Pro (Plugin Check flags it, see below).
  - Neither is needed when Pro ships its own license screen. Nothing found in the guidelines requires the free plugin to hold the key.

**May it check a key against a remote server, and when?**

- **From the free plugin:** only as a consented, documented remote call ([G7](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/); [checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)).
  - G7 names "registration with a service" as a form of opt-in. *Interpretation:* typing a key and pressing "Activate" is that registration, so the first check can happen then and not before (not on install, activation or a cron run).
  - The 2016 reminder lists "emails you on plugin activation, triggers some complex check on your servers when a plugin is updated" among behaviours that get a plugin removed ([make/plugins 2016](https://make.wordpress.org/plugins/2016/05/12/policy-reminder-tracking-users/)).
- **G6 rules out the reverse design.** A free plugin whose features are all local cannot make a license server its "service": "A service that exists for the sole purpose of validating licenses or keys while all functional aspects of the plugin are included locally is not permitted" ([G6](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)).
- **From the Pro add-on:** WordPress.org's guidelines govern the directory, and Pro is not in it ([G3](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)). When and how often Pro checks its key is a product and GDPR decision (§3.2), not a directory rule.

**May it offer opt-in usage telemetry (site URL, versions)? What counts as consent? What must the readme say?**

- **Yes, if it is opt-in and off by default.** Sources: "explicit and authorized consent" ([G7](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)) and "relevant option set to disabled by default" ([checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)).
- **What counts as consent**, in the review team's words ([make/plugins 2016](https://make.wordpress.org/plugins/2016/05/12/policy-reminder-tracking-users/)):
  - "you may not require it, and you shouldn't make it look like they have to in order to use your plugin";
  - "Assume people do not want to be tracked and have it to be an opt-in feature";
  - "a user has not clearly said 'Yes, I allow you to track me'" is the test;
  - "Don't assume that just because someone said they agreed to have usage tracked by you that they're okay with usage tracked by someone else. […] Tell people upfront 'This is who will get the following data…'".
  - So consent to "Imprinta" does not cover Freemius receiving the data unless the screen names Freemius.
- **Pre-ticked boxes: not verified.** The review team has not published a definition beyond the above. Meta Trac ticket [#7716](https://meta.trac.wordpress.org/ticket/7716), "Need clear definition of Explicit Consent for Plugin Guidelines", returned HTTP 403 to automated access on the access date. Its content (search snippets mention a proposal to forbid "Default checking opt-in boxes") could not be read and is **not verified**.
- **Readme:** say what is collected and how it is used ([G7](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)). Explain the service "and under what circumstances", link the service, and link its terms or privacy policy ([common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/)). Any registration requirement goes in both the readme and the Settings page ([checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)).

**May the Pro add-on update itself from a non-WordPress.org server? Must the free plugin never ship an updater?**

- **Pro: yes.** G8's list is about plugins hosted in the directory. The 2017 post says the hosted plugin "has to use WordPress.org to update itself" and treats add-on updates as a service the customer bought ([make/plugins 2017](https://make.wordpress.org/plugins/2017/03/16/clarification-of-guideline-8-executable-code-and-installs/)). Every vendor in §2 ships an updater that runs inside the paid add-on.
- **The free plugin: no updater, in practice.**
  - The common-issues text asks hosted plugins to remove update checks ([common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/#update-checker)).
  - Plugin Check's `Plugin_Updater_Check` raises an **error** (`plugin_updater_detected`) for an `Update URI` header, a `plugin-update-checker.php` file, and code strings such as `site_transient_update_plugins`, `PucFactory::buildUpdateChecker` or `class …_Plugin_Updater`. It raises a **warning** (`update_modification_detected`) for `auto_update_plugin`, `pre_set_site_transient_update_*` and `_site_transient_update_*` ([source, L186-L250](https://github.com/WordPress/plugin-check/blob/84f497c6411967a2a56a7a8926c8455d97f8a2d4/includes/Checker/Checks/Plugin_Repo/Plugin_Updater_Check.php)).
  - This repo's CI already runs Plugin Check (`.github/workflows/ci.yml`), so updater code for Pro inside the free plugin would fail CI as well as risk review.
  - Separately, a plugin "must not change the defaults of WordPress' update settings" unless the user opts in ([make/plugins 2021](https://make.wordpress.org/plugins/2021/01/26/reminder-plugins-must-not-interfere-with-updates/)). Pro's updater must respect the core auto-update toggle too.

**What do the Plugin Directory FAQ and the review team's posts add on freemium, licensing SDKs and opt-in?**

- **Developer FAQ** ([developer.wordpress.org](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/), last updated 2026-11-10):
  - it lists "Phoning home" and "Calling external files unnecessarily" among things to avoid;
  - it says "Plugins must not download or execute code from external sources or serve just as a tool to install other plugins";
  - it warns that new owners "inserting tracking data" ruin plugins.
  - It has no freemium, license-key or install-statistics entry.
- **2018 trialware update:** "we've always allowed (and will continue to) plugins that offer a free limited service (think Akismet …)". Sandbox-only plugins with upsells are trialware ([make/plugins 2018](https://make.wordpress.org/plugins/2018/08/23/guideline-update-clarifications-to-trialware-and-human-readability/)).
- **2017 G8 clarification:** "A plugin that exists only to check a license and install a product […] is not something we currently allow as a standalone product". The free plugin cannot become a Pro installer ([make/plugins 2017](https://make.wordpress.org/plugins/2017/03/16/clarification-of-guideline-8-executable-code-and-installs/)).
- **Freemius SDK in WordPress.org plugins:**
  - No make.wordpress.org/plugins post that names Freemius was found. A REST search of the blog for "license", "upsell", "freemium", "trialware", "opt-in", "tracking" and "updater" returned none ([make/plugins REST search](https://make.wordpress.org/plugins/wp-json/wp/v2/posts?search=freemium)).
  - Freemius documents an `is_org_compliant` flag, "Default: true", described as "Is the product's free version WordPress.org compliant", and a `wp_org_gatekeeper` key as a "Safeguard to prevent accidental uploading of premium versions … to the WordPress.org plugin repository" ([Freemius integration snippet](https://freemius.com/help/documentation/wordpress-sdk/integration/integration-snippet/)). These are **the vendor's claims**, not a review-team ruling.
  - The SDK's free-version opt-in screen appears after activation, with "Skip" and "Allow & Continue" choices. `anonymous_mode` skips it automatically ([Freemius opt-in screen](https://freemius.com/help/documentation/wordpress-sdk/features/opt-in-screen/)).
  - A Core Trac discussion of Freemius ([#48108](https://core.trac.wordpress.org/ticket/48108)) returned HTTP 403 and is **not verified**.

### 1.3 What WordPress.org shows about who runs the free plugin

- **Core sends the site URL to WordPress.org, not to the author.** `wp_update_plugins()` posts the installed and active plugin list to `api.wordpress.org/plugins/update-check/1.1/` with `'user-agent' => 'WordPress/' . wp_get_wp_version() . '; ' . home_url( '/' )` ([update.php L427-L464, 7.2.0](https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/update.php#L427-L464)).
- **Active installs are rounded for display.** `sanitize_active_installs()` floors the raw number to 10 (≤100), 100, 1,000, 10,000, 100,000 or 1,000,000 steps, capped at 10,000,000. `format_active_installs_for_display()` shows "Fewer than 10" below 10 ([class-template.php L276-L320](https://github.com/WordPress/wordpress.org/blob/594d544332e134db39ad058c039a92275fe860fb/wordpress.org/public_html/wp-content/plugins/plugin-directory/class-template.php#L276-L320)). An unrounded `_active_installs` is kept privately "for consistent ordering" ([class-internal-stats.php L79-L83](https://github.com/WordPress/wordpress.org/blob/594d544332e134db39ad058c039a92275fe860fb/wordpress.org/public_html/wp-content/plugins/plugin-directory/api/routes/class-internal-stats.php#L79-L83)).
- **Raw data is short-lived.** "we can't redo those counts as we don't store that raw data for more than 2 days" (Otto, [make/plugins 2021](https://make.wordpress.org/plugins/2021/08/27/inaccurate-stats-have-been-corrected/)).
- **Public endpoints:**
  - daily downloads: [`/stats/plugin/1.0/downloads.php?slug=imprinta-ai-image-provenance`](https://api.wordpress.org/stats/plugin/1.0/downloads.php?slug=imprinta-ai-image-provenance) returned counts from 2026-12-21 to 2026-12-29;
  - plugin-version shares: [`/stats/plugin/1.0/{slug}`](https://api.wordpress.org/stats/plugin/1.0/akismet) returned `[]` for Imprinta and percentages for Akismet.
  - No endpoint or page lists sites.
- **Observation on the access date:** `plugins/info/1.2` returned `"Plugin not found."` for `imprinta-ai-image-provenance`, and `wordpress.org/plugins/imprinta-ai-image-provenance/` redirected to search. See Open questions.
- **Freemius side note.** Freemius's `parallel_activation` exists so the WordPress.org "Active installs" counter still counts sites running Pro, because by default its SDK deactivates the free plugin when Pro is activated ([Freemius integration snippet](https://freemius.com/help/documentation/wordpress-sdk/integration/integration-snippet/)). *Design point:* if Pro is an add-on that **requires** the free plugin (it extends the Detector), the free plugin stays active and keeps being counted.

---

## 2. License-key and sales services for a WordPress Pro add-on

### 2.1 Comparison

| Service | Fees (as published) | Merchant of record (VAT) | Site limits and activation management | Pro auto-updates | GDPR roles / DPA | Status |
|---|---|---|---|---|---|---|
| **Freemius** | 3.8% + $0.50 per transaction, plus **2.3%** for WordPress plugins/themes, **plus gateway fees** (stated "average effective rate is 3.5%"); progressive rev-share above $50k/month; no setup, monthly or payout fees ([pricing doc](https://freemius.com/help/documentation/getting-started/our-pricing/), [pricing](https://freemius.com/pricing/)) | **Yes**: "Merchant of Record included"; "calculates, collects, reports, and remits sales tax and VAT" ([pricing](https://freemius.com/pricing/)) | Per-plan site counts. Localhost, `*.local`/`*.test`/`staging.*` and many host staging domains are not counted. Custom staging patterns are set per customer. Deactivate from WP Admin Account page to reuse ([license utilization](https://freemius.com/help/documentation/wordpress/license-utilization/)) | **Yes**: SDK update mechanism "integrated with the WP Core updates mechanism", only for valid licenses ([updates](https://freemius.com/help/documentation/wordpress/software-updates-distribution/)) | DPA: developer = controller, Freemius = processor ([DPA](https://freemius.com/terms/dpa/)). Its privacy policy also describes its own uses ([privacy](https://freemius.com/privacy/)) | Active. Payouts to Italy listed ([supported countries](https://freemius.com/help/documentation/selling-with-freemius/supported-countries/)) |
| **Lemon Squeezy** | 5% + 50¢; "Some payments may be subject to additional fees" ([pricing](https://www.lemonsqueezy.com/pricing)) | Yes ([pricing](https://www.lemonsqueezy.com/pricing)) | License keys with activation limit, activate/validate/deactivate API by `instance_id` ([license keys](https://docs.lemonsqueezy.com/help/licensing/generating-license-keys), [License API](https://docs.lemonsqueezy.com/api/license-api)) | No WordPress updater found in its docs (not searched further) | Not checked (service closing) | **Closed to sign-ups 2026-11-16; stops processing 2027-03-31** ([blog](https://www.lemonsqueezy.com/blog/saying-goodbye-to-lemon-squeezy)) |
| **Stripe Managed Payments** (LS successor) | **3.5%** per successful transaction on top of standard Stripe processing (EEA standard cards 1.5% + €0.25); Stripe Billing 0.7% for subscriptions ([Stripe pricing](https://stripe.com/pricing), [Managed Payments](https://stripe.com/managed-payments)) | Yes: "Stripe (via Link)" is MoR ([Managed Payments](https://stripe.com/managed-payments)). Italy is a supported business location ([eligibility](https://docs.stripe.com/payments/managed-payments/eligibility)) | **No license keys**: "Not included. Connect a fulfillment or licensing app, or build your own integration" ([LS comparison](https://docs.lemonsqueezy.com/migration/comparison)) | No | Not checked | Active; "eligibility review" by business type and geography ([eligibility](https://docs.stripe.com/payments/managed-payments/eligibility)) |
| **Easy Digital Downloads + Software Licensing** (self-hosted on owner's WP site) | Software Licensing comes with the **Professional** pass (€299.50/yr promo, normally €599) or All Access ([EDD pricing](https://easydigitaldownloads.com/pricing/)). Plus Stripe/PayPal fees. EDD adds 3% on Stripe/PayPal unless an Extended-or-higher pass is active ([EDD Stripe doc](https://easydigitaldownloads.com/docs/stripe/)) | **No** (the owner is the seller) | Activation limit per price (0 = unlimited). Activations tab, owner and customer can deactivate a site. "Ignore Local Host URLs". Local and staging sites not counted ([SL usage](https://easydigitaldownloads.com/docs/software-licensing-usage-instructions/), [staging](https://easydigitaldownloads.com/docs/wordpress-staging-site-support/)) | **Yes**: API for "automatic updates for WordPress plugins and themes to valid license key holders", readme.txt parsing, staged rollouts ([SL product](https://easydigitaldownloads.com/downloads/software-licensing/), [SL usage](https://easydigitaldownloads.com/docs/software-licensing-usage-instructions/)) | Owner = controller of all store and activation data (it runs on the owner's site). Payment providers per their own terms | Active |
| **WooCommerce + Kestrel API Manager** (self-hosted) | Extension **€185 / 1-year plan** ([Woo marketplace](https://woocommerce.com/products/woocommerce-api-manager/)). Plus payment gateway fees. WooCommerce core free | **No** | "Allowed activations, limited or unlimited". "Ignore test activations from staging sites, local domains and localhost". Customers "can delete activations they no longer use" in My Account ([Woo marketplace](https://woocommerce.com/products/woocommerce-api-manager/)) | **Yes**: PHP library "lets a WordPress plugin or theme check its license and look for new versions" ([Woo marketplace](https://woocommerce.com/products/woocommerce-api-manager/), [docs](https://woocommerce.com/document/woocommerce-api-manager/)) | Owner = controller (own site) | Active (700+ installs, v3.9.2 on the page) |
| **Paddle (Billing)** | 5% + 50¢; "No monthly fees" ([pricing](https://www.paddle.com/pricing)) | **Yes**: "an authorized reseller of their products" ([legal relationship](https://www.paddle.com/help/start/intro-to-paddle/the-legal-relationship-between-paddle-and-you)) | **No license keys**: "Product delivery and license key generation aren't handled by Paddle in Paddle Billing. We recommend building this functionality yourself." ([migration plan](https://developer.paddle.com/migrate/paddle-classic/plan/)) | No | DPA: Paddle as processor "with regard to" its processor services ([DPA](https://www.paddle.com/legal/data-processing-addendum)); privacy notice: Paddle entities are controllers as reseller ([privacy](https://www.paddle.com/legal/privacy)) | Active. Business verification "not required for individuals or sole traders" ([verification](https://www.paddle.com/help/start/account-verification/what-is-business-verification)) |
| **Self-hosted custom license server** | Hosting plus the payment provider's fees | No, unless paired with an MoR such as Paddle or Stripe Managed Payments for checkout | Whatever is built | Must be built (clean room, see §4) | Owner = controller; host = processor | — |

### 2.2 Notes

- **Freemius.**
  - The only option checked that covers all requested points out of the box: MoR, tiers by site count, per-site activations, a site list ("the website's URL", plan, version, "Premium or free"), staging detection and an updater ([user & websites data](https://freemius.com/help/documentation/analytics/user-data/); [license utilization](https://freemius.com/help/documentation/wordpress/license-utilization/)).
  - **Cost:** 3.8% + 2.3% + gateway ≈ **9.6% + $0.50**. That total is our arithmetic, using Freemius's own stated 3.5% average gateway rate ([pricing doc](https://freemius.com/help/documentation/getting-started/our-pricing/)).
  - **Fit with the "no network" promise:** Freemius's default model puts its SDK in the **free** plugin too (opt-in screen on activation, deactivation feedback, in-dashboard checkout; [integration snippet](https://freemius.com/help/documentation/wordpress-sdk/integration/integration-snippet/)). That is where it clashes with the promise.
  - Selling an add-on is documented ([selling add-ons](https://freemius.com/help/documentation/wordpress/selling-add-ons-extensions/)). Whether the SDK can live **only** in the Pro add-on, with the free plugin carrying no Freemius code, was not confirmed (Open questions).
- **Lemon Squeezy → Stripe.**
  - Lemon Squeezy is winding down "to focus on a single product, Managed Payments" ([blog](https://www.lemonsqueezy.com/blog/saying-goodbye-to-lemon-squeezy)). The pricing page footer reads "Sold through Link, LLC f/k/a Lemon Squeezy LLC" ([pricing](https://www.lemonsqueezy.com/pricing)).
  - Managed Payments is MoR only. Keys, activations and updates would come from a separate licensing tool or a custom server.
  - The Stripe pages were served in Italian on the access date; the figures above are from those pages.
- **EDD and WooCommerce.**
  - The owner's own WordPress site becomes the license and update server, with mature activation UIs.
  - The owner is the seller for VAT (§3.1) and the controller for all data (§3.2), and must keep that site secure and available: it gates every customer's updates.
  - EDD's 3% fee does not apply on the Professional pass that includes Software Licensing ([EDD Stripe doc](https://easydigitaldownloads.com/docs/stripe/)).
- **Paddle.** A clean MoR. Licensing would be built on its `transaction.completed` webhook, so it is the "self-hosted license server + MoR checkout" pattern.

---

## 3. EU obligations

### 3.1 VAT: merchant of record versus selling directly

- **Without an MoR (EDD, WooCommerce, self-hosted):**
  - The owner supplies electronically supplied services (TBE) directly to customers.
  - B2C supplies to consumers in other Member States are taxed where the customer resides. Below an annual **€10,000** threshold of cross-border TBE services plus distance sales, they stay taxed in the supplier's Member State, for a supplier "established … in only one Member State" (Article 59c; [EC explanatory notes, §3.2.6-3.2.7](https://vat-one-stop-shop.ec.europa.eu/document/download/774b31ca-03c6-4fb1-8209-9e447aeeb1e9_en?filename=Explanatory+Notes_revised_1Jan2027_0.pdf), published July 2026).
  - Above the threshold, the **Union OSS** declares that VAT quarterly. It is open to "a business (be it a company, a partnership or a sole proprietor) which has established its business in the EU" ([EC OSS page](https://vat-one-stop-shop.ec.europa.eu/one-stop-shop_en)).
  - The Agenzia delle Entrate's FAQ applies the same €10,000 rule (Art. 41 DL 331/1993 implementing Art. 59-quater) ([AdE FAQ OSS](https://www.agenziaentrate.gov.it/portale/risposte-alle-domande-piu-frequenti-oss); [AdE regime OSS](https://www.agenziaentrate.gov.it/portale/regime-opzionale-oss/infogen-regime-opzionale-oss-imprese)).
  - B2B sales and non-EU sales follow other rules, not researched here.
- **With an MoR (Freemius, Paddle, Stripe Managed Payments):**
  - The MoR is the seller to the customer and handles the customer-side VAT ([Freemius](https://freemius.com/pricing/); [Paddle](https://www.paddle.com/pricing); [Stripe](https://stripe.com/managed-payments)).
  - The EC notes describe the general mechanism: an intermediary "presumed to be acting in his own name in accordance with Article 9a of the VAT Implementing Regulation" takes over the VAT obligations for electronically supplied services ([EC explanatory notes](https://vat-one-stop-shop.ec.europa.eu/document/download/774b31ca-03c6-4fb1-8209-9e447aeeb1e9_en?filename=Explanatory+Notes_revised_1Jan2027_0.pdf)). The Regulation's text itself (EUR-Lex) refused automated access on the access date and was not read.
  - What remains for the owner is the supply to the MoR, and how an Italian individual or *ditta individuale* invoices and declares that (reverse charge, regime forfettario, Partita IVA) **was not researched**: see Open questions.

### 3.2 GDPR and ePrivacy

- **The data.** Per-site activation tracking stores at least the site URL, the license and its owner, and usually an email and IP address. Freemius's site table, for example, has "The website's URL", plan, version, payments, "Premium or free" ([user & websites data](https://freemius.com/help/documentation/analytics/user-data/)). EDD logs "every activation request" and keeps the URL even for ignored localhost activations ([SL usage](https://easydigitaldownloads.com/docs/software-licensing-usage-instructions/)). For an individual's site, the URL and email identify a person, so treat this as personal data.
- **Roles.**
  - **Freemius:** its DPA says "the customer is the controller with respect to consumer personal data" and "Freemius is the processor". It also makes the customer responsible for consents and privacy notices ([Freemius DPA](https://freemius.com/terms/dpa/)). Its privacy policy separately describes Freemius's own uses (for example, contacting opted-in users about breaches or updates, and promotional messages to its own users) ([Freemius privacy](https://freemius.com/privacy/)). Whether Freemius is also an independent controller for checkout data is a question for a lawyer.
  - **Paddle:** its DPA sets "Customer is the Data Controller, Provider is a Data Processor" for the services it processes for the customer ([Paddle DPA](https://www.paddle.com/legal/data-processing-addendum)). Its privacy notice names Paddle entities as controllers in its role "as an authorised reseller" ([Paddle privacy](https://www.paddle.com/legal/privacy)). So buyer and transaction data sits with Paddle as controller, and data processed on the seller's behalf sits with Paddle as processor.
  - **EDD, WooCommerce, self-hosted:** the owner is the controller. The hosting provider is a processor. Payment providers act per their own terms (not researched).
- **Lawful basis and consent.**
  - *Not verified this session:* EUR-Lex refused automated access, so GDPR articles were not re-read.
  - The general structure is Art. 6(1): consent, contract, legitimate interests. Consent must meet Art. 4(11) and Art. 7. The EDPB's [Guidelines 05/2020 on consent](https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-052020-consent-under-regulation-2016679_en) are the authoritative reading.
  - *Interpretation:* a Pro license check is plausibly "necessary for the performance of a contract" with the buyer. Free-plugin telemetry has no contract behind it and, on WordPress.org, needs opt-in anyway (§1.2). The WordPress.org opt-in and GDPR consent are two different tests: meeting one does not prove the other.
- **ePrivacy.** Art. 5(3) of the ePrivacy Directive covers storing or reading information in a user's terminal equipment. The EDPB adopted [Guidelines 2/2023 on its technical scope](https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-22023-technical-scope-art-53-eprivacy-directive_en) (v2.0, final). The PDF could not be text-extracted here. Whether a plugin on the customer's web server reading and sending site data counts as "terminal equipment" access was **not settled**: see Open questions.

---

## 4. Implications for Imprinta

- **Keep the free plugin network-free.**
  - Under this design, the license screen, key checks, Pro updater and any opt-in telemetry live in Pro.
  - The free plugin's only Pro-related code is an upsell: a description and a link on Media > AI analysis, and optionally a link in its Plugins-list row ([checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/)).
  - It needs no new readme disclosure, no G7 consent flow, and nothing for Plugin Check to flag ([`Plugin_Updater_Check.php`](https://github.com/WordPress/plugin-check/blob/84f497c6411967a2a56a7a8926c8455d97f8a2d4/includes/Checker/Checks/Plugin_Repo/Plugin_Updater_Check.php)).
- **Scope the promise.** Three places carry it today: readme.txt "Privacy" ("The plugin sends nothing to any external service and never downloads files"), the README "No network." bullet, and `src/Admin/HowItWorksPage.php` ("it never uses the network").
  - With Pro installed, a reader would reasonably apply these to the whole product.
  - Pro needs its own disclosure, listing each remote call, its timing and its recipient, as the common-issues page asks of hosted plugins ([common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/)).
  - The free plugin's wording should then say it describes this plugin.
- **What a key or telemetry in the free plugin would change.**
  - It would end "sends nothing to any external service" and require an opt-in UI, default off, that names the recipient (e.g. Freemius) ([make/plugins 2016](https://make.wordpress.org/plugins/2016/05/12/policy-reminder-tracking-users/)).
  - The readme would need what, when, why, links to terms and privacy ([common issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/)), plus a GDPR basis and notice (§3.2).
  - It would also widen the hostile-input surface: remote responses become untrusted input under the project's "Untrusted input" rule.
  - That is an ADR-level change against ADR 0019's "no network" wording.
- **Freemius specifically.** If chosen, decide whether its SDK goes in the free plugin.
  - In the free plugin: its opt-in screen appears on activation unless `anonymous_mode` is set ([opt-in screen](https://freemius.com/help/documentation/wordpress-sdk/features/opt-in-screen/)). That makes the free plugin carry third-party code whose network behaviour must be audited.
  - Pro-only: keeps the promise, but needs confirming with Freemius's add-on model.
- **Clean room.** A self-hosted license client or updater must be written from scratch per `CLAUDE.md`. Vendor SDKs (Freemius SDK, EDD's sample updater, Kestrel's PHP library) are third-party libraries the vendor supplies for integration, not code to copy. Whether bundling one in Pro fits the project's clean-room rule is the owner's call.
- **Marketing copy.** Pro pages linked from the free plugin must not imply legal compliance ([G9](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/)): "supports AI Act disclosure", never "guarantees".

---

## Open questions

1. **Plugin directory status.** On 2026-12-30, `api.wordpress.org/plugins/info/1.2` answered "Plugin not found." for `imprinta-ai-image-provenance`, and the plugin page redirected to search, while download stats existed for 2026-12-21 to 2026-12-29. Is the plugin public yet? Check before relying on install counts.
2. **Key field in the free plugin.** The 2017 review-team post allows add-on updater code inside a hosted plugin, while today's Plugin Check flags it. Has the review team restated this since 2017? Not found; ask plugins@wordpress.org if the design ever needs it.
3. **Explicit consent.** What exactly does the review team accept as "explicit" (pre-ticked boxes, consent bundled in an onboarding step)? Meta Trac #7716 could not be read (HTTP 403).
4. **Freemius, add-on only.** Can the Freemius SDK run only in the Pro add-on, with the free plugin carrying no Freemius code? What network calls does the SDK make when the opt-in is skipped or `anonymous_mode` is on? This needs a read of the SDK source and Freemius support.
5. **Freemius's role for checkout data.** Its DPA says processor, but as MoR it sells to the buyer, and its privacy policy lists its own uses. Is it an independent controller for buyer data? A question for a lawyer.
6. **Italian tax position.** Can the owner, as an individual, sell through an MoR without a Partita IVA, or does habitual selling require one? How is the supply to Freemius, Paddle or Stripe invoiced (reverse charge), and how does regime forfettario apply? Does selling without an MoR mean registering for Union OSS above €10,000? A question for a *commercialista*.
7. **Stripe Managed Payments for an individual.** Italy is a supported location, but eligibility follows a review "based on … business type". Is an individual without a registered business accepted? Not verified.
8. **ePrivacy Art. 5(3).** Does a license check or telemetry from a plugin on the customer's server count as access to "terminal equipment" under EDPB Guidelines 2/2023? Not analysed.
9. **GDPR text.** EUR-Lex refused automated access, so the GDPR article wording (Arts. 4(11), 6, 7, 13, 28) was not re-read this session. Re-check the quotes before any legal text is written.
10. **Lawful basis per purpose.** Is a periodic Pro license check "necessary for the performance of a contract", and how often may Pro check without needing consent? Is Pro telemetry, if any, based on consent?

---

## Sources

- WordPress.org Detailed Plugin Guidelines: https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
- WordPress.org Common issues: https://developer.wordpress.org/plugins/wordpress-org/common-issues/
- WordPress.org Plugin Developer FAQ: https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/
- Plugins team review checklist: https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/
- make/plugins posts:
  - https://make.wordpress.org/plugins/2016/05/12/policy-reminder-tracking-users/
  - https://make.wordpress.org/plugins/2017/03/16/clarification-of-guideline-8-executable-code-and-installs/
  - https://make.wordpress.org/plugins/2018/08/23/guideline-update-clarifications-to-trialware-and-human-readability/
  - https://make.wordpress.org/plugins/2021/01/26/reminder-plugins-must-not-interfere-with-updates/
  - https://make.wordpress.org/plugins/2021/08/27/inaccurate-stats-have-been-corrected/
- Plugin Check `Plugin_Updater_Check.php` at `84f497c`: https://github.com/WordPress/plugin-check/blob/84f497c6411967a2a56a7a8926c8455d97f8a2d4/includes/Checker/Checks/Plugin_Repo/Plugin_Updater_Check.php
- wordpress.org plugin directory source at `594d544`:
  - https://github.com/WordPress/wordpress.org/blob/594d544332e134db39ad058c039a92275fe860fb/wordpress.org/public_html/wp-content/plugins/plugin-directory/class-template.php
  - https://github.com/WordPress/wordpress.org/blob/594d544332e134db39ad058c039a92275fe860fb/wordpress.org/public_html/wp-content/plugins/plugin-directory/api/routes/class-internal-stats.php
- WordPress core `update.php` at 7.2.0: https://github.com/WordPress/wordpress-develop/blob/7.2.0/src/wp-includes/update.php
- WordPress.org stats and plugin APIs:
  - https://api.wordpress.org/stats/plugin/1.0/downloads.php?slug=imprinta-ai-image-provenance
  - https://api.wordpress.org/plugins/info/1.2/
- Freemius:
  - https://freemius.com/pricing/
  - https://freemius.com/help/documentation/getting-started/our-pricing/
  - https://freemius.com/help/documentation/wordpress/license-utilization/
  - https://freemius.com/help/documentation/wordpress/software-updates-distribution/
  - https://freemius.com/help/documentation/wordpress/selling-add-ons-extensions/
  - https://freemius.com/help/documentation/wordpress-sdk/integration/integration-snippet/
  - https://freemius.com/help/documentation/wordpress-sdk/features/opt-in-screen/
  - https://freemius.com/help/documentation/analytics/user-data/
  - https://freemius.com/help/documentation/selling-with-freemius/supported-countries/
  - https://freemius.com/terms/dpa/
  - https://freemius.com/privacy/
- Lemon Squeezy:
  - https://www.lemonsqueezy.com/pricing
  - https://www.lemonsqueezy.com/blog/saying-goodbye-to-lemon-squeezy
  - https://docs.lemonsqueezy.com/migration/comparison
  - https://docs.lemonsqueezy.com/help/licensing/generating-license-keys
  - https://docs.lemonsqueezy.com/api/license-api
- Stripe:
  - https://stripe.com/managed-payments
  - https://stripe.com/pricing
  - https://docs.stripe.com/payments/managed-payments
  - https://docs.stripe.com/payments/managed-payments/eligibility
- Easy Digital Downloads:
  - https://easydigitaldownloads.com/pricing/
  - https://easydigitaldownloads.com/downloads/software-licensing/
  - https://easydigitaldownloads.com/docs/software-licensing-usage-instructions/
  - https://easydigitaldownloads.com/docs/wordpress-staging-site-support/
  - https://easydigitaldownloads.com/docs/stripe/
- WooCommerce / Kestrel API Manager:
  - https://woocommerce.com/products/woocommerce-api-manager/
  - https://woocommerce.com/document/woocommerce-api-manager/
- Paddle:
  - https://www.paddle.com/pricing
  - https://developer.paddle.com/migrate/paddle-classic/plan/
  - https://www.paddle.com/help/start/intro-to-paddle/the-legal-relationship-between-paddle-and-you
  - https://www.paddle.com/help/start/account-verification/what-is-business-verification
  - https://www.paddle.com/legal/data-processing-addendum
  - https://www.paddle.com/legal/privacy
- European Commission:
  - OSS page: https://vat-one-stop-shop.ec.europa.eu/one-stop-shop_en
  - Explanatory Notes on VAT e-commerce rules, revised for 1 January 2027 (published July 2026): https://vat-one-stop-shop.ec.europa.eu/document/download/774b31ca-03c6-4fb1-8209-9e447aeeb1e9_en?filename=Explanatory+Notes_revised_1Jan2027_0.pdf
- Agenzia delle Entrate:
  - https://www.agenziaentrate.gov.it/portale/risposte-alle-domande-piu-frequenti-oss
  - https://www.agenziaentrate.gov.it/portale/regime-opzionale-oss/infogen-regime-opzionale-oss-imprese
- EDPB:
  - Guidelines 05/2020 on consent: https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-052020-consent-under-regulation-2016679_en
  - Guidelines 2/2023 on Art. 5(3) ePrivacy: https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-22023-technical-scope-art-53-eprivacy-directive_en
- Not reachable on the access date (HTTP 403 or bot challenge): Meta Trac #7716, Core Trac #48108, EUR-Lex (GDPR, Regulation 282/2011).
