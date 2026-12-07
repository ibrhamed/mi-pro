# RN-061 — The official output frames are the review screens (owner decision, 2026-12-07 11:30)

**Owner's words:** «انا عايز النماذج دي والفريمات دي المخرجات وعايزها تكون في النظام عشان وانا براجع تكون هي الجداول والفريمات اللي بشوفها واراجع منها وعليها»

**Decision:** in the order screen (/orders/{id}), review happens **on the official output frames themselves**, not on internal tables.
What the owner sees, edits and approves is the same frame that goes to the consultant. There is no separate review screen and no separate output screen.

**Priority:** top, before anything else in the UI queue (ahead of RN-056 item 0 in TRACK_B_QUEUE, and part of it).
**Executor:**
- track-ui (Antigravity, D:\mi-pro\_workspace\ui) builds it.
- Ultra merges it through batch 2.
- If Antigravity is unavailable, Ultra builds it directly.

## Reference (binding for form and column order)
`docs/reviewer/ref/rn061/`, from the owner's real forms for order 252042997:
1. `frame_works_252042997.png` — المقايسة الفعلية — موازنة الاعمال
2. `frame_materials_252042997.png` — قائمة المواد (Material List) — موازنة المواد
3. `frame_excavation_252042997.png` — نموذج أعمال الحفريات / حساب الكميات

The same frames are in the HORUS MASTER sheet (read only):
- tab «المقايسة»
- «مسودة - موازنة المواد»
- «مسودة - نموذج حساب الكميات 2026»
- «مسودة - شهادة المقايسة»
- «📑 نموذج 155 وموازنة الاستشاري»

Working prototype of all five frames: artifact Pcqns1PtGfbNBFsFtT21Fz, screen «المقايسة», tabs.

## 1) Frames as tabs inside the order screen (in this order)
| Tab | Frame | Editable during review |
|---|---|---|
| المقايسة | Works balance | Executed qty (click on cell). Price and description are not editable; they come from the contract price list |
| موازنة المواد | Material List | Executed qty (EXEC) and note. ISSUED comes from SAP/the order sheet and is not editable by hand |
| الحفريات | Excavation form | Every row: street layer, soil type, LV/MV cable counts, length, tiles/curbs, milling, street width |
| شهادة المقايسة | Completion certificate | Fields from the status file; a missing field shows «—» and is never filled by guessing |
| نموذج 155 | Contractor completion declaration + consultant balance (①②③ + 155 checklist) | Applies / not applicable only |

## 2) Shared frame header (same as the image)
- Top grid, four boxes:
  - SEC logo
  - Alsahly logo
  - Western Operation Area / Jeddah Electricity Administration / Projects Department
  - القطاع: الغربي / الاداره: جده / form type
- Contractor bar: «المقاول مؤسسة السهلي للمقاولات»
- Field grid:
  - Left column: اسم المشروع، رقم امر العمل `type - WO`، الاستشاري
  - Middle column: Project No.، Work Order No.، تاريخ التسليم للاستشاري، الحالة
  - Right column: Location، Contract
