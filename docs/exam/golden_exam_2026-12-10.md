# امتحان دقة المحرك على حزم HORUS المعتمدة — 2026-12-10 09:20

> **قراءة بس للنتيجة.** اتشغّل على `mipro_test`، وكل أمر جوّه transaction رجعت (rollback). ما اتكتبش حاجة في `mi_pro` ولا الحي.
> **فحص السلامة:** checksum لكل جداول القاعدة (42 جدول) قبل وبعد: **متطابق ✓**.
> **المستوى: المحرك.** المدخلات صفوف (المقاطع والمواد من `order` في ملف golden)، من غير PDF ولا قارئ. والتشغيل هو نفس زرار «إعداد مقايسة» (`BoqPreparationService::buildBoq`).
> **المصدر:** `G:/My Drive/HORUS ACOS  MAQAWELONA/tests/golden` (الإجابة = بيان الشهادة المعتمدة لكل حزمة). السكريبت: `scripts/exam_golden.php`. التفاصيل بند بند (التطوير بس): `golden_exam_2026-12-10.csv`.
> **التقسيمة:** المحجوزة من `docs/reviewer/team/held_out_proposed.csv` (7 أمر، **مقترحة ولسه ما اتعتمدتش**)، والباقي تطوير. رقم الدقة الرسمي = المحجوزة، وبتظهر إجماليات بس من غير تفاصيل بنود.
> **ما اتدخلش في المحرك:** (1) الكمية المنفذة (As-Built)، لأن مفيش ليها عمود في MI PRO (بند النقل رقم 1). (2) نتايج المختبر (307): `lab` في golden هو كميات الشهادة نفسها (21 من 23)، فإدخاله يبقى نقل للإجابة، ومدخل المختبر في MI PRO بييجي من القارئ. بنود 307 حالتها `not_fed` وبرّه كل الأرقام.
> **افتراض:** `planned` في golden = عمود «المخطط» في قائمة مواد الحزمة، واتاخد على إنه PLANNED بتاع MI PRO («الفعلية» في UDS). ما اتطابقش مع شاشة UDS نفسها. والمصروف = بيان المستودع بس.

## الخلاصة

| المجموعة | أوامر | مطابقة بالكامل | دقة البنود | **خطأ البنود المطلق** | وسيط خطأ الأمر | خطأ الصافي لكل أمر | مطابق | كمية | سعر | كمية+سعر | ناقص | زيادة | مش متدخل | المتوقع | المحرك |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| المحجوزة (held_out) | 7 | 0 | 50.0% | **4.1%** | 15.0% | 3.9% | 28 | 10 | 0 | 0 | 18 | 0 | 17 | 150,404.55 | 144,611.98 |
| التطوير (development) | 16 | 0 | 43.9% | **15.1%** | 12.4% | 2.7% | 61 | 13 | 0 | 0 | 65 | 2 | 43 | 1,524,571.37 | 1,483,210.37 |
| الكل | 23 | 0 | 45.6% | **14.1%** | 15.0% | 2.8% | 89 | 23 | 0 | 0 | 83 | 2 | 60 | 1,674,975.92 | 1,627,822.35 |
| أوامر فيها خطأ تشغيل | 0 | | | | | | | | | | | | | | |

- **دقة البنود** = المطابق ÷ بنود الشهادة (من غير `not_fed`).
- **خطأ البنود المطلق** (الرقم الأساسي) = مجموع |المحرك − الشهادة| لكل بند، والزيادة محسوبة، ÷ مجموع الشهادة. الفروق ما بتلغيش بعضها.
- **وسيط خطأ الأمر** = وسيط خطأ البنود المطلق محسوب لكل أمر لوحده، فكل أمر ليه نفس الوزن (أمر 252017451 لوحده حوالي 90% من قيمة التطوير).
- **خطأ الصافي لكل أمر** = مجموع |إجمالي المحرك − إجمالي الشهادة| لكل أمر ÷ مجموع الشهادة. الفروق جوّه الأمر بتلغي بعضها، فده للعلم بس.
- المطابقة: الكمية ±0.01، والسعر ±0.005 ريال. ولو الكود له أكتر من سعر، بيتحسب فرق سعر.

