# AI Act Article 50: what it requires for images on websites

Research for the frontend Label and the Manual choice. All sources accessed 2026-12-17; see [Sources](#sources).
State of play on that date: Article 50 has applied since 2 August 2026 [S1 Art. 113]. The Digital Omnibus on AI is in force (Regulation (EU) 2026/1744) [S2]. The final Code of Practice was published on 10 June 2026 [S4, S5]. The Commission's Article 50 guidelines were adopted as C(2026) 7702 final, dated 5.11.2026 [S3].

This is not legal advice. Each section keeps three things apart: **Law** (binding text of the AI Act), **Guidance** (Commission guidelines, Code of Practice, Commission web pages; non-binding) and **Interpretation** (ours, uncertain).

> **Impact on the plugin**
>
> - **Two separate duties.** Machine-readable marking in the file is a **provider** duty (Art. 50(2)), meaning the maker of the generator. Disclosure to people is a **deployer** duty (Art. 50(4)), meaning whoever uses the generator professionally. Under the Law, a deployer never has to write metadata. [S1]
> - **Visible beats metadata for deployers.** The guidelines say deployers "cannot rely on the machine-readable marking embedded in the content by the provider" and need labels that people perceive "without them needing to rely on any specific technical tools" [S3 (117)]. A visible Label like ours is the right kind of tool. Metadata alone is not enough.
> - **No duty to re-embed metadata.** If a person declares an image generated or edited, nothing in Art. 50 requires the deployer to write C2PA or IPTC markers back into the file. The only anti-stripping text is in the Code, and it binds providers (Measure 1.2), not website owners [S4 §1 M1.2]. The plugin's "never write metadata" rule stays compatible.
> - **Scope is narrower than "every AI image".** The deployer duty covers deep fakes (Art. 3(60)) only. A dragon or a flying sphinx is not a deep fake [S3 (113)–(116)]. Labelling more than required is allowed, and the plugin may keep labelling every `generated` and `edited` image.
> - **Gaps against the Code (Guidance)**, worth issues: the overlay is at the bottom right, while the Code's example is the top right; the Code wants "AI" as the main visual element; the optional EU icons exist; an overlay does not survive a download; and themes that turn the Label off. See §6.

---

## 1. Who has which duty

### Law

Definitions, Art. 3 [S1]:

- (3) "'provider' means a natural or legal person, public authority, agency or other body that develops an AI system or a general-purpose AI model or that has an AI system or a general-purpose AI model developed and places it on the market or puts the AI system into service under its own name or trademark, whether for payment or free of charge;"
- (4) "'deployer' means a natural or legal person, public authority, agency or other body using an AI system under its authority except where the AI system is used in the course of a personal non-professional activity;"

Art. 2(10): "This Regulation does not apply to obligations of deployers who are natural persons using AI systems in the course of a purely personal non-professional activity." [S1]

Art. 50(2), **provider** duty (verbatim) [S1]:

> "Providers of AI systems, including general-purpose AI systems, generating synthetic audio, image, video or text content, shall ensure that the outputs of the AI system are marked in a machine-readable format and detectable as artificially generated or manipulated. Providers shall ensure their technical solutions are effective, interoperable, robust and reliable as far as this is technically feasible, taking into account the specificities and limitations of various types of content, the costs of implementation and the generally acknowledged state of the art, as may be reflected in relevant technical standards. This obligation shall not apply to the extent the AI systems perform an assistive function for standard editing or do not substantially alter the input data provided by the deployer or the semantics thereof, or where authorised by law to detect, prevent, investigate or prosecute criminal offences."

Art. 50(4), **deployer** duty (verbatim) [S1]:

> "Deployers of an AI system that generates or manipulates image, audio or video content constituting a deep fake, shall disclose that the content has been artificially generated or manipulated. This obligation shall not apply where the use is authorised by law to detect, prevent, investigate or prosecute criminal offence. Where the content forms part of an evidently artistic, creative, satirical, fictional or analogous work or programme, the transparency obligations set out in this paragraph are limited to disclosure of the existence of such generated or manipulated content in an appropriate manner that does not hamper the display or enjoyment of the work.
>
> Deployers of an AI system that generates or manipulates text which is published with the purpose of informing the public on matters of public interest shall disclose that the text has been artificially generated or manipulated. This obligation shall not apply where the use is authorised by law to detect, prevent, investigate or prosecute criminal offences or where the AI-generated content has undergone a process of human review or editorial control and where a natural or legal person holds editorial responsibility for the publication of the content."

Recital 133 ties machine-readable marking to providers: "it is appropriate to require providers of those systems to embed technical solutions that enable marking in a machine readable format and detection". It names "watermarks, metadata identifications, cryptographic methods for proving provenance and authenticity of content, logging methods, fingerprints" as techniques [S1]. Recital 134 starts the deployer duty with "Further to the technical solutions employed by the providers" and describes it as "labelling the AI output accordingly and disclosing its artificial origin" [S1].

### Guidance

- "Authority" over an AI system means "assuming responsibility over the decision to deploy the system and over the manner of the actual use of the system (including its outputs). It does not necessarily require technical control" [S3 (12)]. So a business that prompts Midjourney or uses Photoshop Generative Fill for its own site is a deployer. The provider is the tool maker.
- Employees and contractors working for a legal person (for example "web designers, content creators") are not separate deployers. The legal person is [S3 (14)].
- **Only redistributing third-party AI content does not make you a deployer**: actors "whose role is limited to disseminating or transmitting AI-generated or manipulated content created by third parties, or who receive or are exposed to AI-generated or manipulated content without having authority over the use of the AI system for the purpose of the AI content generation or manipulation, are not deployers". They are "strongly encouraged to preserve the marking and labelling" [S3 (16)]. "the mere fact that an actor labels content or uses labelled content does not mean that the latter qualifies as a 'deployer'" [S3 (17)]. A company that "merely commissions an advertising agency … without taking decisions and exercising control over whether and how the advertising agency uses AI" is not a deployer [S3 (14)].
- Personal use: "Any activity through which natural persons gain an economic benefit on a regular basis or are otherwise involved in a professional, business, trade, occupational or freelance activity should be considered as a 'professional' activity". "Purely personal" and "non-professional" must both apply [S3 (19)]. Excluded examples include "individuals using an AI system in their personal capacity to generate deep fakes disseminated on social media". The provider still has to mark those outputs [S3 (19)–(20)].
- Deployers outside the EU are covered when they foresee use in the Union, "including by posting deep fakes on the globally accessible internet" [S3 (13)].

### Interpretation

- A company, freelancer or monetised blog that generates or edits an image with an AI tool and publishes it is a **deployer**, with the Art. 50(4) duty if the image is a deep fake.
- A site owner who **downloads a finished AI image** from a stock library or a third party, with no say in how the AI was used, is probably **not** a deployer under [S3 (16)–(17)]. The AI Act puts no labelling duty on them. Other laws may still apply (consumer protection, the UCPD, platform terms) [S1 Art. 50(6); S3 (17)]. Labelling stays good practice and is "strongly encouraged" [S3 (16)]. The line is blurry when the site owner commissions or selects AI output (for example, picking from generated variants on a stock site that generates on demand). Treat that as uncertain.
- A purely private, non-monetised personal blog falls under the Art. 2(10) exclusion. Whether a hobby blog with ads is "professional" is a case-by-case question.

## 2. Form of the disclosure: file metadata or visible label?

### Law

Art. 50(5) (verbatim): "The information referred to in paragraphs 1 to 4 shall be provided to the natural persons concerned in a clear and distinguishable manner at the latest at the time of the first interaction or exposure. The information shall conform to the applicable accessibility requirements." [S1]

The Law prescribes no format, icon or position. Art. 50(4) says only "disclose", and Recital 134 says "clearly and distinguishably disclose … by labelling the AI output accordingly" [S1].

### Guidance: Commission guidelines

- **Metadata does not satisfy the deployer duty.** Labelling "should be understandable and perceivable by natural persons (e.g. with visible or audible labels), without them needing to rely on any specific technical tools or performing dedicated actions. Therefore, deployers cannot rely on the machine-readable marking embedded in the content by the provider under Article 50(2) AI Act, since those markings are not immediately clear and distinguishable for the natural persons exposed to the deep fake content." [S3 (117)]
- "Clear" means "noticeable, easy to understand by and accessible". "Distinguishable" means "easy to identify as separate from other information". Disclosure fails "where it can be easily overlooked or missed … (e.g. only included as part of a manual or hidden under layers of menu options on an online interface, part of terms of use that are often not read by users)" [S3 (142)].
- "First exposure" applies "to each output of an AI system with respect to any natural person exposed to the content". It means "any moment in time at which a natural person is reasonably likely to be exposed to the output … and perceive the disclosure" [S3 (143)]. A site-wide notice does not cover it. The guidelines make the same point for chatbots: a general "Services on this website use AI" is insufficient [S3, Art. 50(1) section, p. 15].
- Accessibility: "Article 50 AI Act does not impose distinct or additional accessibility requirements". Deployers must check whether existing rules apply, such as Directive 2016/2102 (Web Accessibility Directive, public sector) and Directive 2019/882 (European Accessibility Act) [S3 (144)].
- Deployers in content value chains "should take proportionate measures to ensure that the labelling … is displayed in a clear and distinguishable manner for the targeted and foreseeable audience at the point of first exposure" [S3 (12)].

### Guidance: Code of Practice, Section 2 (deployers)

Status: voluntary. The Commission concluded on 8 July 2026 that the Code "adequately covers the obligations provided for in Articles 50(2), (4) and (5) AI Act" [S6]. Signatories get a "straightforward, predictable, and legally certain way of demonstrating compliance". Non-signatories "are expected to demonstrate how they have complied … through other adequate means", for example with "a gap analysis" against the Code [S3 (147)–(148)]. The Code itself says adherence "does not constitute conclusive evidence of compliance" [S4 §2 Objectives a)]. In Section 2, "will" marks measures "that need to be met to be compliant with Article 50(4) or (5)" for signatories [S4 §2 Commitments].

