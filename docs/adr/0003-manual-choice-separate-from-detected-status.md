# Manual choice stored apart from the detected status

The absence of markers never proves an image is not AI, so no automatic result may say "not AI". We keep two independent values per attachment: the **detected status**, which every Analysis rewrites, and the **manual choice** (`auto`, `generated`, `edited`, `not_ai`) with its author and date, which no scan touches. The **effective status** is computed (manual choice unless `auto`), never stored, so a rescan can update what the file says without erasing what a person declared.
