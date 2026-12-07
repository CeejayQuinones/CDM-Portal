# Grading improvements (December 2026)

Compared with the current `Kleindev19/Grading_System` reference (the project CDM Portal's grading was first modelled on), CDM Portal was missing a usable grading scale, GWA, Midterm submission, release-date visibility, a class summary. These are now implemented on top of the existing Phase 1-3 workflow, which keeps its custom categories, version-safe review, audit trail, late-submission access, scheduled release command and Excel class records.

## Grading scale

- **Grade Management → Grading Scale → Grading scale setup.** Shows whether the active scale covers every whole grade from 0 to 100 and lists any gaps.
- **Use standard scale** loads the common 1.00-5.00 scale (98-100 = 1.00 ... 75-77 = 3.00, 70-74 = 4.00, below 70 = 5.00); **Edit whole scale** edits the active one. Both open an editable table that checks gaps and overlaps live; nothing is saved until **Save as the active scale**.
- While editing, **Reset to standard** puts the standard rows back, **Undo my changes** returns to the rows as opened, and **Remove all rows** starts from an empty table. An "Edited, not saved" tag shows unsaved changes.
- The Excel/CSV and photo (OCR) uploads were removed on 2026-12-07: the standard scale plus manual edits covers the need, and dropping the OCR engine removed ~14 MB of build files and the `wasm-unsafe-eval` CSP allowance.
- Saving replaces the active scale as a whole (`PUT /api/grading/scales`). Rows must use whole-number bounds, cover 0-100 exactly once, use grade points 1.00-3.00 (quarter steps), 4.00 or 5.00 and remarks PASSED/FAILED. Previous rows are kept inactive and the change is audited (`grading_scale.replaced`). Grades already submitted keep their saved grade points.
- **Rounding (fix):** the final grade is rounded half-up to a whole number before the scale lookup (74.50 → 75). Before, a grade between two whole-number ranges (for example 74.5 between 70-74 and 75-77) received no grade point. The Professor's live preview uses the same rule.

## Zero scores

Each grade sheet has a setting for what a score of 0 means (`grade_sheets.zero_score_policy`). The Professor changes it in **Grade Entry → Tools → When a score is 0**:

| Setting | Effect |
|---|---|
| **Failed** (default) | Any 0 in a period makes that student's result **5.00 FAILED**: the Midterm result when the Midterm is submitted, and the final grade. The computed number is still shown, with FAILED beside the Midterm. |
| **INC** | A 0 shows the period and final grade as INC and blocks submission until the score is replaced. |
| **Normal number** | A 0 lowers the grade like any other score; the grading scale decides PASSED/FAILED. |

- `PUT /api/grading/sheets/{sheet}/zero-policy` with `zero_score_policy` (`failed`, `inc`, `normal`) and `version`. Only the sheet's Professor can change it, only while the sheet is draft or returned, and not while the Midterm is submitted, approved or published (the Registrar must return it first). Changes are audited (`grade_zero_policy.updated`).
- The setting used is saved in each submission's configuration snapshot, and Midterm results store their remark (`grade_midterm_results.remarks`).
- The live preview in Grade Entry follows the same rule, so the row marker turns red as soon as a 0 is entered under the Failed setting.

## GWA

`GWA = Σ(grade point × units) ÷ Σ(units)`, half-up to two decimals, over **published** grades that have a grade point (passed and failed). Subjects without a grade point are excluded and counted. Students and staff see the **term GWA** and the **cumulative GWA**; both appear in the CSV/Excel/PDF exports. Until a scale exists the message stays "Not available until grading scale is configured."

## Release dates and class summary

- Students see a **Not yet released** list for the selected term: each enrolled subject without published final grades shows "Scheduled for release on …" when its approved sheet is in a scheduled release, otherwise "Not released yet". Internal review steps are never shown.
- Professors see a **class summary** above the final-grade preview: students, class average, highest and lowest final grade, passed, failed and how many are not complete.

## Midterm submission

A separate track beside the final grade sheet (`grade_sheets.midterm_*`, `grade_midterm_submissions`, `grade_midterm_results`), so final submissions, checksums and releases are unchanged.

1. **Professor:** once the Midterm window has opened, **Submit Midterm** computes the Midterm grade and its grade point from the Midterm assessments only (Finals may still be empty) and saves an immutable snapshot.
2. **Lock:** while the Midterm is submitted, approved or published, its assessments, scores and weights cannot change (enforced in `GradingService::assertOpen`, which every edit path uses). The final grade therefore uses exactly the Midterm grade Students were shown.
3. **Registrar/Admin** (Grade Approval tab, **Midterm grades** panel, step-up required): approve, return with a reason (unlocks the Midterm for correction and resubmission), then **Publish now** or schedule a date and time. Scheduled Midterms are published by `php artisan grading:release-due`, the same scheduled command as final releases.
4. **Students** see a published Midterm grade and grade point beside subjects whose final grades are not yet published. Unpublished Midterms are never shown.
5. Midterm actions are only possible before the final sheet is submitted; after that, the final submission (which contains the Midterm) is the official record.

Migrations: `2026_12_07_000004_add_midterm_grade_submission` (additive). Take a backup before applying it to a persistent database.