- **Icon or label**: disclosure "through the available EU icon provided in Annex 1 of the Code or through an equivalent icon or label that complies with the design and placement specifications" [S4 §2 C1].
- **Design (M1.1)**: "The icon or equivalent label will comprise, as the main visual element, the capitalised acronym 'AI' in the English language". A national language is allowed where national language law requires it. Signatories are "encouraged" to add "modified" or "generated" text, and what was changed, in an "(interactive) second layer". Size and style may vary "as long as it remains clear, accessible, and distinguishable" [S4 §2 M1.1].
- **Accessibility (M1.1)**: signatories "will ensure accessible disclosure", citing the European Accessibility Act and the Web Accessibility Directive. This includes "audio descriptions or alternative cues for visual disclosure elements", "high contrast icons … and screen-reader compatibility" and "detectability of the icon or equivalent label by assistive technologies". ETSI EN 301 549 and WCAG 2.1 are "encouraged" [S4 §2 M1.1].
- **Placement (Sub-measure 1.2.1)**, for non-artistic deep fakes:
  - "placed in an appropriate and perceivable manner that ensures immediate recognition by natural persons without requiring user (inter)action or sustained attention";
  - "directly embedded into the content, unless equivalent alternatives to an embedded icon are available (e.g., a user interface overlay that for natural persons appears to be on the content)";
  - "clearly perceivable and distinguishable at the latest at the time of first exposure … remain visible against any background".

  [S4 §2 M1.2.1]
