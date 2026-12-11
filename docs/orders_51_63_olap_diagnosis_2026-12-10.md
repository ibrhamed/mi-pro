# Orders #51 and #63: why the BOQ is above the OLAP labour cost (2026-12-10)

This was a read-only check. It ran SELECT queries on `mi_pro`, and on `mipro_preapply` and `mipro_wt_p1` for the state after migration 072. It also rendered the PDFs with pymupdf. Nothing was written except this file.

## 0. What OLAP `labor_cost` is (checked before drawing any conclusion)

- `olap_work_orders.labor_cost` comes from the SEC column «تكلفة العمالة». In the review report, `total_cost = labor_cost + materials_issued + materials_unissued + indirect_cost`:
  - 51/802: 21,998 + 10,780.74 + 0 + 7,094.79 = 39,873.53
  - 63/802: 735 + 1,148 + 0 + 434 = 2,317
  
  So labour **excludes the SEC-supplied materials and the indirect cost**. It covers the whole contractor works value: excavation, reinstatement, cable laying, terminations, tests. When a certificate exists, the labour cost equals the certificate amount (`docs/olap_certificates_profile_2026-12-09.md` §2: 20,071 jobs are exactly equal).
- Neither order has a certificate. Both have `disbursement_status` = «لم تصرف» and `certificate_amount` = NULL, and the HORUS unified report labels the 21,998 as «Value - شهادة إن وجدت وإلا تقدير». So **for both orders the OLAP figure is the SEC design-time estimate, not an executed value**.
- **No item family of these BOQs is outside OLAP.** Every active line is a contractor works item (301 excavation, 306 reinstatement). Neither order has a material, lab or permit line, so the gap cannot be explained by OLAP excluding a family.

## 1. Order #51: WO 262076513 (wo_type 802, contract 4400023690, 2026 prices)

**OLAP:** this WO number has two jobs: **801** «تركيب عداد ايصال سريع» with labour 4,835.00, and **802** «تمديد شبكة ارضية VL ايصال سريع» with labour 21,998.00. Both are «تم تسليم المقاول ولم يتم الاستلام». The +138.7% figure is measured against 802 only. Against 801 + 802 = 26,833.00 the gap is **+95.7%**.

**Documents:**
- Doc 11 is `L.T-262076513.pdf` (1 page, vector). It is the same file as `OneDrive\Alsahly\AS-BUILT\L.T-262076513.pdf`: sha256 `e52b5e9c…` is identical.
- No folder under `مساحة العمل HORUS` is named for this WO.
- The only other source is the UDS archive `sites/asbuilt-route-review/public/material-archive/262076513.json` (screens YSMS0B5 and YSMS0H9).

**What the as-built sketch says (doc 11, p1, read from the page image):**
- **Segment labels:** 6.5AS + 79.0AS + 126.2AS + 101.3AS + 3.5AS = **316.5 AS**, plus 2.5NG. There are side notes «1.0 صبه», «1.5 فك وتركيب» and «5.5 سراميك», and crossings 6X1P, 6X1P and 6X2P. The end point is S/26092.
- **Table «حفرية»:** أسفلت 316.5 · ترابي 2.5 · فك وتركيب 1.5 · سراميك 5.5 · صبه 1 · سحب «….» → total **327 m**.
- **Table «تمديد», 300LT column:** 332 · 327 · 5. That is 327 m laid plus the 5 m allowance. 327 m of cable equals the 327 m excavation total, so the route carries **one LV cable**.
- **Table «مواسير»:** 4 بوصة **24 م**. This matches the crossings: 6 + 6 + 2×6.