- Navy title bar (#1F3864) with the frame name in the middle.
- Footer: Alsahly stamp + «اسم الاستشاري وتوقيعه» + «ختم الاستشاري».
- Logos are files in `public/assets/brand/` uploaded by the owner. Until then, the placeholder box says «شعار».

## 3) Columns (binding, same order and names, Arabic + English)
- **المقايسة:**
  - Columns: م S/N | البند | الوصف DESCRIPTION | الكمية المنفذة QUANTITY | الوحدة UNIT | سعر الوحدة UNIT COST | سعر الوحدة للاستشاري | سعر مقاول العقد الموحد | سعر الاستشاري
  - Then a «الاجمالي» row.
  - Consultant price = the contract's price-list rule (12% for 2021 per the sheet); never a hard-coded number.
- **موازنة المواد:**
  - Columns: م S/N | كود المادة ITEM NO. | كود المجموعة GROUP CODE | الوصف DESCRIPTION | الوحدة UNIT | الكمية المخططة PLANNED | كمية المستودع ISSUED | الكمية المنفذة EXEC. | الفارق VAR.
  - VAR = EXEC − (ISSUED if present, otherwise PLANNED).
  - Positive: green #C6EFCE / #006100. Negative: red #FFC7CE / #9C0006.
- **الحفريات:**
  - Peach header #F8CBAD, three rows:
    - طبقة الشارع | نوع التربة | طول الحفرية وعدد الكابلات (جهد منخفض: العمق، عدد الكابلات / جهد متوسط: العمق، عدد الكابلات / الطول) | البلاط والإعدادات الأخرى (النوع، العرض) | بردورات الأرصفة | استخدام الفرادة | عرض الشارع المصان
  - Below it, the «حفريات دقيقة» section and the «ابعاد مربع اللحام» section, same as the image.
  - Default depth 0.65 for LV and 0.80 for MV.

## 4) Data source (nothing new; wiring existing data)
- **المقايسة:** the order's BOQ lines (the same source as /orders/{id}/export/print).
- **المواد:**
  - ISSUED/PLANNED: the order's materials table (the same as the second table in export/print).
  - EXEC: the reader (horus-asbuilt-review/1) when available; otherwise empty, with the label «لم يُقرأ».
- **الحفريات:** sections from the drawing reader (per section: LV/MV count, length); otherwise from the stored quantities form.
- **Live recalculation:** editing any cell in the حفريات frame recalculates the related المقايسة lines (excavation, cable, extra cubic metres) on the spot, using the same calculation engine. No second copy of the logic (DRY).

## 5) Mandatory auto-review markers on the frame itself (RN-044)
Each cell can carry a colour plus a short line below it:
- **Amber:** suggestion needing a decision.
- **Red:** blocking.
- **Blue:** needs review.

First checks, all real cases from order 252042997:
1. **Excavation length vs BOQ:**
   - Σ length in the حفريات frame ≠ Σ excavation lines in المقايسة by more than 2% → blue.
   - 252042997: 7,975 m vs 6,120.5 m.
2. **Executed cable vs BOQ cable item:**
   - EXEC 8114004 in المواد vs line 304010202 → blue.
   - 252042997: 8,447 vs 6,136.
3. **Milling/asphalt with no basis in the excavation frame:**
   - Lines 306010004/306010001 exist, but every excavation row is «ترابي» and «استخدام الفرادة» is empty → amber, decision required.
   - Implied width = area ÷ length; above 3 m → amber with the number.
   - 252042997: 44,155.8 m² ÷ 6,118.5 = 7.2 m, worth 3,797,398.80.
4. **Order marked «جاهزة للاعتماد» with zero lines** → red (4 orders on the live site now).
5. **Line present in the HORUS sheet and missing from the site, or the reverse** → blue.
   - 252042997: 301010308, 13.49 SAR.

## 6) Approval and output
- The «اعتمد» button sits under the frames. It is disabled while any red marker or open decision remains.
- Approval freezes a copy (snapshot) of the five frames, and that same copy is the export:
  - PDF and XLSX in the same frame layout (A4 landscape, header repeated on each page).
  - What is printed = what was reviewed, cell for cell.
- A frame changed after approval needs a new version (v2) and logs who changed what and when (`سجل التعديلات`).

## 7) Acceptance (by running, not by description)
- Order 262089911:
  - The المقايسة tab shows 28 lines; total 944,025.06, consultant 65,685.96 (before any correction).
  - The المواد tab shows 30 materials.
  - The الحفريات tab shows the sections.
- Order 252042997:
  - المقايسة: 10 lines, total 4,573,114.02.
  - Check 3 fires (amber, 7.2 m); checks 1 and 2 fire (blue).
  - The PDF export matches frame 1's layout in the image.
- Editing a length in الحفريات → the related المقايسة line changes on screen and the readiness percentage changes.
- No change to the numbers of an approved order (RN-050), and no write to the HORUS sheet.
- Screenshots of the three frames for 262089911 and 252042997 into `docs/reviewer/evidence/rn061/`.

## Out of scope
- Writing to the HORUS MASTER sheet.
- Changing pricing rules.
- Applying any correction to the numbers. That stays in its own batches and gates (RN-048/060).