- **Placement for images (Sub-measure 1.2.2 a)**: "in an appropriate place where no intervening overlay elements exist (e.g., in the top right corner of an image or video deep fake)" [S4 §2 M1.2.2].
- **Artistic, creative, satirical or fictional works (Commitment 3)**: on websites "the icon or equivalent label may be placed outside but adjacent to the video or image frame". Examples include "a non-obtrusive icon or label that by clicking or hovering over provides more information, disclaimers appearing adjacent to the content" [S4 §2 C3].
- **Downstream**: signatories are "encouraged to collaborate … with actors whose services or products they use to further distribute … to preserve the icon or equivalent label" [S4 §2 M1.2.1].
- **Process (Commitment 2)**: "proportionate" internal documentation of how labels are applied. A review of cases "reported in a substantiated manner as mislabelled". "Procedures for correcting missing or incorrect labels" are encouraged [S4 §2 M2.1–2.3].

### Guidance: EU icons page

There are three icons: basic "AI", "AI + GENERATED" and "AI + MODIFIED". Each comes in black, white and two 50% transparent variants, as SVG and PNG, free to use without attribution [S4 Annex 1; S7]. Quote: "The use of these EU icons is optional, but the labelling requirements under Article 50 AI Act are not. The use of these icons does not establish legal compliance by itself." [S7] The page's placement summary adds: "The icon must be visible when content is reshared or downloaded." [S7] That sentence is stricter than the Code's own text, which says "to their best effort" [S4 §2 M1.2.1]. The page describes itself as "a summary, not a complete overview" [S7]. Recommended accessibility measures include "alt text or ARIA labels indicating that the content is AI-generated or manipulated" [S7].