| id | code | item | qty | price | total | source / source_ref | evidence | class | recommendation |
|---:|---|---|---:|---:|---:|---|---|---|---|
| 112 | 301010107 | LV excavation, asphalt, new backfill, 1–3 cables | 316.5 | 103.00 | 32,599.50 | rules R-04, trench row 28 | Doc 11 p1: AS labels sum to 316.5, and table «أسفلت 316.5 م». LV from the drawing name «L.T-» and the 300LT column, 1 cable from the 327 = 327 match. The asphalt main/sub surface maps to 107 in `TrenchCalcEngine.php:1938-1939`. | **Document-backed** | **Keep** |
| 113 | 306010001 | Asphalt reinstatement, main/sub | 126.6 | 156.00 | 19,749.60 | rules R-06, trench row 28 | 0.4 × 316.5. The 0.4 m width for 1–3 LV cables comes from §9-1 (`TrenchCalcEngine.php:1115-1121`) and R-06 (`:1987-1989`). | **Engine-derived, traceable** | **Keep** |
| 114 | 301010101 | LV excavation, earth, excavation spoil, 1–3 cables | 2.5 | 65.00 | 162.50 | rules R-04, trench row 29 | Doc 11 p1: «2.5NG» and table «ترابي 2.5 م» | **Document-backed** | **Keep** |
| | | **Total** | | | **52,511.60** | | | | |

**Live and post-072 states are the same:** `mipro_preapply` and `mipro_wt_p1` show the same three lines and 52,511.60.

**Where the excess comes from:**
1. **No line is unsourced.** The whole 30,513.60 above 21,998 comes from two document-backed or traceable lines: 112 (asphalt excavation, 62%) and 113 (asphalt reinstatement, 38%).
2. **The as-built route is about 1.6× longer than the SEC design.**
   - UDS (YSMS0B5/YSMS0H9, type 802) shows cable 08111007 (4C 300 mm² AL) with estimated = issued = **202 m**.
   - The as-built shows 327 m laid (332 with the allowance) and 319 m of trench in the BOQ, 327 m on the drawing.
   - OLAP 21,998 ÷ 202 m = 108.9 SAR/m, which is within the peer range (§3). The BOQ rate of 164.6 SAR/m is the same as the peers (157–165).
   - So the engine prices #51 like every other order. **The estimate was sized for a route of about 200 m, not 319–327 m.**
3. **Two official references conflict (owner decision).** UDS shows **202 m issued** for 802, but the as-built shows **327 m of 300LT laid**. That leaves 125 m of cable with no visible issue. The 801 job on the same WO has 19,371.41 SAR of issued materials that no available document itemises, and no 801 UDS screen exists. Do not guess which side is right.
4. **The gap will grow, not shrink.** The sketch states work that the BOQ does not contain yet:
   - excavation in the other surfaces: 1.5 + 5.5 + 1.0 = 8 m (V-46 asks for re-extraction)
   - 4" pipes, 24 m
   - cable laying, 300LT, 327 m
   - terminations (the count is not on the drawing)
   - the 801 meter work (no document in MI PRO)
5. **Pending R-07 risk.**
   - After 072, row 28 is marked «[نوع الشارع معلّق]», so no milling is added.
   - Choosing «رئيسي/فرعي» adds 306010004 (1 − 0.4) × 316.5 = 189.9 m² = **+22,408.20**, making the total 74,919.80, or +240.6% over 21,998.
   - Choosing «مصان» at 2 m adds +48,108.00 (`migration072_mipro_preapply_apply.md`, row 51).
   - On **live `mi_pro`** the row-28 note does not have the pending marker yet, so `streetClassSource()` returns `row` and `isMain` is true. A re-derive on live **before 072 is applied** would add the 22,408.20 milling automatically.

## 2. Order #63: WO 262098372 (wo_type 802, contract 4400023690, 2026 prices)

**OLAP:** a single job, 802 with labour 735.00, «تم تسليم المقاول ولم يتم الاستلام».

**Documents:**
- Doc 23 is `L.T-262098372.pdf` (1 page, vector). It is identical to `OneDrive\Alsahly\AS-BUILT\L.T-262098372.pdf` (sha256 `fc4fab10…`).
- The UDS archive `material-archive/262098372.json` shows cable 08111007 (300 mm²) with estimated = issued = **20 m**.
- No HORUS folder exists for this WO.

