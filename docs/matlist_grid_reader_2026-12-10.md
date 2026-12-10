# Scanned Material List reader (1)+(2) — report 2026-12-10

Branch `wip-matlist-reader` (worktree `_workspace/exam`). Background and causes: `docs/matlist_reader_cause_2026-12-10.md`.
The coordinator's binding conditions are listed in §6, each with its result.

## 1. What changed

| File | Change |
|---|---|
| `scripts/extract_pdf.py` | **(1)** A scanned page is a page where one image covers ≥ 90% of it (`page_is_scan`). The scanner's text layer is kept as is. Then **(2)** a cell-by-cell reader for the form (`matlist_grid_rows`) appends a `--- MATERIAL LIST GRID (cells) ---` block of `MLGRID\|sn\|code\|group\|unit\|planned\|actual\|balance` lines, «?» = not read. The block is appended only when the page is that form (see the steps below). |
| `src/PackageMaterialList.php` | `parse()` reads the page's text cells first (a digital page keeps its reading as it was). The grid is read only when the text gives no list. `gridRows` and `takeGrid` refuse any page with a row that fails a check (see below). |
| `tests/team/rules.php` | R-2f … R-2r: 13 new tests on the grid block. |

Reader steps (Python):
1. Page size: A4 or A3 only.
2. A cheap first look at 72 dpi (0.06 s a page): the form's 9 column lines with the description column widest.
3. Deskew (±2°).
4. Columns and rows.
5. The titles over the three quantity columns must read Balance / Actual / Planned.
6. Each cell is read digits-only by Tesseract under 5 variants (`_wh_tsv` / `_wh_runs` from the warehouse reader, no new OCR path), and a strict majority must agree.
7. Every digit's width must fit its glyph: a «1» narrow, any other digit wide.
8. A row of the table that can't be read whole (faint S/N, a cell with faint ink, the table continuing below the last row read) is printed as «?»; it is not dropped.

Page acceptance rules (PHP):

| Rule | Detail |
|---|---|
| Every cell read | No «?» in any row |
| Arithmetic | Balance = Planned − Actual on every row |
| S/N run | Continuous: 1, 2, 3 … |
| Continuation page | Accepted only right after the page it continues |
| Whole numbers | 0 fractions in 242 golden figures, so a «.» means a separator read wrong |
| Code in the catalog | `MaterialCatalog::lookup` |
| One list page unreadable | No page of that list is used. The order falls back to «no list» (V-48), not «missing». |

## 2. Development (the 11 scanned dev packages only; held-out not used)

| Measure | Result |
|---|---|
| Pages with a complete list (full chain extract_pdf → PackageMaterialList) | **5 of 11** (252109093 · 252109352 · 262005827 · 262008879 · 262012833) |
| Rows taken | 14: 14 correct, **0 wrong** |
| Remaining 6 pages | Marked «unreadable» (at least one «?» cell) → fall back to the old path (no list + V-48), nothing filled in |
| Reader alone (row by row) | 50 of 74 rows complete and correct, 0 wrong |
| Before this branch | 0 of 11 (the scan was never read) |

## 3. Held-out (measured once on frozen code; not tuned afterwards)

Code frozen before the run (sha1 of `extract_pdf.py` / `PackageMaterialList.php` / `MaterialCatalog.php` checked after it: identical). The number is reported as it came out; nothing was changed afterwards.

| Package | Golden rows | Result |
|---|---|---|
| 252008244 | 1 | read: 1 correct |
| 262004163 | 1 | read: 1 correct |
| 262005318 | 1 | read: 1 correct |
| 252119001 | 1 | unreadable (one «?» cell) → no list + V-48 |
| 262005849 | 10 | unreadable (2 rows with «?») → no list + V-48 |
| 262006330 | 9 | unreadable (2 rows with «?») → no list + V-48 |
| 252087748 | 9 | form not recognised (no grid block) → no list + V-48 |
| **Total** | **32** | **3 of 7 packages read; 3 rows, 3 correct, 0 wrong**; 4 fall back to the old path |

Same picture as development: what is taken is correct (0 wrong in 17 rows across dev and held-out). Coverage is limited to short lists; the long (9–17 row) lists still fall back to «no list».

## 4. No regression (condition 3)

- **Byte comparison** of `extract_pdf.py` output, old vs new, on 73 documents × 2 modes (default and `--warehouse-grid`). The sample: all live attachments in `storage/uploads` (certificates, UDS, warehouse statements, sketches, lab), the reader fixtures, and the 16 non-held-out golden packages.

  | Outcome | Count |
  |---|---|
  | Byte-identical | 135 |
  | Different only by the appended grid block | 11 (exactly the 11 dev list pages) |
  | Any other difference | **0** |

- **All other OcrService parsers** on the old text vs the new: 1,158 results identical, 0 changed. Parsers covered: detectEntities, YSMS0H9, warehouse, lab visual, lab certificate, Balady, package BOQ. Only `PackageMaterialList::parse` changed, on the 11 pages.
- **The 5 digital packages:** identical before and after (5 of 5 read, 12 of 12 golden rows correct).
- **Tests:**
  - `tests/team/rules.php` R-2a … R-2r, R-3, R-4: all pass (own DB `mipro_test_exam`).
  - Full `run_tests.ps1`: **not run on this branch.** At the coordinator's request, no full run on mipro_test / mipro_preapply until b20 / b22 are deployed. It runs with the executor at merge.
  - An earlier full run (12:08, before the final fixes) passed the acceptance suite 17/17. It stopped at one environment check: `storage/reports/daily_brief_latest.json` is missing from a fresh worktree. That isn't this code.

## 5. Time

| Document | Before | After |
|---|---|---|
| Package 252062016 (79 scanned pages, a 17-row list) | 0.8 s | 33 s |
| Package 252109093 (a 10-row list) | 0.5 s | 18 s |
| A non-list upload (11 pages, OCR) | 57 s | about 60 s (the reader adds 3 s) |

- Page that isn't the form: 0.06 s (the first look).
- List page: 3–5 s for one row, 15–30 s for 10–17 rows.
- `OcrService::runCli` has no timeout. That predates this branch and is outside these files, a separate task: each Tesseract call has its own 60 s limit.

## 6. The coordinator's conditions

| # | Condition | Result |
|---|---|---|
| 1 | Held-out clean | Development and every threshold used the 11 only. Held-out measured once, §3. |
| 2 | Fixed thresholds with their source, no special case | Named constants `ML_*` in `extract_pdf.py`, each with a comment on its source. No order number in the logic. |
| 3 | No regression | §4 |
| 4 | Reuse | `_wh_runs` / `_wh_tsv` / `find_tesseract`. No new OCR path. |
| 5 | Balance = Planned − Actual, unread row = «unreadable» | `gridRows`. No guessing and no filling. |
| 6 | Gemini | Not in this branch |

## 7. Reviews

- **First review:** 4 HIGH (unchecked code, silently dropped row, partial list, time) and 6 MEDIUM. All fixed.
- **Second review:**
  - 1 HIGH (a code misread 6 instead of 8 — 8372001 read as 6372001 — passing every check). Fixed: the code must be in the catalog. All 86 codes of the 16 dev / digital packages are in it.
  - LOWs fixed: a continuation page directly after the one it continues; 7 of 9 lines enough to say "the table continues".

Known limits (documented in the code):
- **Balance = 0:** the check only proves Planned = Actual. The per-digit width check is what covers this case.
- **An unrecognised continuation page:** if it produces no block at all, the first page is taken alone. A page starting past S/N 1 is still refused.
- **Images uploaded directly (png/jpg):** they don't go through the grid reader.