### Interpretation

- **A visible label next to or over the image is the correct form** for the deployer duty. A file-level marker alone is not, according to [S3 (117)]. Nothing in the Law or the Guidance requires the deployer's disclosure to be *inside the image file*.
- The plugin's Label is an overlay on the image, which fits the Code's "user interface overlay that … appears to be on the content" [S4 §2 M1.2.1 c)]. Gaps against the Code, which matter only as a benchmark for non-signatories:
  - the position is the bottom right, while the Code's *example* is the top right;
  - the text "Generated with AI" contains "AI" but does not make it "the main visual element";
  - the "AI" acronym rule allows a national language only where national language law requires it.
- An overlay does not travel with a downloaded or reshared file. The Code accepts overlays, but the icons page says the icon "must be visible when content is reshared or downloaded". Only burning the icon into pixels, or relying on the provider's marking, survives that. The two sources do not fully agree. Treat as open.
- When the Label is off or styled away by the theme, the site owner carries the Art. 50(5) risk. The plugin cannot vouch for it.

## 3. Lost metadata, human declaration: must the deployer re-embed markers?

### Law

- Machine-readable marking is addressed **only to providers** ("Providers … shall ensure that the outputs … are marked in a machine-readable format") [S1 Art. 50(2); Recital 133].
- Art. 50(4) asks deployers only to "disclose" [S1].
- The AI Act text contains **no** article that forbids deployers or anyone else from removing or altering markings or watermarks. Recital 135 only foresees codes of practice that facilitate "cooperation with other actors along the value chain, disseminating content or checking its authenticity and provenance" [S1].

### Guidance

- The guidelines confirm the split: Art. 50(4) labelling applies "in addition and without prejudice to the obligations for machine-readable marking and detection under Article 50(2) AI Act applicable to providers" [S3 (111)]. A company that is both provider and deployer must do both [S3 (15)].
- Code Section 1, **Measure 1.2 "Non-removal of markings"** binds *provider* signatories. They will "retain, and abstain from intentionally altering or removing, existing metadata markings" when content passes through *their* AI system. They will put into their terms "a prohibition of the intentional removal of or tampering with metadata markings by deployers or any other third party". The prohibition excludes "good faith, legitimate processing where the modification, transformation or replacement of existing metadata is necessary". They acknowledge that "downstream compliance and enforcement cannot be guaranteed". They will not sell or promote "tools whose purpose is to circumvent the machine-readable markings". Platforms that are signatories are "encouraged to ensure that the online platform … preserves metadata markings" [S4 §1 M1.2].
- Non-deployer disseminators are "strongly encouraged to preserve the marking and labelling" [S3 (16)].
- Retroactivity: deep fakes "generated or manipulated before 2 August 2026 do not need to be marked or labelled retroactively". Labelling them is encouraged "without being expected to engage in disproportionate efforts" [S3 (154)].