**What the sketch says (doc 23, p1, read from the page image):**
- **Labels:** 1.5AS + 1.5AS + 2.2AS = **5.2 AS**, and 1.8T + 2.0T = **3.8 T**. The end point is S/37680.
- **Table «حفرية»:** أسفلت 5.2 · بلاط 3.8 → 9 m.
- **Table «تمديد», 300LT column:** 14 · 9 · 5. That is 9 m laid plus 5, so **one LV cable** over the 9 m trench.
- **Pipes:** none.

| id (live) | code (live → post-072) | item | qty | price live → post-072 | total live → post-072 | source | evidence | class | recommendation |
|---:|---|---|---:|---:|---:|---|---|---|---|
| 152 | 301010213 → **301010107** | Excavation, asphalt, new backfill, 1 cable | 5.2 | 99 → 103 | 514.80 → **535.60** | R-04, row 50 | Doc 23 p1: AS labels sum to 5.2, and table «أسفلت 5.2 م». Live uses an **MV item**: the row note says «افتراضي MV=1 (لم تُرصد رموز 9X/6X)». The drawing is «L.T-» with 300LT. | Length is document-backed. The **voltage was a default, not a source.** | **Keep the length. The item becomes LV via the engine (072).** Do not hand-patch. |
| 153 | 306010001 | Asphalt reinstatement | 2.08 | 156 | 324.48 | R-06, row 50 | 0.4 × 5.2 (§9-1 width, R-06) | **Engine-derived, traceable** | **Keep** |
| 154 | 301010201 → **301010101** | Excavation, earth (tile row), 1 cable | 3.8 | 66 → 65 | 250.80 → **247.00** | R-04, row 51 | Doc 23 p1: 2.0T + 1.8T, and table «بلاط 3.8 م». MV default on live, as for line 152. | Length is document-backed, the voltage was a default | **Keep the length, LV via 072** |
| (155) | 306020003 | Concrete tile reinstatement 0.6 × 3.8 | 2.28 | 91 | (207.48) | R-11 | Archived by 066: the official model bills tiles only on a row whose soil is «باستخدام نواتج الحفريه». The drawing states no soil (T-06). | Already archived | Leave archived. The soil needs an owner or site answer. |
| (156) | 306020012 | Curbs 3.8 m | 3.8 | 47 | (178.60) | R-11 | The curbs flag is the migration 045 default and is not on the drawing | Already archived (unsourced) | Leave archived |
| | | **Total** | | | **1,090.08 live → 1,107.08 post-072** | | | | |

The two percentages come from these totals:
- Live: 1,090.08 ÷ 735 = **+48.3%**.
- Post-072 (`mipro_preapply` and `mipro_wt_p1`, lines 3469–3471 / 3514–3516): 1,107.08 = **+50.6%**. This is the figure in the brief.
- The MV→LV fix itself adds 17.00 (+20.80 − 3.80). It is not the cause of the gap.

**Where the excess comes from:**
1. **No line is unsourced.** The 5.2 m asphalt crossing alone costs 535.60 + 324.48 = **860.08**, which is already above the 735 estimate.
2. **The SEC estimate is the outlier.** 735 ÷ 20 m of planned cable = **36.75 SAR/m**, the lowest rate among the peers (§3). It is below every excavation item: 65 for earth and 103 for asphalt per metre, before reinstatement. The as-built is *shorter* than the design (9 m trench, 14 m cable, against 20 m), so the length did not grow. **The estimate evidently did not price an asphalt crossing with reinstatement.** What it did price cannot be known without the SEC estimate breakdown.
3. **Pending R-07 risk.** Choosing «رئيسي/فرعي» for row 50 adds 3.12 m² × 118 = **+368.16**, making the total 1,475.24 (+100.7%). Choosing «مصان» at 2 m adds +790.40.
4. **Still missing (would increase the total):**
   - cable laying, 300LT, 9 m (14 m with the allowance)
   - terminations (the count is not on the drawing)

## 3. Peer comparison: all 802/402 sketch orders on `mi_pro`

UDS figures come from `material-archive/<wo>.json`, using the balance screen's estimated quantity of the main cable.