# التشخيص (أوامر التطوير بس: 16)

## الكابلات (304): الشهادة = الأزبلت؟

من **14** بند كابل مختلف: كمية الشهادة = **الكمية المنفذة (As-Built)** لمادة كابل في **13**، وكمية المحرك = **المخطط** في **13**.

| الأمر | البند | الشهادة | المحرك | مادة أزبلت = الشهادة | مادة مخطط = المحرك |
|---|---|---:|---:|---|---|
| 252017451 | 304010202 | 7,877.00 | 15,952.00 | 8114004 | 8114004 |
| 252017451 | 304040201 | 264.00 | — | ✗ | ✗ |
| 252109093 | 304010101 | 16.00 | 14.00 | 8111005 | 8111005 |
| 252109136 | 304010101 | 39.00 | 33.00 | 8111006 | 8111006 |
| 252109352 | 304010101 | 40.00 | 33.00 | 8111005 | 8111005 |
| 252112714 | 304010101 | 7.00 | 10.00 | 8111005 | 8111005 |
| 262003121 | 304010102 | 186.00 | 182.00 | 8111007 | 8111007 |
| 262003121 | 304010101 | 52.00 | 30.00 | 8111006 | 8111006 |
| 262004489 | 304010101 | 12.00 | 23.00 | 8111006 | 8111006 |
| 262005827 | 304010101 | 47.00 | 34.00 | 8111006 | 8111006 |
| 262008615 | 304010102 | 69.00 | 60.00 | 8111007 | 8111007 |
| 262008615 | 304010101 | 93.00 | 47.00 | 8111006 | 8111006 |
| 262008879 | 304010101 | 60.00 | 56.00 | 8111006 | 8111006 |
| 262012833 | 304010101 | 37.00 | 27.00 | 8111006 | 8111006 |

## حسب عائلة البند

| العائلة | بنود الشهادة | مطابق | فرق كمية/سعر | ناقص | منه المحرك سأل عنه | زيادة | مش متدخل | المتوقع | المحرك | الخطأ المطلق |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 304 تمديد الكابلات | 15 | 1 | 13 | 1 | 0 | 0 | 0 | 105,828.00 | 181,096.00 | 102,606.00 |
| 311 الاختبارات | 2 | 0 | 0 | 2 | 2 | 0 | 0 | 97,104.00 | 0.00 | 97,104.00 |
| 309 المعدات | 19 | 0 | 0 | 19 | 15 | 1 | 0 | 2,938.00 | 4,880.00 | 7,818.00 |
| 302 الحفر اليدوي / الفتحات | 3 | 0 | 0 | 3 | 0 | 0 | 0 | 6,602.00 | 0.00 | 6,602.00 |
| 305 النهايات والوصلات | 2 | 1 | 0 | 1 | 0 | 1 | 0 | 6,271.00 | 992.00 | 6,271.00 |
| 501 العدادات | 11 | 0 | 0 | 11 | 0 | 0 | 0 | 2,736.00 | 0.00 | 2,736.00 |
| 201 أعمال 201 | 1 | 0 | 0 | 1 | 0 | 0 | 0 | 1,958.00 | 0.00 | 1,958.00 |
| 507 العدادات | 8 | 0 | 0 | 8 | 0 | 0 | 0 | 1,512.00 | 0.00 | 1,512.00 |
| 503 العدادات | 2 | 0 | 0 | 2 | 0 | 0 | 0 | 848.00 | 0.00 | 848.00 |
| 308 القواعد | 2 | 0 | 0 | 2 | 2 | 0 | 0 | 774.00 | 0.00 | 774.00 |
| 502 العدادات | 1 | 0 | 0 | 1 | 0 | 0 | 0 | 720.00 | 0.00 | 720.00 |
| 505 العدادات | 8 | 0 | 0 | 8 | 0 | 0 | 0 | 588.00 | 0.00 | 588.00 |
| 310 التأريض | 2 | 0 | 0 | 2 | 0 | 0 | 0 | 276.00 | 0.00 | 276.00 |
| 504 العدادات | 1 | 0 | 0 | 1 | 0 | 0 | 0 | 132.00 | 0.00 | 132.00 |
| 306 الإعادة والأسفلت والبلاط | 31 | 28 | 0 | 3 | 0 | 0 | 0 | 795,471.16 | 795,429.16 | 42.00 |
| 301 الحفر والردم | 31 | 31 | 0 | 0 | 0 | 0 | 0 | 500,813.21 | 500,813.21 | 0.00 |
| 307 المختبر | 43 | 0 | 0 | 0 | 0 | 0 | 43 | 18,097.00 | 0.00 | 0.00 |

