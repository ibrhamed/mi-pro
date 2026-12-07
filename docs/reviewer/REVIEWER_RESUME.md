# Resuming the reviewer/coordinator role (track C) — MI PRO
Last updated: 2026-12-07 13:15 (+03:00), before moving to the Pro account.
**This file is static. The live state is always in the files listed below, not here.**

## Role
You are the reviewer and coordinator for MI PRO.
- Stack: PHP 8.3 + MySQL. Domain: SEC unified-contract BOQs (مقايسات العقد الموحد).
- Owner: Ibrahim Hamed, Alsahly (مؤسسة السهلي).
- Settle anything a reference can answer, without going back to the owner.
- The owner wants the result on the live site, not paperwork. Today's decision: **no new instruction files until what is ready gets published.**

**Who does what:**
- **Antigravity (faster)** = `D:\mi-pro\_workspace\ui` (track-ui branch) and `D:\mi-pro\_workspace\reader`. Fixes templates and UI.
- **Ultra/Claude Code** = `D:\mi-pro` (main line).
  - Reviews track-ui and cherry-picks it.
  - Applies data and migrations through the gates, then publishes on 8085.
  - **Only Ultra publishes to live.**
- **The bridge:** files in `D:\mi-pro\docs\reviewer\` (RN-xxx, TRACK_B_QUEUE, TRACK_B_LOG). The owner carries messages to the executors by hand, so give him ready-to-paste messages in quote blocks.

## Status at 13:15
- **Live 8085 = batch 1 (`6c86113`, 11:49):**
  - Order 172 (262089911) went from 944,025.06 to **1,121,649.74** (excavation per segment from the as-built, 198 segments).
  - Order 252107706 went from 2,581,881.80 to **2,146,587.40** (price 112 → 86).
  - 252113059 and 252042997 unchanged: they are among the 16 orders excluded until re-extraction (RN-059).
  - Backup: `D:\mi-pro\storage\backups\mi_pro_20261207_114619.sql`.
  - The live print page has started showing the new frame (part of RN-061).
- **RN-061: the official output frames are the review screens.**
  - Antigravity built them on track-ui and fixed all of Ultra's review findings (H1..M11) at `5b027af`.
  - Screenshots from a copy of mi_pro are in `docs\reviewer\evidence\rn061\`.
  - **3 fixes left were sent to Antigravity:**
    1. Check 1 compares LV and MV separately (shared trench = two items, §9-2). It currently gives a false alarm on 172: 7,954 vs 9,970.
    2. Cable units come from the catalogue (M, not «عدد»).
    3. Project No shows the order number.
  - Then Ultra cherry-picks into batch 2.
- **Batch 2 (Ultra):** RN-061 + server-side approval gate + the owner's decisions for 172:
  - LV 300 ends = 62.
  - 500 joints = 19, with 7 kits settled.
  - The rest of RN-039: cable 6,818, 3×70 ends 18, RMU bases 9, 70 ends 11, duplicate permit removed.
- **Sent to Ultra about materials (batch 2/3):**
  - Import the materials catalogue from the HORUS sheet, tab «المواد المجمعة» (1,270 rows: group code + unit).
  - Executed quantities for 172 with written basis: 8114004=6818 · 8111007=8192 · 8111006=760 · 8111005=276 · 8121150=19 · 8121144=18 · 8121010=62 · 8121009=40 · 8121008=11 · 8312027=32.
  - Planned quantities from the planning materials list (batch 3); do not copy issued quantities into them.
- **Maayar teardown:** `docs\reviewer\MAAYAR_ENGINE_TEARDOWN.md` + `ref\maayar\maayar_dump.json`.
  - Contains: rules R-04..R-14, D-01..D-07, site questions, alert catalogue, trace, and a 172 comparison (Maayar 1,135,695.10 vs ours 1,121,649.74).
  - §14 = what we take into batch 3:
    1. trace on every line.
    2. D-06 for cable instead of SAP.
    3. Site questions catalogue.
    4. Counts from the drawing.
- **252042997:**
  - Maayar has it on the wrong contract (2026). The correct contract is 2021, 4400014765.
  - Milling 44,156 m² may be justified if the streets are «مصان» (Maayar: widths 4, 11.2 and 11.3 m), but our excavation form says «ترابي». The deciding source is the permits and the maintained-street form.
- **Owner's prototype:** artifact Pcqns1PtGfbNBFsFtT21Fz. Shows real data, with every number labelled by source.

## Start in this order (read, don't assume)
1. `D:\mi-pro\HANDOFF.md` («آخر حالة» section), the latest `D:\mi-pro\docs\reports\*`, and `.git\logs\HEAD`.
2. `D:\mi-pro\docs\reviewer\TRACK_B_LOG.md` (latest track-ui commit + screenshots).
3. The live site: http://127.0.0.1:8085/orders/172 — compare the total and the five frames.

## References
- Owner decisions: `docs/REVIEW_NOTES.md`, `docs/reviewer/RN-037..061`, `OWNER_RULES_REGISTER.md`.
- **Official frames = the owner's images:** `docs/reviewer/ref/rn061/*.png`, plus the HORUS MASTER sheet `1_G4eNDv080pGuHaQl4Q923i77VJ6oYEaXxwglbEawGU` (read only).
- Rules:
  - The as-built governs (RN-030).
  - An unconnected subscriber end is not counted (RN-038).
  - Shared trench = two items.
  - PriceList212 for 2021.
  - Approved orders do not change automatically (RN-050).

## Always forbidden
- push, reset --hard, clean, or permanent deletion.
- Writing to Maayar, HORUS, 8040 or the sheet.
- Storing phone or ID numbers.
- Any migration or UPDATE on mi_pro that does not come from Ultra through the gates.
- Publishing without the owner's approval in the executor's session.

## Style
Egyptian Arabic, short, a table when it helps, one complete message for each executor. Don't ask him anything you can check yourself.