### Interpretation

- If a person declares an image `generated` or `edited` after its metadata was lost, for example re-saved in Photoshop or stripped by a CDN or by WordPress image sizes, the **deployer's legal duty is the visible disclosure**, nothing more. There is **no AI Act obligation to write C2PA or IPTC markers back** into the file. The Manual choice plus Label covers the kind of duty the Law asks for.
- Stripping markings is not an AI Act infringement by the deployer. It may breach the *generator's terms of use* if the provider signed the Code (a contractual matter, M1.2 b). It is plainly against the Code's intent. Intentional stripping to hide AI origin could also matter under other law (for example the UCPD). Not researched here.
- Re-embedding metadata could still be good practice. It helps downstream detection, and it helps the Label survive a download (see §2). It is optional, and it would break the plugin's "never write metadata" rule and require signing. Out of scope unless a future ADR decides otherwise.

## 4. Scope: not every AI image is a deep fake

### Law

Art. 3(60): "'deep fake' means AI-generated or manipulated image, audio or video content that resembles existing persons, objects, places, entities or events and would falsely appear to a person to be authentic or truthful;" [S1]. Recital 134 adds "appreciably resembles" [S1].

Exceptions [S1 Art. 50(2), 50(4)]:
- **Artistic, creative, satirical, fictional or analogous works**: the duty is "limited to disclosure of the existence of such generated or manipulated content in an appropriate manner that does not hamper the display or enjoyment of the work". This is reduced, not removed.
- **Law enforcement**: "where the use is authorised by law to detect, prevent, investigate or prosecute criminal offence".
- **Standard editing** and "do not substantially alter the input data": these exempt the *provider's marking* (Art. 50(2)). They are not exceptions to Art. 50(4).

### Guidance

- Four cumulative criteria: resemblance, existing, persons/objects/places/entities/events, and false appearance of authenticity [S3 (113)]. "Existing" covers what "exists, can plausibly exist or could have plausibly existed". Content that defies physics or biology ("dragons, or elephants driving cars") is out of scope [S3 (113) ii].
- The test is objective. It "does not require the intention of the deployer to deceive" and depends on context and the foreseeable audience, including children and the elderly [S3 (114)–(115)]. "Photorealism alone is not determinative" [S3 (114)].
- Minor AI edits ("removing passerby), lighting adjustments, … colour correction, noise reduction") may not create a deep fake. That depends on context: product-ad backgrounds are likely fine, while substantial edits of journalistic images may not be [S3 (116)].
- Examples of deep fakes include an AI image of a product in an ad that misleads about its appearance, and a realistic CEO avatar. Examples of non-deep-fakes include a sphinx flying over the Eiffel Tower, a cartoon of a historical event, and a real product against an AI background that does not mislead [S3 p. 36].
- "Evidently" is read strictly. Content that is "exclusively informative or commercial" (for example news) does not qualify for the reduced regime, and "the informative character should always prevail" [S3 (122)].
- Standard editing under Art. 50(2) covers "minor cropping, minor colour adjustments", noise removal and similar. Not covered: "Removal, replacement or insertion of objects or persons … that changes meaning", "face replacement", "composite images" that modify representation [S3 (90)–(92)].
- The EU icons page lists "Authentic photographs of an empty apartment is furnished using AI" as a use case for the "Partially AI-Modified" icon [S7].

