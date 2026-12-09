# Certified orders vs the MI PRO engine (2026-12-09 04:39)

Script: `scripts/certified_vs_engine.php` (read only: SELECT in a READ ONLY session). DB: `mi_pro`.
Reference: أولاب (OLAP) `olap_work_orders.certificate_amount` (SEC «مبلغ شهادة الإنجاز»), matched to the work order by number + type (contract breaks a tie) through `OlapRepository` — never another type's job. MI PRO = `work_orders.contractor_total` (before VAT, = the BOQ line sum).

| | Count |
|---|---|
| MI PRO orders with BOQ lines | 25 |
| … with an OLAP job of the same number + type | 20 |
| … **with a certificate amount > 0 (qualify)** | **0** |
| … not in OLAP under their type | 5 |

## 1. Certified orders (ground truth)

**No MI PRO order with BOQ lines has an OLAP certificate amount yet** — every BOQ order is still «تم تسليم المقاول ولم يتم الاستلام» or «تم الاستلام … ولم تصدر شهادة الانجاز» without an amount. There is no ground truth to score the engine against today; re-run this script after BOQs are prepared for certified orders (or after the next OLAP import).

## 2. Secondary (NOT ground truth): the same BOQ orders vs the OLAP labour cost

OLAP «تكلفة العمالة» is the SEC labour value of the job; on certified jobs the certificate amount equals it (20,071 exactly + 821 within 1 SAR of 20,897). Before a certificate it is SEC's estimate, so this table only shows how far the BOQ drafts are from it.

| id | wo_number | type | MI PRO status | OLAP status | OLAP labour cost | cert date | MI PRO contractor total | diff (MI PRO − ref) | % |
|---|---|---|---|---|---|---|---|---|---|
| 4 | 252042997 | 441 | ready | تم تسليم المقاول ولم يتم الاستلام | 1,646,513.00 | — | 4,573,114.02 | 2,926,601.02 | 177.75% |
| 16 | 252113059 | 341 | review | تم تسليم المقاول ولم يتم الاستلام | 318,892.00 | — | 302,521.90 | -16,370.10 | -5.13% |
| 44 | 252114862 | 404 | review | تم تسليم المقاول ولم يتم الاستلام | 65,321.70 | — | 18,433.62 | -46,888.08 | -71.78% |
| 45 | 262018571 | 402 | review | تم تسليم المقاول ولم يتم الاستلام | 5,422.00 | — | 1,775.40 | -3,646.60 | -67.26% |
| 46 | 262027502 | 402 | review | تم تسليم المقاول ولم يتم الاستلام | 14,123.00 | — | 5,715.00 | -8,408.00 | -59.53% |
| 47 | 262033595 | 402 | review | تم تسليم المقاول ولم يتم الاستلام | 3,551.00 | — | 1,435.60 | -2,115.40 | -59.57% |
| 50 | 262075485 | 802 | review | تم تسليم المقاول ولم يتم الاستلام | 390.00 | — | 462.00 | 72.00 | 18.46% |
| 52 | 262084799 | 360 | review | تم تسليم المقاول ولم يتم الاستلام | 13,307.00 | — | 11,880.00 | -1,427.00 | -10.72% |
| 53 | 262084977 | 802 | review | تم تسليم المقاول ولم يتم الاستلام | 6,081.00 | — | 2,398.30 | -3,682.70 | -60.56% |
| 54 | 262085378 | 802 | review | تم تسليم المقاول ولم يتم الاستلام | 11,954.00 | — | 8,163.10 | -3,790.90 | -31.71% |
| 55 | 262085382 | 802 | review | تم تسليم المقاول ولم يتم الاستلام | 4,422.00 | — | 1,980.00 | -2,442.00 | -55.22% |
| 56 | 262085524 | 402 | review | تم تسليم المقاول ولم يتم الاستلام | 26,774.00 | — | 16,170.70 | -10,603.30 | -39.60% |
| 57 | 262086449 | 402 | review | تم تسليم المقاول ولم يتم الاستلام | 5,804.00 | — | 3,964.18 | -1,839.82 | -31.70% |
| 59 | 262088924 | 802 | review | تم تسليم المقاول ولم يتم الاستلام | 4,741.00 | — | 2,712.00 | -2,029.00 | -42.80% |
| 60 | 262091222 | 402 | review | تم تسليم المقاول ولم يتم الاستلام | 45,247.00 | — | 31,905.60 | -13,341.40 | -29.49% |
| 62 | 262097943 | 802 | review | تم تسليم المقاول ولم يتم الاستلام | 18,140.00 | — | 19,932.90 | 1,792.90 | 9.88% |
| 63 | 262098372 | 802 | review | تم تسليم المقاول ولم يتم الاستلام | 735.00 | — | 1,476.16 | 741.16 | 100.84% |
| 74 | 252065378 | 460 | review | تم الاستلام من المقاول ولم تصدر شهادة الانجاز | 1,620,661.00 | — | 2,576,651.26 | 955,990.26 | 58.99% |
| 172 | 262089911 | 430 | review | تم تسليم المقاول ولم يتم الاستلام | 935,272.00 | — | 1,158,151.74 | 222,879.74 | 23.83% |
| 173 | 252107706 | 450 | review | تم تسليم المقاول ولم يتم الاستلام | 1,803,357.00 | — | 2,146,587.40 | 343,230.40 | 19.03% |

### Distribution (vs labour cost)

| abs(error) | Orders |
|---|---|
| ≤ 1% | 0 |
| ≤ 5% | 0 |
| ≤ 10% | 2 |
| ≤ 25% | 4 |
| ≤ 50% | 5 |
| ≤ 100% | 7 |
| > 100% | 2 |

- Orders compared: 20; MI PRO above the reference: 7, below: 13.
- Mean |error| = 48.69%, median |error| = 41.20%, max |error| = 177.75%.
- Sum MI PRO = 10,885,430.88, sum reference = 6,550,707.70, difference = 4,334,723.18 (66.17%).

## 3. BOQ orders whose type is not in OLAP under their number

| id | wo_number | MI PRO type | OLAP types of the number |
|---|---|---|---|
| 49 | 262069331 | 402 | 801 (تم تسليم المقاول ولم يتم الاستلام)، 804 (تم تسليم المقاول ولم يتم الاستلام) |
| 51 | 262076513 | 402 | 801 (تم تسليم المقاول ولم يتم الاستلام)، 802 (تم تسليم المقاول ولم يتم الاستلام) |
| 58 | 262088399 | 402 | 801 (تم تسليم المقاول ولم يتم الاستلام)، 802 (تم تسليم المقاول ولم يتم الاستلام) |
| 61 | 262091405 | 402 | 801 (تم تسليم المقاول ولم يتم الاستلام)، 802 (تم تسليم المقاول ولم يتم الاستلام) |
| 22696 | 5540260 | غير محدد | — |
