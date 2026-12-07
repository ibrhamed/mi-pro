# Maayar (معيار) teardown: the full engine, data, workflow and outputs, ready for MI PRO

**Date:** 2026-12-07 12:55. **Reviewer:** C. **Method:** read only.
- Maayar's JSON API was read while signed in as the user «alsahli».
- No save, approve or recalculate button was pressed.
- Raw data copy: `docs/reviewer/ref/maayar/maayar_dump.json` (289 KB: reference data, items, materials, 6 orders in full detail, audit log, SAP).
- Complements the UI-level inventory of 2026-12-06 (`Downloads/Maayar Full System Inventory → MI PRO Engineering Requirements.md`). This file covers the engine and data layer underneath.

## 1. Architecture
- Front end: single-page app, one file `app.js` (119 KB, 100 functions). Hash navigation: `#`, `#sap`, `#help`, `#order/{id}`.
- Back end: JSON API. All calculation happens on the server. The page only displays and sends input.
- The order's input is stored as one JSON document (`order.input`). Every request recalculates the BOQ from it and returns `boq`, `checks`, `questions`, `derived`, `materials` and `can_approve`.
- Document reading:
  - AutoCAD PDF: deterministic reading of the file text (`model: قراءة حتمية من نص الملف`, 0 tokens).
  - Scanned documents: `claude-opus-5-5`, marked «تحتاج مراجعة» until the user confirms.

### API endpoints
- `GET /api/me`
- `GET /api/ref (reference data)`
- `GET/POST /api/orders`
- `GET/PUT /api/orders/{id}`
- `POST /api/orders/{id}/recompute`
- `POST /api/orders/{id}/apply-rules (apply rule suggestions)`
- `POST /api/orders/{id}/answer (answer a site question)`
- `POST /api/orders/{id}/resolve (record a decision on an alert)`
- `POST /api/orders/{id}/approve`
- `GET /api/orders/{id}/audit`
- `GET /api/orders/{id}/sap-issues`
- `GET /api/orders/{id}/official.xlsx (official «حساب كميات 2026» form)`
- `GET /api/orders/{id}/export.pdf|xlsx|html`
- `POST /api/intake (drop files/folder; detects order number and type)`
- `POST /api/documents/{id}/extract · GET /api/documents/{id}/file · /page/{n}.png`
- `GET /api/items (contract items) · GET /api/materials (contract materials)`
- `GET /api/sap-issues · /summary (SAP issue report, shared by all orders)`

## 2. Data model (shape of `order`)
```
order: id, work_order, order_type, contract, project, district, station, delivery_date, status(draft|approved), created_at, updated_at
order.input:
  variant            # form version: 2025 | 2026 | 2021-new
  rows[]             # excavation rows: surface, soil, lv, mv, length, source (exact text from the drawing)
  micro[]            # fine excavation (حفريات دقيقة)
  pits[]             # joint pits: surface, soil, type(HT/LT), width, length, maint_width, maint_length
  direct{}           # direct quantities: cable/ends/joints/pipes/HDD (key → number), see §3.4
  site{}             # site question answers: key → {qty, actor, at, text, code}
  derived{}          # counts derived from the drawing (fields/facts/conflicts/mv_feeders/equipment_names)
  manual{}           # manual overrides: key → {qty, actor, at, reason, rule_qty}  ← the rule value is kept next to the decision
order.extra_lines[]  # lines added from site questions: code, qty, note
order.materials[]    # code, desc, unit, planned, actual, issued, returned, actual_basis
order.resolved{}     # decisions on alerts (check key → reason/actor)
boq: contract, contract_label, region, lines[], total, consultant_total, warnings[], rows[] (calculated rows: trench_width, cubic, asphalt_area, milling_area, farada_area)
boq.lines[]: code, desc, unit, qty, price, consultant_price, amount, consultant_amount, origin(حساب|يدوي), note, trace[] {qty, rule, source, detail}
checks[]: level(error|warn), key, title, detail, resolved
questions[]: key, code, kind, field, yesno, text, hint, suggested, answered, qty, by, at
documents[]: filename, sha256, pages, doc_type(asbuilt|materials|other), status, extraction(JSON), meta(model, tokens), reviewed, auto_verified
versions[]: n, actor, at  ·  audit[]: at, actor, action, detail
can_approve, blockers
```
**The key point:** every BOQ line carries a `trace` listing its sources, line by line: which row, which rule, and how much each contributed. That is what lets reviewers trust a number without recalculating it.

