# الدفعة 33: القياس على نسخة golden

**التاريخ:** 2026-12-11، والمنفّذ ultra، والفرع `wip-b33`.

**النسخة:** `mipro_test_b33g` (نسخة خاصة اتمسحت في الآخر). اتعملت بالشكل ده:
1. نسخة من `mipro_golden`.
2. اتطبّق عليها الـ 16 خطوة المعلّقة من `$firstApplyOnClone` في `tests/run_tests.ps1`، بنفس طريقة `scripts/g2_compare.ps1`.
3. كود الأساس هو 1c56bfd9، والمرفقات `storage/test_uploads` (قراءة بس).

ما حدش لمس mi_pro.

## recalc_all --dry-run

| الكود | السطر |
|---|---|
| الأساس 1c56bfd9 | `RECALC DRY-RUN … scope=65 excluded=20 synced=0 changed_orders=0 rules_changed=63 … total_before=0 total_after=0 gate_approved=OK gate_30pct=OK gate_50k=OK gate_catalog=OK gate_item50k=OK g1_lines=0` |
| الفرع wip-b33 | `RECALC DRY-RUN … scope=65 excluded=20 synced=0 changed_orders=0 rules_changed=63 … total_before=0 total_after=0 gate_approved=OK gate_30pct=OK gate_50k=OK gate_catalog=OK gate_item50k=OK g1_lines=0` |

`rules_changed=63` موجود في الاتنين، وده سببه إن القواعد في golden أقدم من المحرك. يعني مش من الدفعة دي.

## أثر الدفعة نفسها

الخطوات:
1. `recalc_all --apply` بكود الأساس.
2. وبعده `recalc_all --apply` بكود الفرع على نفس النسخة.

| البند | النتيجة |
|---|---|
| سطر الفرع | `changed_orders=0 rules_changed=0 total_before=0 total_after=0` |
| الإجمالي والحالة لكل الأوامر (22,336) | ولا أمر اتحرك |
| الجاهزية | ولا أمر اتحرك، فبوابة الجاهزية في الدفعة 33 هي «مفيش حركة» |
| `wo_warnings` (أمر × قاعدة × شدة) | نفس العدد بالظبط |
| الأوامر المحمية على النسخة | #4 6173404.77 / 739076.25، #16 700208.40 / 84025.00، #46 5603.45 / 371.29، #74 2505189.26 / 298943.31، #172 1151528.74 / 77084.86، #173 3347334.05 / 401680.08، و#21772 0.00 / 0.00 (golden أقدم من جولة اختبار الخروج 2، وعلى live 2586.00 / 310.32) |

## عدّاد «الأخطاء الحرجة المفتوحة» (getPortfolioSummary.blocking_errors)

| النسخة | كود الأساس | كود الفرع (blockingErrorSql) |
|---|---|---|
| golden + الخطوات المعلّقة، قبل recalc_all | 82 | 22 |
| بعد recalc_all | 82 | 22 |

غير المؤكد (`unverified_items`) فضل 113 في الكل، ومتوسط الجاهزية ما اتغيرش بين الأساس والفرع. المنسّق قاس على mi_pro إن العدّاد بينزل من 83 لـ 22، ودي محتاجة قياس على نسخة من live.

## S-04 (البند a)

- الاقتراحات بس اللي بتتغير، وكارت S-04 بيفضل tier C، و`BoqPreparationService::stageable` عمره ما بيجهّزه. فالفلوس 0.
- على النسخة دي، #21772 ما فيهوش مستندات (golden أقدم من الرفع)، فالكارت فضل 309010102 بالكودين. التحقق اتعمل على fixture صفحة اختبار الخروج (ص4، 8312027 «المنفذ ?») في `tests/team/b33_s04.php`، والنتيجة 309010101.
