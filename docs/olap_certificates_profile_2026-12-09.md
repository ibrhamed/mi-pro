# OLAP / SEC: certificate amounts and procedure dates (profile, 2026-12-09)

Owner (2026-12-09): «واوامر العمل اللي اتقبلت شهادة انجاز لها هتلاقي عمود مبلغ شهادة الانجاز في تقارير الاولاب / sec وتواريخ الاجراءات هتلاقي كل البيانات شوف الاعمده وبياناتها».

- **Data:** `olap_work_orders` on `mi_pro` (SELECT only). It has 22,336 jobs and 18,329 work-order numbers, imported 2026-12-06.
- **Source files:** `references/olap/موقف_أوامر_عمل_مقاول.xlsx` (sha256 `89b8823c8b1d1f74…`) and `references/olap/مراجعة_مقايسات_التوزيع.xlsx` (sha256 `b2dbc7113425e4ba…`).
- **Headers:** read directly from both xlsx files (read only) with `OlapReportImporter::mapRows`.
- **The new column `network_done_at`:** measured on the scratch clone `mipro_olapcert_scratch` after the re-import.

## 1. The two reports and their columns

| Report | Header row | Jobs | Columns | Not imported before today |
|---|---|---|---|---|
| «موقف أوامر عمل مقاول» (status, primary) | 1 | 22,335 | 21 | none, all 21 were mapped |
| «مراجعة مقايسات التوزيع» (review) | 3 (2 title rows) | 1,710 | 38 | 5 (below) |

The review report has five columns that were not imported:

| SEC header | Filled | What it is | Decision |
|---|---|---|---|
| **تاريخ اجراء 203** | 652 / 1,710 | The date of action 203, «الانتهاء من تنفيذ الشبكة الكهربائية». It is the dated «executed» step between delivery and receipt. | **Imported now** as `olap_work_orders.network_done_at` (`OlapReportImporter::HEADER_FIELDS` + `LATER_COLUMNS`). |
| رقم مصدر الشهادة | 1,710 | Only 16 distinct values (555555 ×1,326, 990213 ×193, 999012 ×106, 111111 ×25 …). This is a source or user code, not a certificate number. | Not imported |
| رقم الموظف المعدل | 565 | Employee id | Not imported (personal, not needed) |
| رقم الموظف المسند للمقاول | 1,710 | Employee id | Not imported (personal, not needed) |
| (blank column A) | 0 | — | — |

**Columns that do not exist in either report:** certificate number, extract amount, deduction and collection / payment. `LifecycleRepository::OLAP_FIELDS` was right to keep those as typed fields.

### The import stays idempotent

- **Dry run:** the dry run only lists the DDL `ALTER TABLE olap_work_orders ADD COLUMN network_done_at DATE NULL AFTER delivered_to_contractor_at`.
- **First real run:** the DDL was applied, then the upsert. Only the 652 rows that carry a 203 date changed (their `imported_at` became 2026-12-09). The other 21,684 rows stayed on 2026-12-06.
- **Second run:** `CHECKSUM TABLE` was 528054125 both before and after the run, so nothing changed.
- **Existing DB that lacks the column:** `importToStaging` writes only the columns the table has. An older DB still imports, and the 203 date waits for `ensureSchema()` or `scripts/import_olap.php`.

## 2. Money columns

| Column (SEC header) | Filled | > 0 | Min | Max | Sum | Report(s) |
|---|---|---|---|---|---|---|
| labor_cost (تكلفة العمالة) | 22,276 (99.7%) | 22,272 | 0 | 12,677,748.15 | 380,526,272.45 | both |
| materials_issued_cost (تكلفة المواد المصروفة) | 22,276 | 21,783 | 0 | 25,270,147.91 | 574,418,724.82 | both |
| materials_unissued_cost | 22,276 | 232 | 0 | 386,048.40 | 868,812.94 | both |
| **certificate_amount (مبلغ شهادة الإنجاز)** | 20,912 (93.6%) | **20,897** | 0 | 12,677,748.15 | **331,317,866.67** | both |
| total_cost (إجمالي التكلفة) | 1,700 (7.6%) | 1,700 | 50.40 | 39,792,451.73 | 223,684,269.89 | review only |
| indirect_cost (التكلفة الغير مباشرة) | 1,700 | 1,700 | 8.40 | 7,684,998.12 | 42,060,777.80 | review only |
| penalty_amount (مقدار الغرامة) | 1,710 | 144 | 0 | 21,021.08 | 104,078.49 | review only |
| penalty_pct (نسبة الغرامة) | 343 | 142 | 0 | 100 | — | review only |
| delay_days (مدة التأخير) | 343 | 192 | 0 | 978 | — | review only |