| # | WO | type | OLAP labour | UDS est. cable (m) | as-built trench (m) | trench ÷ estimate | OLAP SAR/est. m | BOQ live | BOQ SAR/trench m | BOQ vs OLAP |
|---:|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| **51** | 262076513 | 802 | 21,998 | 202 | 319 | **1.58** | 108.9 | 52,511.60 | 164.6 | **+138.7%** |
| **63** | 262098372 | 802 | 735 | 20 | 9 | 0.45 | **36.8** | 1,090.08 | 121.1 | **+48.3%** |
| 50 | 262075485 | 802 | 390 | 9 | 7 | 0.78 | 43.3 | 462.00 | 66.0 | +18.5% |
| 62 | 262097943 | 802 | 18,140 | 173 | 123.5 | 0.71 | 104.9 | 19,932.90 | 161.4 | +9.9% |
| 58 | 262088399 | 802 | 26,065 | 105 | 116 | 1.10 | 248.2 | 18,627.00 | 160.6 | −28.5% |
| 54 | 262085378 | 802 | 11,954 | 56 | 50.5 | 0.90 | 213.5 | 7,959.90 | 157.6 | −33.4% |
| 61 | 262091405 | 802 | 13,132 | 49 | 47 | 0.96 | 268.0 | 7,375.92 | 156.9 | −43.8% |
| 55 | 262085382 | 802 | 4,422 | 45 | 30 | 0.67 | 98.3 | 1,980.00 | 66.0 | −55.2% |
| 56 | 262085524 | 402 | 26,774 | 105 | 101 | 0.96 | 255.0 | 15,967.50 | 158.1 | −40.4% |

- The BOQ rate per metre of a mostly-asphalt route is uniform at 157–165 SAR/m, and #51 falls inside that band.
- Most peers sit 28–55% below OLAP, because their BOQs do not contain the cable, termination and pipe groups yet.
- The orders above OLAP are #51, #63 and #50. Each one has either an as-built much longer than the UDS estimate (#51) or an estimate under about 45 SAR/m (#63, #50).

## 4. Conclusion and per-line action

| Order | Line | Action |
|---|---|---|
| 51 | 112, 113, 114 | **Keep, with their sources** (doc 11 p1 and the R-04/R-06 rules). Nothing is an archive candidate. |
| 63 | 152, 154 | **Keep the lengths** (doc 23 p1). The item changes MV → LV through the engine: migration 072 on `mi_pro`. Do not hand-edit. |
| 63 | 153 | **Keep** (R-06 traceable) |
| 63 | (155, 156) | Already archived by 066. Leave them archived. |

**Cause:** in both orders the gap above OLAP is **not caused by unsourced lines**. OLAP `labor_cost` is the SEC pre-certificate *estimate*:
- **#51:** the as-built route (316.5 m asphalt, 327 m cable) is 1.6× the design (202 m of cable estimated and issued). Only 802 is used as the basis; the basis with 801 is 26,833 (+95.7%).
- **#63:** the 735 estimate (36.75 SAR/m) cannot cover even the 5.2 m asphalt crossing (860.08).

**Owner documents and decisions needed:**
1. #51: two official references conflict. UDS shows 202 m of 300 mm² issued, but the as-built shows 327 m laid. The owner needs to provide the 801 UDS screen, or any other issue that covers the extra 125 m.
2. #51 and #63: the SEC estimate breakdown (المقايسة التقديرية) behind 21,998 and 735, if the owner wants the OLAP figure explained line by line.
3. #51 and #63: the street class for rows 28 and 50 (D-18). Choosing «رئيسي/فرعي» raises #51 to 74,919.80 and #63 to 1,475.24.
4. #51: the comparison basis, 802 alone or 801 + 802, since MI PRO holds one record for both jobs.

**Engine note (not an order patch):** on live `mi_pro`, row 28 (#51) and row 50 (#63) do not have the «[نوع الشارع معلّق]» marker yet. Apply 072 before any re-derive, or R-07 will add milling with no source.