## أكبر الفروق بالقيمة (البند · النوع)

| البند | الفرق | عدد الأوامر | قيمة الفرق | المحرك سأل عنه | أوامر |
|---|---|---:|---:|---:|---|
| 304010202 | qty | 1 | 88,825.00 | 0 | 252017451 |
| 311000018 | missing | 1 | 50,080.00 | 1 | 252017451 |
| 311000016 | missing | 1 | 47,024.00 | 1 | 252017451 |
| 304040201 | missing | 1 | 12,672.00 | 0 | 252017451 |
| 302010002 | missing | 1 | 6,042.00 | 0 | 252017451 |
| 305020102 | missing | 1 | 5,775.00 | 0 | 252017451 |
| 309020101 | extra | 1 | 4,880.00 | 0 | 252017451 |
| 309010515 | missing | 15 | 2,150.00 | 15 | 252031455، 252062016، 252084100، 252105378، 252109093، 252109136 |
| 201060004 | missing | 1 | 1,958.00 | 0 | 252017451 |
| 507000001 | missing | 8 | 1,512.00 | 0 | 252031455، 252062016، 252084100، 252105378، 252109093، 252109136 |
| 501010001 | missing | 7 | 1,498.00 | 0 | 252031455، 252062016، 252084100، 252105378، 252109093، 252109136 |
| 501010003 | missing | 3 | 1,000.00 | 0 | 252031455، 252062016، 252084100 |
| 304010101 | qty | 10 | 992.00 | 0 | 252109093، 252109136، 252109352، 252112714، 262003121، 262004489 |
| 308010101 | missing | 2 | 774.00 | 2 | 262003121، 262008615 |
| 502020002 | missing | 1 | 720.00 | 0 | 252062016 |
| 505020002 | missing | 8 | 588.00 | 0 | 252031455، 252062016، 252084100، 252105378، 252109093، 252109136 |
| 302010001 | missing | 2 | 560.00 | 0 | 252109136، 262005827 |
| 309010101 | missing | 2 | 530.00 | 0 | 262003121، 262008615 |
| 305010302 | extra | 1 | 496.00 | 0 | 262008615 |
| 503010001 | missing | 1 | 488.00 | 0 | 252062016 |
| 503010003 | missing | 1 | 360.00 | 0 | 252062016 |
| 310010001 | missing | 2 | 276.00 | 0 | 262003121، 262008615 |
| 309010503 | missing | 2 | 258.00 | 0 | 252062016، 262003121 |
| 501010002 | missing | 1 | 238.00 | 0 | 252112159 |
| 504020001 | missing | 1 | 132.00 | 0 | 252112159 |
| 304010102 | qty | 2 | 117.00 | 0 | 262003121، 262008615 |
| 306020012 | missing | 3 | 42.00 | 0 | 252062016، 252109352، 262005827 |