**Certificate amount compared with labour cost.** When the certificate amount is > 0, it is the SEC labour cost of the job:

| Comparison | Jobs | Certificate sum |
|---|---|---|
| Exactly equal | 20,071 | 301,740,536.92 |
| Within 1 SAR (rounding) | 821 | 29,549,643.66 |
| Larger by more than 1 SAR | 4 | 26,493.09 |
| Smaller by more than 1 SAR | 1 | 1,193.00 |

So `labor_cost` holds the SEC labour value before a certificate exists, and the certificate amount repeats it once the certificate is issued.

## 3. Date columns and the procedure steps

| Step (in SEC order) | Column (SEC header) | Filled | Min | Max | Report(s) |
|---|---|---|---|---|---|
| 1. التسليم للمقاول | delivered_to_contractor_at (تاريخ التسليم للمقاول) | 22,336 (100%) | 2009-03-09 | 2026-11-25 | both |
| 2. انتهاء تنفيذ الشبكة (203) | network_done_at (تاريخ اجراء 203), **new** | 652 | 2010-02-08 | 2026-11-25 | review only |
| 3. الاستلام من المقاول | received_from_contractor_at | 21,147 (94.7%) | 2009-04-14 | 2026-11-23 | both |
| 4. شهادة الإنجاز | cert_date | 20,854 (93.4%) | 2010-05-16 | 2026-11-25 | both |
| 5. اعتماد الشهادة | cert_approved_at | 20,846 | 2010-05-16 | 2026-11-25 | both |
| 6. تأكيد المقاول للشهادة | contractor_cert_approved_at | 20,845 | 2010-05-18 | 2026-11-25 | both |
| 7. المستخلص | extract_date (+ extract_no 1…3584) | 20,887 | 2010-06-27 | 2026-11-25 | both |
| 8. اعتماد المالية | finance_approved_at | 232 (1.0%) | 2010-08-09 | 2026-11-23 | review only |
| (last action) | last_action_at (+ last_action, code) | 1,710 | 2010-05-18 | 2026-11-25 | review only |

### Days between consecutive steps

| Gap | Average | Min | Max | Out of order |
|---|---|---|---|---|
| delivery → 203 | 49 | −101 | 504 | 2 / 652 |
| 203 → receipt | 158 | −340 | 922 | 19 / 372 |
| delivery → receipt | 127 | −11 | 2,782 | 1 / 21,147 (152157090/2) |
| receipt → certificate | 128 | 0 | 4,893 | 0 / 20,854 |
| certificate → approval | 2 | 0 | 1,000 | 0 |
| approval → contractor confirmation | 3 | 0 | 1,574 | 0 |
| contractor confirmation → extract | −5 | −764 | 2,865 | **3,227 / 20,792** (the extract is dated before the confirmation) |
| extract → finance | 69 | 0 | 512 | 0 / 232 |

**The order in practice:** delivery → (203) → receipt → certificate → certificate approval → contractor confirmation ≈ extract → finance.

- The extract is often dated a few days before the contractor's confirmation, so the order of those two steps is not strict.
- The order page timeline keeps the SEC order. It shows a negative gap in red instead of re-sorting the steps.

## 4. Status and step presence

| wo_status | Jobs | Cert > 0 | cert_date | Received | extract_no | 203 date |
|---|---|---|---|---|---|---|
| منتهي | 20,214 | 20,214 | 20,214 | 20,214 | 20,214 | 143 |
| تم تسليم المقاول ولم يتم الاستلام | 1,189 | 0 (all NULL) | 0 | 0 | 0 | 280 |
| دخلت مستخلص ولم تصرف | 578 | 578 | 578 | 578 | 578 | 7 |
| تم الاستلام من المقاول ولم تصدر شهادة الانجاز | 293 | **51** | 0 | 293 | **94** | 220 |
| مؤكد ولم تدخل مستخلص | 53 | 53 | 53 | 53 | 0 | 2 |
| صدرت شهادة الانجاز ولم تعتمد | 8 | 0 (amount = 0) | 8 | 8 | 0 | 0 |
| معتمد ولم تأكد من المقاول | 1 | 1 | 1 | 1 | 1 | 0 |