### Interpretation

- Many AI images on websites are *not* deep fakes: illustrations, fantasy, obvious stylised art. Others clearly are: photorealistic people, products, places or events. The plugin cannot decide this. Only a person can. The plugin's `generated` and `edited` statuses describe AI involvement, not deep-fake status. Labelling every `generated` or `edited` image over-complies, which the Law does not forbid.
- An image the plugin calls `edited`, for example from IPTC `compositeWithTrainedAlgorithmicMedia`, may come from a minor AI edit that is neither marked by the provider nor a deep fake. The Label is still harmless, but it is not legally required.

## 5. Dates and penalties

### Law

- Art. 113: the Regulation applies from 2 August 2026. Art. 50 has no special date, so it applies from **2 August 2026** [S1].
- Digital Omnibus on AI, Regulation (EU) 2026/1744 of 8 July 2026, OJ 24.7.2026, in force on the third day after publication [S2]:
  - It adds Art. 111(4): "Providers of AI systems, including general-purpose AI systems, generating synthetic audio, image, video or text content, that have been placed on the market before 2 August 2026 shall take the necessary steps in order to comply with Article 50(2) by 2 December 2026." That grace period has now expired, and it never covered deployers or Art. 50(4).
  - It rewrites Art. 50(7). The Commission now assesses whether codes are "adequate to ensure compliance with the obligations laid down in paragraphs 2 and 4".
  - It adds new prohibitions in Art. 5(1)(ba)–(bb): non-consensual sexual deep fakes and child sexual abuse material. These apply from 2 December 2026.
- Art. 99(4)(g): breaches of "transparency obligations for providers and deployers pursuant to Article 50" carry fines "of up to EUR 15 000 000 or, if the offender is an undertaking, up to 3 % of its total worldwide annual turnover … whichever is higher" [S1]. For SMEs, including start-ups, the lower of the two amounts applies (Art. 99(6)) [S1]. The Omnibus extends that to SMCs (new Art. 99(6a)) and amends Art. 99(1) [S2]. Member States set the actual penalty rules, which "shall take into account the interests of SMEs" (Art. 99(1)) [S1].

### Guidance

- Grandfathering covers only Art. 50(2) for pre-existing systems [S3 (153)].
- No retroactive labelling of deep fakes generated before 2 August 2026 [S3 (154)].
- Adherence to the Code may be a mitigating factor for fines (Art. 99(7)(e)) [S3 (149)].
- Enforcement is by national market surveillance authorities, plus the AI Office for systems built on a GPAI model of the same provider. Anyone may complain (Art. 85) [S3 (151)].

## 6. Implications for the plugin

1. **Messaging (wording, README).** Say the Label *supports* the deployer's Art. 50(4) disclosure. Do not say it makes a site compliant. The legal duty covers **deep fakes** published by **professional deployers**, and deciding what counts is up to the site owner [S1; S3 (113), (117)]. Keep "No marker found" ≠ "not AI": Art. 50(2) marking may be missing or stripped, and deployers "cannot rely on" it anyway [S3 (117)].
2. **No metadata writing needed.** A Manual choice on an image without markers needs no re-embedded C2PA or IPTC data for Art. 50(4) [S1 Art. 50(2), (4); S3 (111)]. The existing "never write metadata" rule holds.
3. **Label vs the Code, as a gap analysis for non-signatory site owners [S3 (148)]**, candidate issues:
   - an option to place the Label at the top right (the Code's example) [S4 §2 M1.2.2 a)];
   - an option to use the EU icons ("AI + GENERATED", "AI + MODIFIED"), or to make "AI" the dominant element [S4 §2 M1.1; S7];
   - check that the Label is visible "against any background" and readable by screen readers, for example by exposing the Label text to assistive technologies [S4 §2 M1.1, M1.2.1 d)].
   - For artistic or creative works, a label adjacent to the image is acceptable [S4 §2 C3]. The plugin could offer that as a per-image choice. Low priority.