## كل أمر

| الأمر | النوع | القسم | بنود الشهادة | مطابق | ناقص | زيادة | مش متدخل | المتوقع | المحرك | الفرق | ملاحظة |
|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---|
| 252008244 | 802 | held_out | — | — | — | — | — | 81,215.25 | 79,938.25 | -1,277.00 | تفاصيل البنود محجوزة |
| 252017451 | 444 | development | 19 | 6 | 6 | 1 | 6 | 1,373,476.30 | 1,343,630.30 | -29,846.00 | ناقص المصادر: — |
| 252031455 | 801 | development | 5 | 0 | 5 | 0 | 0 | 850.00 | 0.00 | -850.00 | ناقص المصادر: كروكي بأطوال الحفر (AS / NG / T)، بيان المستودع (المستخدم بالموقع) |
| 252062016 | 402 | development | 22 | 7 | 10 | 0 | 5 | 44,932.80 | 41,627.80 | -3,305.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 252084100 | 801 | development | 5 | 0 | 5 | 0 | 0 | 822.00 | 0.00 | -822.00 | ناقص المصادر: كروكي بأطوال الحفر (AS / NG / T)، قائمة UDS (الكمية الفعلية) وبيان المستودع (المستخدم بالموقع) — ومفيش حركات صرف SAP |
| 252087748 | 802 | held_out | — | — | — | — | — | 4,276.88 | 3,687.88 | -589.00 | تفاصيل البنود محجوزة |
| 252105378 | 801 | development | 4 | 0 | 4 | 0 | 0 | 446.00 | 0.00 | -446.00 | ناقص المصادر: كروكي بأطوال الحفر (AS / NG / T)، بيان المستودع (المستخدم بالموقع) |
| 252109093 | 402 | development | 7 | 1 | 4 | 0 | 1 | 1,091.00 | 607.00 | -484.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 252109136 | 402 | development | 16 | 6 | 5 | 0 | 4 | 10,978.36 | 9,992.36 | -986.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 252109352 | 806 | development | 7 | 3 | 2 | 0 | 1 | 2,043.75 | 1,873.75 | -170.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 252112159 | 401 | development | 5 | 0 | 5 | 0 | 0 | 602.00 | 0.00 | -602.00 | ناقص المصادر: كروكي بأطوال الحفر (AS / NG / T)، قائمة UDS (الكمية الفعلية) وبيان المستودع (المستخدم بالموقع) — ومفيش حركات صرف SAP |
| 252112714 | 402 | development | 9 | 3 | 4 | 0 | 1 | 742.95 | 248.95 | -494.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 252119001 | 802 | held_out | — | — | — | — | — | 16,847.36 | 16,551.36 | -296.00 | تفاصيل البنود محجوزة |
| 262003121 | 802 | development | 19 | 7 | 5 | 0 | 5 | 27,526.29 | 26,195.29 | -1,331.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 262004163 | 802 | held_out | — | — | — | — | — | 299.00 | 263.00 | -36.00 | تفاصيل البنود محجوزة |
| 262004489 | 802 | development | 4 | 1 | 1 | 0 | 1 | 511.00 | 499.00 | -12.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 262005318 | 802 | held_out | — | — | — | — | — | 719.10 | 675.10 | -44.00 | تفاصيل البنود محجوزة |
| 262005827 | 802 | development | 15 | 7 | 3 | 0 | 4 | 10,108.54 | 9,550.54 | -558.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 262005849 | 802 | held_out | — | — | — | — | — | 8,721.98 | 7,241.41 | -1,480.57 | تفاصيل البنود محجوزة |
| 262006330 | 802 | held_out | — | — | — | — | — | 38,324.98 | 36,254.98 | -2,070.00 | تفاصيل البنود محجوزة |
| 262008615 | 802 | development | 17 | 6 | 4 | 1 | 5 | 29,454.80 | 28,511.80 | -943.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 262008879 | 802 | development | 13 | 7 | 1 | 0 | 4 | 13,699.14 | 13,467.14 | -232.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |
| 262012833 | 802 | development | 15 | 7 | 1 | 0 | 6 | 7,286.44 | 7,006.44 | -280.00 | ناقص المصادر: بيان المستودع (المستخدم بالموقع) |