`disbursement_status` = «تم الصرف» ⇔ `wo_status` = «منتهي» (20,214). Every other job is «لم تصرف».

## 5. Inconsistencies (kept as they are, shown as they are)

| # | Finding | Jobs |
|---|---|---|
| 1 | Certificate amount > 0 with no cert_date. All of them are «تم الاستلام … ولم تصدر شهادة الانجاز», and the last action is mostly «قبول المقاول لبيانات الشهادة». The certificate data is being prepared. | 51 |
| 2 | extract_no / extract_date with no certificate, all «تم الاستلام … ولم تصدر شهادة». Example: 242089557/405, last action «رفض المقاول لبيانات الشهادة». | 94 |
| 3 | cert_date with a certificate amount of 0 («صدرت شهادة الانجاز ولم تعتمد») | 8 |
| 4 | Certificate amount = 0 (not NULL) with no certificate | 7 |
| 5 | cert_date with no extract date | 61 |
| 6 | «منتهي» with no finance date: finance_approved_at exists only in the review report | 19,982 |
| 7 | Extract dated before the contractor's confirmation | 3,227 |
| 8 | Delivery after receipt | 1 |
| 9 | 203 date outside delivery…receipt | 21 |
| 10 | Two or more jobs under one number (e.g. 142046940: 24 «منتهي» + 69 «دخلت مستخلص»). The key is number + type (+ contract). | 4,005 numbers |

## 6. What MI PRO does with it (this change)

- **Accessor:** `OlapRepository` (read only) is the one accessor. `officialState(number, type[, contract])` / `forOrder(order)` return the status, «certified», certificate amount, extract, penalty, delay and the dated steps in SEC order. Each step carries the days since the previous step and its source report. Nothing is copied into `work_orders` or `wo_financial_lifecycle`.
- **Certified:** a job is certified when `wo_status` = «منتهي» OR `certificate_amount` > 0 (`OlapRepository::isCertified` / `certifiedSql`).
- **Radar:** a certified job is never in the BOQ-prep queue (A / B) or in execution (C).
  - A finished job stays off the radar.
  - A certified job that is not finished is D «في المستخلص/الشهادة».
  - Execution (B / C) = «تم تسليم المقاول ولم يتم الاستلام» with `received_from_contractor_at` NULL.
  - **Executed (B)** = a 203 date (`network_done_at`, SEC's own «network execution finished» action) OR an executed last action. This is one rule: `RadarService::executedSql` / `isExecuted`. The radar panel shows the reason: «تم إجراء 203 في <date>» first, else «آخر إجراء: …».
  - Coordinator decision 2026-12-09: a 203 date counts as executed. A certificate amount moves the job out of the queue, because the last action «قبول المقاول لبيانات الشهادة» means the data was already accepted.
- **Radar stage date:** cert_date, else received_from_contractor_at, else delivered_to_contractor_at. When OLAP has no delay_days, the days late are counted from this date.
- **Order card wording:** the certificate amount is shown as «أجور الشهادة (أولاب)», because it equals the labour cost (§2). The comparison is labelled «أجور الشهادة (أولاب) ↔ إجمالي المقاول في MI PRO». A job without a certificate shows OLAP's labour cost as «تكلفة الأجور التقديرية (أولاب) — مش شهادة», never as a certificate.
- **Live DB without the new column:** until the next `scripts/import_olap.php` adds `network_done_at`, `OlapRepository::networkDoneSql` returns NULL. The radar keeps working; only the 203 part of the rule has no date.

**Effect on the scratch clone (golden + 034 + re-import with `network_done_at`):**

| Group (jobs / without BOQ) | Before (7ed51f3) | After certified rule (5d13b30) | After 203 = executed (this commit) |
|---|---|---|---|
| A منفذ ومستلم بدون شهادة | 293 / 292 | 242 / 241 | 242 / 241 |
| B منفذ ولم يستلم | 413 / 402 | 413 / 402 | **495 / 477** |
| C تحت التنفيذ | 776 / 760 | 776 / 760 | **694 / 685** |
| D في المستخلص/الشهادة | 640 | 691 | 691 |
| Card «منفّذ ومحتاج مقايسة» (A + B without BOQ) | 694 | 643 | **718** |

- A → D: the 51 received jobs that carry a certificate amount (finding #1).
- C → B: the 82 handed, not-received jobs whose only evidence of execution is the 203 date.