## 3. Reference data (`/api/ref`)
- **Contracts:** 4400014765 = العقد الموحد 2021 (4400014765) · 4400023690 = العقد الموحد 2026 (4400023690) · 4400008652 = عقد العدادات (4400008652) — أسعار 2021. Default: 4400014765.
- **Regions per contract:** {"4400014765": ["جدة"], "4400023690": ["مدينة الرياض", "القصيم", "منطقة الرياض", "الخرج", "حائل", "الدوادمي", "جدة", "مكة المكرمة", "المدينة المنورة", "الطائف", "تبوك", "الدمام", "الاحساء", "الشمالية", "الجوف", "الحدود الشمالية"], "4400008652": ["جدة"]}. The 2026 price list varies by region.
- **Form versions:** {"2025": "نموذج 2021 (الجديد للعام 2025)", "2026": "نموذج العقد الموحد 2026", "2021-new": "نموذج 2021 (الجديد)"}
- **Street layers:** إسفلتي مصان · إسفلتي رئيسي / فرعي · إسفلتي ممرات · ترابي · بلاط · صبات
- **Soil types:** عاديه · باستخدام نواتج الحفريه · صخرية · يدوية · صبة خرسانية
- **Valid layer→soil combinations (the input rejects anything else):**
  - إسفلتي رئيسي / فرعي ← عاديه · صخرية · يدوية
  - إسفلتي مصان ← عاديه · صخرية · يدوية
  - إسفلتي ممرات ← باستخدام نواتج الحفريه · صخرية · يدوية
  - ترابي ← باستخدام نواتج الحفريه · صخرية · يدوية
  - بلاط ← باستخدام نواتج الحفريه
  - صبات ← صبة خرسانية
- **Tile types:** توريد وتركيب بلاط أرصفة خرساني · توريد وتركيب بلاط أرصفة سيراميك أوميزايكو · خلع وإعادة تركيب بلاط أرصفة من نوع الانترلوك · توريد وتركيب بلاط أرصفة من نوع الانترلوك · توريد وتركيب بلاط أرصفة رخام أو بلاط نوعية خاصة · بلاط خاص بالمناطق التاريخية والمركزية مقاول امانه

### 3.4 Direct quantity fields → BOQ item (`direct_fields`)
| Key | Item | Unit | Group | Label |
|---|---|---|---|---|
| `crossing_pipe_4in_lv` | 302010001 | M | مواسير التقاطعات | مواسير تقاطعات 4 بوصة (جهد منخفض) |
| `crossing_pipe_6in_mv` | 302010002 | M | مواسير التقاطعات | مواسير تقاطعات 6 بوصة (جهد متوسط) |
| `fiber_pipes` | 701000002 | M | مواسير التقاطعات | مواسير ألياف ضوئية |
| `cable_lift` | 304020001 | M | مواسير التقاطعات | رفع الكيبل وتحويله أو كيبل مؤقت |
| `hdd_1` | 302020001 | M | الحفر الأفقي | حفر أفقي 1 ماسورة |
| `hdd_2` | 302020002 | M | الحفر الأفقي | حفر أفقي 2 ماسورة |
| `hdd_4` | 302020003 | M | الحفر الأفقي | حفر أفقي 4 ماسورة |
| `hdd_6` | 302020004 | M | الحفر الأفقي | حفر أفقي 6 ماسورة |
| `hdd_8` | 302020005 | M | الحفر الأفقي | حفر أفقي 8 ماسورة |
| `hdd_10` | 302020006 | M | الحفر الأفقي | حفر أفقي 10 ماسورة |
| `lv_cable_300` | 304010102 | M | التمديد | تمديد كابل ج.منخفض 300 |
| `lv_cable_185` | 304010101 | M | التمديد | تمديد كابل ج.منخفض 185 |
| `lv_cable_70` | 304010101 | M | التمديد | تمديد كابل ج.منخفض 70 |
| `mv_cable_500` | 304010202 | M | التمديد | تمديد كابل ج.متوسط 500 |
| `mv_cable_300` | 304010202 | M | التمديد | تمديد كابل ج.متوسط 300 |
| `mv_cable_185` | 304010201 | M | التمديد | تمديد كابل ج.متوسط 185 |
| `lv_joint_70` | 305010101 | KIT | اللحامات | لحام ج.منخفض 70 |
| `lv_joint_185` | 305010101 | KIT | اللحامات | لحام ج.منخفض 185 |
| `lv_joint_300` | 305010102 | KIT | اللحامات | لحام ج.منخفض 300 |
| `lv_joint_mixed` | 305010103 | KIT | اللحامات | لحام ج.منخفض كيبلين مختلفي النوع |
| `mv_joint_500` | 305020102 | KIT | اللحامات | لحام ج.متوسط 13.8ك.ف 500 |
| `mv_joint_300` | 305020102 | KIT | اللحامات | لحام ج.متوسط 13.8ك.ف 300 |
| `mv_joint_185` | 305020101 | KIT | اللحامات | لحام ج.متوسط 13.8ك.ف 185 |
| `mv_joint_185_33kv` | 305020103 | KIT | اللحامات | لحام ج.متوسط 33ك.ف 185 |
| `mv_joint_mixed_13kv` | 305020201 | KIT | اللحامات | لحام كيبلين مختلفين 13.8ك.ف |
| `mv_joint_mixed_33kv` | 305020202 | KIT | اللحامات | لحام كيبلين مختلفين 33ك.ف |
| `lv_term_70` | 305010301 | KIT | النهايات | نهاية ج.منخفض 70 |
| `lv_term_185` | 305010301 | KIT | النهايات | نهاية ج.منخفض 185 |
| `lv_term_300` | 305010302 | KIT | النهايات | نهاية ج.منخفض 300 |
| `mv_term_500` | 305020402 | KIT | النهايات | نهاية ج.متوسط 13.8ك.ف 500 |
| `mv_term_300` | 305020402 | KIT | النهايات | نهاية ج.متوسط 13.8ك.ف 300 |
| `mv_term_185` | 305020401 | KIT | النهايات | نهاية ج.متوسط 13.8ك.ف 185 |
| `mv_term_185_33kv` | 305020403 | KIT | النهايات | نهاية ج.متوسط 33ك.ف 185 |
| `reinforced_concrete` | 306020010 | M2 | بنود الإعادة | صبة خرسانية مسلحة |
Several keys map to the same item: cable 70 and cable 185 both go to 304010101; MV 500 and 300 both go to 304010202.