## الشكوك المكتوبة في ملفات golden (أوامر التطوير، من HORUS، للعلم)

- **252017451:** 8121150 joint: material list p5 planned 0, actual 7, balance -7; statement bills 305020102 = 7 (= actual). It is absent from the warehouse screen p6. ADR-020 (planned 0 -> not billed) contradicts this approved packet - see OPEN in the test.
- **252017451:** 8121151 O/D term: material list p5 planned 51 actual 0; warehouse screen p6 shows planned 0, issued 51, actual 51. Statement 305020402 absent (= 0). Kept the material-list values.
- **252017451:** 304040201 (extra for MV/LV cable to an overhead/pole) = 264 m: no cell on the quantity sheet p8/p9 and no engine rule -> manual item.
- **252017451:** 201060004 (pole guard) and 302010002 (6-way ducts, sheet p9 shows 114) are manual on the sheet.
- **252017451:** sheet p8 segment 1: maintained street width (عرض الشارع المصان) 2, استخدام الفراده = نعم; MV depth 0.8 on all rows.
- **252031455:** meter order: no trench sheet; only the material rows that can feed an engine item (LV cable) are transcribed, equipment/lugs/grounding rows omitted (no mapping).
- **252031455:** 8111005 planned 2 actual 5 but no 304010101 billed: proves exclude_wo_types 801 (planned > 0, so ADR-020 alone does not explain it).
- **252062016:** Tile segment (row 5) also has tile width العرض=0.4 and بردورات الأرصفة=نعم (curbs); no JSON key for these. They drive 306020012=0.4 (curb repair).
- **252062016:** Sheet 304010102=110 appears twice on page 8 (in LV 300mm row and in التمديد column) - same value, recorded once.
- **252062016:** Sheet page 1 shows 301010308=90 (tile/concrete surcharge %) though tile length is only 2 m; transcribed as printed.
- **252062016:** Lab certificate total 918.00 SAR; lab items have consultant price 0 in statement.
- **252084100:** meter order: no trench sheet; only the material rows that can feed an engine item (LV cable) are transcribed, equipment/lugs/grounding rows omitted (no mapping).
- **252105378:** meter order: no trench sheet; only the material rows that can feed an engine item (LV cable) are transcribed, equipment/lugs/grounding rows omitted (no mapping).
- **252105378:** 8111005 planned 2 actual 5, no 304010101 billed (exclude_wo_types 801).
- **252109093:** Quantity-sheet header prints النوع=802 while file name and statement/material headers say 402; wo_type kept as 402.
- **252109093:** Sheet 304010101=16 appears twice on page 7 (in LV 70mm row and in التمديد column) - same value, recorded once.
- **252109136:** Tile segment has tile width العرض=0.4 (no JSON key); 306020005=0.32 = 0.8 x 0.4.
- **252109136:** Sheet 302010001=8 (crossing pipes, 4-way LV) has no corresponding input in the segment table; entered manually on the sheet.
- **252109136:** Statement S/N column skips 8 (goes 7 -> 9); no line appears missing (totals reconcile).
- **252109136:** Sheet 304010101=39 appears twice on page 8 (LV 185mm row and التمديد column) - recorded once.
- **252109352:** Tile segment (بلاط, 1 m) has tile width (العرض) 0.4 and column 'بردورات الأرصفة' (curbs) = نعم; neither has a JSON key. Curbs flag drives 306020012 = 0.4.
- **252109352:** Tile type cell is truncated on the sheet ('...ريد وتركيب بلاط أرصفة سيراميك أوميزايك'); normalized to the ceramic/mosaic option, consistent with 306020005 on sheet page 2.
- **252112159:** meter order: no trench sheet; only the material rows that can feed an engine item (LV cable) are transcribed, equipment/lugs/grounding rows omitted (no mapping).
- **252112159:** 8111006 planned 0 actual 5: not billed (ADR-020 and exclude_wo_types 401).
- **252112714:** Tile segment has tile width العرض=0.4 (no JSON key); 306020003=0.4 = 1 x 0.4.
- **252112714:** Sheet 304010101=7 appears twice on page 7 (LV 70mm row and التمديد column) - recorded once.
- **262003121:** Tile rows (بلاط) show tile width العرض = 0.4 on the sheet; no schema key for it, not recorded in segments.
- **262003121:** 301010308 (tile/concrete surcharge) is a percentage (135 %), recorded as 135.
- **262003121:** Consultant total printed 3,303.2; sum of printed rounded line values is 3,303.1 (rounding).
- **262003121:** As-built drawing page not identified (not needed).
- **262005827:** Tile type cells are truncated on the scan; row 1 (2.5 m) read as interlock remove-and-reinstall (matches 306020001 = 2.5 x 0.4 = 1.00), row 2 (2 m) as ceramic/mosaic supply (matches 306020005 = 2 x 0.4 = 0.80).
- **262005827:** Tile rows: tile width 0.4 on both; the 2.5 m interlock row also has برودورات الأرصفة = نعم (gives 306020012 = 0.40). Neither has a schema key.
- **262005827:** 302010001 (crossing ducts, 6 m) appears on sheet p2 and statement; no input field for it in the segment schema.
- **262005827:** Page 3 milling approval form shows 32.8 m x 1.60 m = 52.48 m2 (4,513.28 SAR) while sheet/statement 306010004 = 54.28; 54.28 is the approved quantity used.
- **262005827:** Consultant total printed 1,213.0; sum of rounded line values 1,213.1 (rounding).
- **262008615:** tile rows show only 'وإعادة تركيب بلاط أرصفة من نوع الانتر...' (cell truncated); normalized to the خلع وإعادة تركيب انترلوك option, consistent with 306020001=2.56 on page 2
- **262008615:** tile rows also carry a tile width (العرض) of 0.4 m, which has no key in the segment format (6.4 m x 0.4 = 2.56 m2)
- **262008615:** 301010308 (tile/concrete surcharge %) = 288 on the sheet and statement (unit %, unit cost 0.07, consultant 0.0084)
- **262008615:** statement and material list give location الصالحية while the sheet says الرحمانية; lab certificate says الرياض
- **262008615:** statement consultant column is rounded to 0.1 per line; consultant_total 3534.6 is the printed value
- **262008879:** tile row text is truncated ('...ريد وتركيب بلاط ارصفة سيراميك أوميزاي...'); normalized to سيراميك أوميزايكو, consistent with 306020005=0.48 on page 2
- **262008879:** tile row (1.2 m) and the صبات row (1.6 m) imply a 0.4 m width; the tile row shows العرض 0.4, the صبات row has no width printed; no key for tile width in the format
- **262008879:** statement consultant column is rounded to 0.1 per line; consultant_total 1643.9 is the printed value
- **262012833:** both tile rows have truncated type text ('...ريد وتركيب بلاط ارصفة سيراميك أوميزاي...' and '...وإعادة تركيب بلاط أرصفة من نوع الانتر...'); normalized to ceramic and خلع وإعادة تركيب انترلوك, consistent with 306020005=0.40 and 306020001=0.60 on page 2
- **262012833:** tile rows carry tile width (العرض) 0.4 m, which has no key in the segment format
- **262012833:** statement contractor line for 301010308 is 7.875 (112.5 x 0.07, unrounded); statement consultant column is rounded to 0.1 per line; totals are the printed values