4. **Coverage gaps the docs should mention:**
   - the Label appears only where the plugin can hook the image (blocks the plugin wraps), not in CSS backgrounds, sliders and similar;
   - a site that turns the Label off must disclose some other way [S1 Art. 50(5)].
   - A Label overlay does not survive a download [S7].
5. **Do not gate the Label on deep-fake status.** The plugin cannot judge resemblance or deception. Over-labelling is lawful. Under-labelling is the risk.

## Open questions

1. **Overlay vs "visible when downloaded"**: the icons page [S7] sounds stricter than the Code [S4 §2 M1.2.1 c)]. Should the plugin ever offer burning an icon into a derived image? That would conflict with "never write" only if it touched the original file. Needs a decision.
2. **Stock or third-party AI images**: the guidelines suggest that the site owner is not a deployer [S3 (16)–(17)]. Should the plugin's docs say that labelling them is optional but recommended? Wording needs care.
3. **"AI" as the main visual element**: is "Generated with AI" an "equivalent label" under the Code? There is no authoritative answer. The EU icons avoid the question.
4. **National law**: Italian Law 132/2025 and other national rules on AI content labelling were not researched here. Art. 50(6) keeps other national transparency duties intact [S1].

## Sources

All accessed 2026-12-17.

- [S1] Regulation (EU) 2024/1689 (AI Act), OJ L, 2024/1689, 12.7.2024, official English XHTML from the Publications Office: <http://publications.europa.eu/resource/cellar/dc8116a1-3fe6-11ef-865a-01aa75ed71a1.0006.03/DOC_1> (ELI: <http://data.europa.eu/eli/reg/2024/1689/oj>). Cited: Art. 2(10), Art. 3(3), (4), (60), Art. 50, Art. 99, Art. 113, Recitals 13, 132–137.
- [S2] Regulation (EU) 2026/1744 of 8 July 2026 (Digital Omnibus on AI), OJ L, 24.7.2026: <http://publications.europa.eu/resource/cellar/b459c07f-86fb-11f1-bf5e-01aa75ed71a1.0006.03/DOC_1> (CELEX 32026R1744). Cited: amendments to Art. 5(1), 50(7), 99, 111(4), 113; recital on the four-month transitional period.
- [S3] European Commission, Communication C(2026) 7702 final, 5.11.2026, "Guidelines on the implementation of the transparency obligations for certain AI systems under Article 50 of Regulation (EU) 2024/1689": <https://ec.europa.eu/newsroom/dae/redirection/document/131215> (landing page: <https://digital-strategy.ec.europa.eu/en/library/guidelines-transparency-obligations-providers-and-deployers-ai-systems>). Cited by paragraph number.
- [S4] Code of Practice on Transparency of AI-Generated Content (final, 10 June 2026), Section 1 (providers, Art. 50(2)) and Section 2 (deployers, Art. 50(4)–(5)), Annex 1 EU icons: <https://ec.europa.eu/newsroom/dae/redirection/document/129555>
- [S5] European Commission, "Code of Practice on Transparency of AI-generated Content" (timeline: first draft 17 Dec 2025, second draft 3 Mar 2026, final 10 Jun 2026): <https://digital-strategy.ec.europa.eu/en/policies/code-practice-ai-generated-content>
- [S6] European Commission, Opinion on the assessment of the Code of Practice on Transparency of AI-generated content (8 July 2026): <https://digital-strategy.ec.europa.eu/en/library/commission-opinion-assessment-code-practice-transparency-ai-generated-content>
- [S7] European Commission, "EU Icons for labelling AI-generated content": <https://digital-strategy.ec.europa.eu/en/policies/eu-icons-labelling-ai-generated-content> (SVG: <https://ec.europa.eu/newsroom/dae/redirection/document/129546>, PNG: <https://ec.europa.eu/newsroom/dae/redirection/document/129547>)