## 4. Calculation rules (R-xx), from the `trace` of the real lines
| Rule | What it does | Formula (as it appears in trace) |
|---|---|---|
| R-04 | Linear excavation per row | item = f(layer, soil, voltage, cable count) × row length. Example: «ترابي / باستخدام نواتج الحفريه — منخفض (3 كابل) × 201م» → 301010101 |
| R-05 | Cubic excavation, more than 4 LV cables | (lv − 4) × 0.065 × length m³ → 301010301. Example: lv=5, L=81 → 5.265 |
| R-06 | Re-asphalting | trench width × length → 306010001 |
| R-07 | Milling and re-asphalting | maintained street: (street width − trench width) × length; main/sub street: (1.0 − trench width) × length → 306010004 |
| R-09 | Extra percentage for paved/tiled excavation | length × base item price → 301010308 (unit %, price 0.07) |
| R-11 | Tiles and curbs | tile width × length → 30602000x per tile type; curbs → 306020012 |
| R-13 | Joint pits | depth 0.8 × width × length → 301010301 (earth) / 301010304 (asphalt) |
| R-14 | Direct quantities | the `direct` field value → its item per §3.4 |

### Trench width (lv, mv) → m, extracted from the calculated rows
| LV cables \ MV cables | 0 | 1 | 2 | 3 |
|---|---|---|---|---|
| 0 |  | 0.4 | 0.6 | 0.9 |
| 1 | 0.4 | 0.8 | 1 |  |
| 2 | 0.4 | 0.8 | 1 |  |
| 3 | 0.4 | 0.8 | 1 |  |
| 4 | 0.5 | 0.9 | 1.1 |  |
| 5 | 0.6 |  | 1.2 |  |
| 6 |  |  |  |  |
| 7 | 0.8 |  | 1.4 |  |
(Empty cell = not in the data. The full table is in the contract's «حساب كميات» form, sheet «قاعدة الكميات». It must match what MI PRO already uses: the RN-061 W table.)

## 5. Drawing derivation rules (D-xx)
They convert what is drawn into quantities, each with a written basis:
| Rule | What it does | Example from 262089911 |
|---|---|---|
| D-01 | Number of feeders per LV size | 70: 11 «70ml» marks on the drawing; 185: 20 «185ml» marks; 300: 32 = cabinet count from the materials balance |
| D-02 | LV ends = feeders × 2 | 70: 22 (manual override → 11 with reason «المشترك غير موصّل»), 185: 40, 300: 64 |
| D-03 | MV 500 joints = SP points in the drawing table | 19 (conflict: the balance has 26 kits → alert, not a silent replacement) |
| D-04 | MV 500 ends = end kits in the materials balance | 18 |
| D-05 | Cable route (review only) | does not change quantities |
| D-06 | Cable laying = Σ(row length × cable count) + allowances; compared against the drawing table | LV joint allowance 5 m per feeder; MV allowance 2 m per joint + 3 m per end; if the difference is within ±3% the drawing table governs, otherwise an alert. 300: 7,948 + 160 = 8,108 ≈ 8,192 (table) → 8,192 |
| D-07 | Cable tests = number of connected 500 runs on the drawing | 15 → 310000020/21/23 |

## 6. Site questions (no line passes silently; «لا» is an accepted answer)
The questions depend on the order type. Each has an item, a hint, and a suggested value drawn from the history of delivered orders. Example: «موجود في 22 من 23 معاملة مسلَّمة… الأكثر تكرارًا 1».
| Key | Item | Question | Hint |
|---|---|---|---|
| permit | 308010515 | كم تصريح عمل جهد منخفض صدر وأُغلق لهذا الأمر؟ | البند لتصاريح الجهد المنخفض فقط. في أوامر العدادات المسلَّمة = 1 غالبًا؛ في أوامر الشبكة العدد من سجل التصاريح. |
| grounding | 507000001 | كم شبكة تأريض نُفّذت لصناديق العدادات؟ | القضيب الواحد قد يخدم من 1 إلى 4 عدادات في أكثر من صندوق. |
| pvc | 505020002 | كم متر ماسورة PVC لحماية الكابل على الجدار؟ | المعتاد من 1 إلى 2 م لكل صندوق. |
| disconnect | 506000007 | هل تم فصل/توصيل التيار عن عداد مشترك (فصل فني)؟ كم مرة؟ | لا يظهر في أي مستند — يُعرف من الموقع فقط. الفصل ثم إعادة التوصيل = 2 (ملحق شرح البنود). |
| relocate | 503010001 | هل تم تغيير مكان (إزاحة) صندوق أو لوحة عداد؟ كم صندوق؟ | لا يظهر في أي مستند — يُعرف من الموقع فقط. |
| replace | 502020002 | هل تم استبدال عداد أو قاطع تيار؟ كم واحد؟ | لا يظهر في أي مستند — يُعرف من الموقع فقط. |
| lv-reconnect | 308010501 | هل تم فصل أو توصيل كابل جهد منخفض قائم بمعدة أرضية قائمة (كبينة/لوحة)؟ كم مرة؟ | سُلِّم في 10% من معاملات العدادات التاريخية — لا يظهر في المواد. الفصل ثم التوصيل = 2 (ملحق شرح البنود). |
| box-remove | 504010001 | هل أُزيل صندوق أو لوحة عدادات قائمة؟ كم صندوق؟ | لا يظهر في أي مستند — يُعرف من الموقع فقط. |
| box-swap | 502010003 | هل استُبدل صندوق/لوحة عدادات قائمة بصندوق جديد بعدادين؟ كم صندوق؟ | لا يظهر في أي مستند — يُعرف من الموقع فقط. |
| maint | — | هل أي جزء من الحفر الإسفلتي في شارع مصان؟ | الشارع المصان يُحاسَب بعرضه الكامل. لو «نعم» غيّر طبقة الصف إلى «إسفلتي مصان» واكتب عرض الشارع في حساب الكميات. |
| habit-505020002 | 505020002 | هل نُفِّذ «توريد ماسورة بي في سي حتى ويشمل 3 بوصه لحماية كيبل على جدارعند الحاجة»؟ وبأي كمية؟ | موجود في 16 من 23 معاملة مسلَّمة/معتمدة من كل الأنواع، والكمية تتراوح 1–22 (الأكثر تكرارًا 2). |
| mvtest-wave | 310000020 | كم اختبار «موجات» أُجري لكابل الجهد المتوسط؟ | اختبارات الكابل تُعرف من محاضر الاختبار لا من الكروكي. |
| mvtest-ins | 310000021 | كم اختبار «عازلية» أُجري لكابل الجهد المتوسط؟ | لم يُسجَّل في معاملات المؤسسة المسلَّمة (الموجات والتفريغ الجزئي فقط، بنفس العدد) — اكتب العدد من محاضر الاختبار إن أُجري. |
| mvtest-pd | 310000023 | كم اختبار «تفريغ جزئي» أُجري لكابل الجهد المتوسط؟ | اختبارات الكابل تُعرف من محاضر الاختبار لا من الكروكي. |
| habit-308010515 | 308010515 | هل نُفِّذ «إصدار واغلاق تصريح عمل جهد المنخفض»؟ وبأي كمية؟ | موجود في 22 من 23 معاملة مسلَّمة/معتمدة من كل الأنواع، والكمية تتراوح 1–11 (الأكثر تكرارًا 1). |
| equip-305020401 | 305020401 | هل نُفِّذ «تركيب نهاية طرفية لكابل ثلاثي القلب 15ك.ف.<=185»؟ وبأي كمية؟ |  |
| equip-307010101 | 307010101 | هل نُفِّذ «توريد وتركيب/إنشاء لقاعدة خرسانة للوحة توزيع فرعية حديدية»؟ وبأي كمية؟ |  |
| equip-308020101 | 308020101 | هل نُفِّذ «تركيب وحدة حلقات رئيسية/وحدة قياس لكبار المشتركين/مفاتيح تحويل آلية ج.»؟ وبأي كمية؟ |  |
| equip-308020203 | 308020203 | هل نُفِّذ «تركيب محطة وحدة <=1000ك.ف.أ»؟ وبأي كمية؟ |  |
| equip-304010203 | 304010203 | هل نُفِّذ «تمديد كابل مفرد آحادي ج.متوسط <= 185»؟ وبأي كمية؟ |  |
| equip-309020001 | 309020001 | هل نُفِّذ «تأريض معدة أرضية في تربة عادية/رملية»؟ وبأي كمية؟ |  |
| equip-309010001 | 309010001 | هل نُفِّذ «تأريض لوحة توزيع رئيسية/فرعية في تربة عادية/رمليه»؟ وبأي كمية؟ |  |
| equip-305020407 | 305020407 | هل نُفِّذ «تركيب نهاية طرفية كوعية للفازة الواحدة ج.متوسط»؟ وبأي كمية؟ |  |
| equip-307020105 | 307020105 | هل نُفِّذ «توريد وتركيب أو إنشاء بالموقع لقاعدة خرسانية لمحطة وحدة <=1000»؟ وبأي كمية؟ |  |
| equip-304010201 | 304010201 | هل نُفِّذ «تمديد كابل ثلاثي ج.متوسط <=185مم»؟ وبأي كمية؟ |  |
| equip-308010101 | 308010101 | هل نُفِّذ «تركيب لوحة توزيع فرعية حديدة»؟ وبأي كمية؟ |  |
| equip-307020101 | 307020101 | هل نُفِّذ «توريد وتركيب أو إنشاء بالموقع قاعدة خرسانية لمفاتيح حلقية أو وحدة قياس»؟ وبأي كمية؟ |  |
An unanswered question → an `error` alert that blocks approval. Answering «نعم» to «شارع مصان؟» with no matching مصان row → error `site-maint-row`.

## 7. Alert catalogue (checks)
| Key | Level | Title | Example |
|---|---|---|---|
| site-lv-reconnect | error | سؤال موقع بلا إجابة | هل تم فصل أو توصيل كابل جهد منخفض قائم بمعدة أرضية قائمة (كبينة/لوحة)؟ كم مرة؟ |
| site-box-remove | error | سؤال موقع بلا إجابة | هل أُزيل صندوق أو لوحة عدادات قائمة؟ كم صندوق؟ |
| site-box-swap | error | سؤال موقع بلا إجابة | هل استُبدل صندوق/لوحة عدادات قائمة بصندوق جديد بعدادين؟ كم صندوق؟ |
| seg-table-* | warn | مجموع مقاطع ترابي لا يطابق جدول الرسم | 3- كروكي مقاول 262018571.pdf: مجموع التسميات على الرسم = 0 م، وخانة الجدول = 6.6 م (فرق -6.6). التسميات مقروءة حرفيًا من ملف الأوتوكاد، فاعتُمدت في الحساب (كل مقطع بطوله) |
| site-type | error | نوع أمر العمل غير محدد | حدِّد نوع أمر العمل (مثل 801 / 402 / 430) — أسئلة الموقع تُبنى عليه. |
| site-permit | error | سؤال موقع بلا إجابة | كم تصريح عمل جهد منخفض صدر وأُغلق لهذا الأمر؟ |
| site-maint | error | سؤال موقع بلا إجابة | هل أي جزء من الحفر الإسفلتي في شارع مصان؟ |
| site-habit-* | error | سؤال موقع بلا إجابة | هل نُفِّذ «توريد ماسورة بي في سي حتى ويشمل 3 بوصه لحماية كيبل على جدارعند الحاجة»؟ وبأي كمية؟ |
| no-asbuilt | warn | لا يوجد أزبلت مرفق | المقايسة بدون مخطط أزبلت مرفق — لا يمكن ربط الكميات بمصدرها. |
| site-mvtest-wave | error | سؤال موقع بلا إجابة | كم اختبار «موجات» أُجري لكابل الجهد المتوسط؟ |
| site-mvtest-ins | error | سؤال موقع بلا إجابة | كم اختبار «عازلية» أُجري لكابل الجهد المتوسط؟ |
| site-mvtest-pd | error | سؤال موقع بلا إجابة | كم اختبار «تفريغ جزئي» أُجري لكابل الجهد المتوسط؟ |
| table-extra-* | warn | خانة «سراميك» في جدول الرسم غير مربوطة ببند | 1- أزبلت 262081967.pdf: الجدول يذكر 1.3 لخانة «سراميك» وهذه الخانة لا تُحسب آليًا — أضف بندها يدويًا من قائمة العقد أو سجّل قرارًا. |
| other-wo-* | error | مستند مكتوب فيه رقم أمر عمل آخر | 2- نموذج حساب ممسوح 262081967.pdf: المكتوب داخله 262088209 وهذا الأمر 262081967. لو المستند يخص أمرًا آخر احذفه من هنا؛ لو الرقم قُرئ خطأ صحّحه في المستند وعلِّم «راجعتُ  |
| size-class-* | warn | بند التمديد 304010201 لا يطابق مقاس الكابل في المواد | بيان الأعمال فيه 60 م في البند 304010201، وقائمة المواد ليس فيها كابل من مقاسه (المنفَّذ مقاس 500). كابل 185 يُسجَّل في «حتى ويشمل 185» لا في «أكبر من 185». |
| mat-over-* | warn | المنفَّذ أكبر من المصروف من المستودع | 8121009 TERM KIT,STR,1KV,4X185MM2,AL: المنفذ 40 والمصروف 38 — المنفذ محسوب (D-02: 20 علامة 185ml على الرسم × 2 نهاية = 40). راجِع العدّ على الرسم أو الصرفية. |
| derive-joints-* | warn | عدد اللحامات: الرسم أقل من أطقم اللحام في الموازنة | جدول الرسم فيه 19 نقطة ربط SP لكابل 500، وموازنة المواد فيها 26 طقم لحام. إن كان عند بعض النقاط أكثر من كابل فعدد اللحامات 26 (فرق 7). المحتسب الآن 19 — صحّحه من بطاقة «ك |
| form-table-* | warn | أطوال اسفلت في النموذج تختلف عن جدول الأزبلت | النموذج = 901 م، جدول الرسم (252107706    450 تجريبي لاعداد المقايسة — ص3.pdf) = 2638.5 م (فرق -1737.5). قد يكون الفرق مبررًا (مقاطع مشتركة بين جهدين) — تأكد. |
| cable-* | warn | تمديد كابل 500 يختلف عن جدول الأزبلت | المُدخل في النموذج (تمديد كابل ج.متوسط 500) = 2982 م، جدول الرسم = 13262 م. |
| lowconf-* | error | عدد الكابلات في مقاطع الأزبلت غير مثبت | 252107706    450 تجريبي لاعداد المقايسة — ص3.pdf: 18 مقطع من 32 عدد كابلاته غير معروف. افتح المستند، صحِّح عدد الكابلات حيث يلزم ثم علِّم «راجعتُ هذه القراءة». |
| uncovered-* | error | حفر مقروء من الأزبلت لم يدخل المقايسة | 252107706    450 تجريبي لاعداد المقايسة — ص3.pdf: 1903.5 م في 18 مقطع لم تدخل حساب الكميات لأن عدد كابلاتها غير محدد (الصفوف المدخلة 920 م من 2823.5 م). حدِّد عدد الكابلا |
| site-maint-row | error | شارع مصان بدون صف في حساب الكميات | أجبتَ أن جزءًا من الحفر في شارع مصان. غيّر طبقة الصف المعنيّ إلى «إسفلتي مصان» واكتب عرض الشارع المصان، أو غيّر الإجابة. |
| ai-review-* | error | مستند ممسوح قُرئ بالذكاء الاصطناعي ولم يُراجَع | 252107706    450 تجريبي لاعداد المقايسة — ص3.pdf: افتح المستند، طابِق القراءة مع الصورة ثم علِّم «راجعتُ هذه القراءة». |
**The rule:** an `error` blocks approval (`can_approve=false`, `blockers=N`) until its source is fixed or a decision is recorded through `/resolve` with the owner's name and reason. A `warn` does not block.

## 8. Materials
- Each material carries: planned, actual (executed), issued (from the shared SAP report, by order number), returned, actual_basis.
- `actual` is calculated from D rules with its written basis. Example: «D-02: 20 علامة 185ml × 2 = 40».
- Issued > executed or executed > issued → `mat-over` alert with the numbers. The balance (`balance`) = executed − issued.
- SAP: one report imported for the whole account, then distributed by order number. Current state: {'moves': 3965, 'work_orders': 1106, 'from': '2026-10-26', 'to': '2026-11-02'}.

## 9. Lifecycle, versions and audit
- `draft` → (no `error` left) → `approve` → `approved` + version n.
- Editing after approval sends the order back to draft with a reason and opens a new version (v3 on 262089911).
- Every edit is logged field by field (`changes: field, from, to`), and every rule application is logged too.
- Real audit log for 262089911:
  - 2026-12-07T00:15 · مؤسسة السهلي · اعتماد · {"version": 3, "total": 1135695.1}
  - 2026-12-06T09:39 · معيار · إرجاع تعديل يدوي مسحه «أضِف الكل» بخطأ في النظام · {"applied": ["نهاية ج.منخفض 70 = 11 (تعديل يدوي)"], "original_audit": 133, "reason": "طرف المشترك بتكون عند توصيل التيار للمشترك بخدم اخري"}
  - 2026-12-05T22:23 · مؤسسة السهلي · تطبيق اقتراحات القواعد · {"applied": ["نهاية ج.منخفض 70 = 22 KIT (المُدخل الآن 11)"]}
  - 2026-12-05T22:23 · مؤسسة السهلي · تعديل · {"reason": "", "changes": [{"field": "input.direct.lv_term_70", "from": 22, "to": 11}], "changes_count": 1}
  - 2026-12-05T22:22 · مؤسسة السهلي · تعديل · {"reason": "", "changes": [{"field": "input.direct.lv_term_70", "from": 11, "to": 22}], "changes_count": 1}
  - 2026-12-05T22:10 · مؤسسة السهلي · تعديل بعد الاعتماد (عاد مسودة) · {"reason": "طرف المشترك بتكون عند توصيل التيار للمشترك بخدم اخري", "changes": [{"field": "input.direct.lv_term_70", "from": 22, "to": 11}], "changes_c
  - 2026-12-05T22:08 · مؤسسة السهلي · حذف مستند · {"file": "Extracted pages from H.T-262089911-FINAL (1) — ص1.pdf", "sha256": "a27b11a8d8e613edd2981f75f012ff3835b87df5acb4e2d51dd0dd90c2e91c81"}
  - 2026-12-05T22:08 · مؤسسة السهلي · حذف مستند · {"file": "Extracted pages from H.T-262089911-FINAL (1) — ص2.pdf", "sha256": "5ef81e2fa1afd4acc14e1440d571c880c6facb1d7c0cd3611f68af40cfdd7250"}
- An override keeps the rule value alongside (`rule_qty`). When the user presses «تطبيق اقتراحات القواعد», the system sees the override, does not overwrite it, and logs a reversal if one happened by mistake (entry 141).

## 10. Intake and step-by-step review (wizard)
- `intake`: drop the transaction folder → file type is detected (asbuilt / materials / form / other).
- The order number is read from inside the file. A different number → `other-wo` error.
- The «مراجعة خطوة بخطوة» wizard (`wz*` in app.js) walks through each extracted value:
  - Shows its location on the document image (zoom/rotate/fit), then «تُؤكَّد كما قُرئت؟».
  - An unknown value cannot be confirmed («المجهول لا يُؤكَّد»).
  - Matching suggestions are placed side by side so they can be confirmed in one go.
  - Fields: length, LV/MV cables, material code, issued/executed/planned/returned quantity, street layer, soil, maintained-street width, tile width and type, milling.
- Excavation segment with an unknown cable count → it does not enter the calculation, and `uncovered` + `lowconf` errors are raised with the metres left out.

## 11. Outputs
- `official.xlsx`: the official «حساب كميات 2026» form, filled in. The owner's Downloads folder has copies: «حساب كميات 262089911 - مسودة.xlsx» (1.27 MB).
- `export.pdf|xlsx|html`: the works statement («بيان الأعمال»).
- The version number appears in the file name: «مقايسة 262089911 - إصدار 2.pdf».

## 12. Line-by-line comparison — 262089911: Maayar (approved v3) vs MI PRO (live 8085 now)
| Item | MI PRO qty | Maayar qty | MI PRO amount | Maayar amount | Difference |
|---|---:|---:|---:|---:|---:|
| 102000002 | 54 | 0 | 1,890.00 | 0.00 | -1,890.00 |
| 301010101 | 4,647 | 4,811 | 302,055.00 | 312,715.00 | +10,660.00 |
| 301010102 | 532 | 444 | 44,156.00 | 36,852.00 | -7,304.00 |
| 301010201 | 2,604 | 2,505 | 171,864.00 | 165,330.00 | -6,534.00 |
| 301010202 | 2,187 | 2,090 | 185,895.00 | 177,650.00 | -8,245.00 |
| 301010301 | 9.035 | 8.775 | 1,481.74 | 1,439.10 | -42.64 |
| 304010101 | 540 | 1,036 | 4,860.00 | 9,324.00 | +4,464.00 |
| 304010102 | 7,737 | 8,192 | 85,107.00 | 90,112.00 | +5,005.00 |
| 304010201 | 0 | 60 | 0.00 | 660.00 | +660.00 |
| 304010202 | 6,860 | 6,818 | 89,180.00 | 88,634.00 | -546.00 |
| 304010203 | 0 | 48 | 0.00 | 384.00 | +384.00 |
| 305010301 | 60 | 51 | 16,260.00 | 13,821.00 | -2,439.00 |
| 305020102 | 24 | 19 | 27,432.00 | 21,717.00 | -5,715.00 |
| 305020401 | 0 | 18 | 0.00 | 14,652.00 | +14,652.00 |
| 305020402 | 36 | 18 | 35,100.00 | 17,550.00 | -17,550.00 |
| 305020407 | 0 | 12 | 0.00 | 5,784.00 | +5,784.00 |
| 307010001 | 1 | 0 | 168.00 | 0.00 | -168.00 |
| 307010005 | 80 | 0 | 8,160.00 | 0.00 | -8,160.00 |
| 307020001 | 1 | 0 | 54.00 | 0.00 | -54.00 |
| 307020002 | 1 | 0 | 52.00 | 0.00 | -52.00 |
| 307020101 | 13 | 9 | 12,948.00 | 8,964.00 | -3,984.00 |
| 307020105 | 0 | 9 | 0.00 | 30,501.00 | +30,501.00 |
| 307030001 | 1 | 0 | 95.00 | 0.00 | -95.00 |
| 308010101 | 0 | 32 | 0.00 | 10,752.00 | +10,752.00 |
| 309010001 | 0 | 5 | 0.00 | 980.00 | +980.00 |
| 309020001 | 31 | 9 | 9,889.00 | 2,871.00 | -7,018.00 |
| **Total** | | | **1,121,649.74** | **1,135,695.10** | **+14,045.36** |

**Reading (what MI PRO lacks against Maayar, and what Maayar lacks):**
1. Excavation: the two use different readings of the drawing.
   - Maayar groups into 18 rows, LV 4,811/444 and MV 2,505/2,090.
   - MI PRO uses 172 segments: 4,647/532/2,604/2,187.
   - Same total length roughly, but the split per cable count differs. One of the two reading engines needs auditing per segment (RN-049).
2. LV cable 70+185: Maayar 1,036 (276+760) vs MI PRO 540. 300: 8,192 vs 7,737. Maayar applies D-06 (drawing table + allowances). MI PRO uses SAP issues. **RN-030 (the as-built governs) means Maayar is right.**
3. Items Maayar has and MI PRO does not, all from site questions:
   - 305020401 MV ends ≤185: 18
   - 305020407 elbow ends: 12
   - 307020105 unit substation base: 9 = 30,501
   - 308010101 sub distribution board: 32 = 10,752
   - 309010001 board earthing: 5
   - 304010201/203
   → MI PRO needs the same site-questions catalogue (§6).
4. Items MI PRO has and Maayar does not:
   - Lab tests 307010001/005, 307020001/002, 307030001 (8,529), taken from the quality certificates.
   - 102000002 survey (1,890).
   → Maayar ignores lab certificates. MI PRO is right here (they are certified, executed tests).
5. Ends 305020402: MI PRO 36 vs Maayar 18 (D-04: kits in the balance). Earthing 309020001: MI PRO 31 vs Maayar 9. RMU base 307020101: 13 vs 9. Joints: 24 vs 19.
   → These are exactly the RN-039 corrections and the owner's two decisions (19 joints + settlement), which match Maayar.

## 13. Finding on 252042997
- On Maayar: contract 4400023690 (2026), form version 2025, total 8,253,439.97, draft with 6 unanswered questions.
- On MI PRO and the HORUS sheet: contract 4400014765 (2021), total 4,573,114.02, delivered to the consultant on 2026/11/20.
- **The contract is different.** Maayar has the order on the wrong contract or price list. The correct one is the sheet's (2021, 4400014765, Jeddah). Every price differs (99 vs 69 for excavation, 118 vs 86 for milling).
- **Maintained streets:** Maayar has three «إسفلتي مصان» rows (3,045 + 3,073.5 + 1,195 m) with street widths 4, 11.2 and 11.3 m. Milling = (street width − 0.4) × length = 57,457 m².
  - So the «عرض 7.2 م» alert in RN-061 check 3 may be justified if the streets really are maintained.
  - In our excavation form, though, every row is «ترابي» with no maintained-street width.
  - **The decision rests on the source** (excavation permits and the maintained-street form), not the formula.
  - Owner's rule: «فئة أ بعرض N» = protected milling.

## 14. What MI PRO takes from Maayar (ordered by impact on numbers)
| # | Feature | Status in MI PRO | Priority |
|---|---|---|---|
| 1 | `trace` on every BOQ line (sources + rule + contribution) | partial (boqMatchMeta) | 1 |
| 2 | D-06: cable from drawing table + allowances with ±3% tolerance instead of SAP | missing (uses SAP) | 1 |
| 3 | Site-questions catalogue by order type, with hint and suggestion from history; unanswered = error | partial (RN-053) | 1 |
| 4 | D-01..D-04, D-07: ends/joints/tests from the drawing with written basis, plus conflict alert on disagreement | partial (reader) | 1 |
| 5 | Manual override keeps rule_qty + reason, and rule suggestions do not erase it | missing | 2 |
| 6 | R-07 milling per street type (maintained = full width; main/sub = 1 m) | check without formula | 2 |
| 7 | Valid layer→soil combinations enforced at input | missing | 2 |
| 8 | Contract + region + form version per order, with an alert if the price list does not match the contract | partial | 2 |
| 9 | Step-by-step wizard for confirming reader values on the document image; an unknown value is not confirmed | missing | 3 |
| 10 | Read the order number from inside the file + other-wo error | missing | 3 |
| 11 | Shared SAP report imported once and distributed by order number | partial | 3 |
| 12 | Versions + return to draft with reason after approval + field-by-field log | partial | 3 |
| 13 | Official «حساب كميات 2026» output, filled | partial (RN-061) | 3 |

**What MI PRO does better and must keep:** lab tests from certificates, the 155 form and package, the actual works balance against the HORUS sheet, and system-wide recalculation gates.