# تطبيق المرحلة 1 (الخطوة 9) على قاعدة البيانات الحقيقية

- القاعدة: `mi_pro`
- البداية: 2026-12-07 01:19:48 — النهاية: 2026-12-07 01:22:26 — النتيجة: **OK - every step exited 0**
- ترتيب الخطوات مقروء من `$pendingSteps` في `tests/run_tests.ps1` (من غير خطوات الاختبار ونسخ `--dry-run`).
- لقطة قبل: `D:\mi-pro\docs\reports\phase1_step9_apply_before_snapshot.md` (2026-12-07 01:22) — لقطة بعد: `D:\mi-pro\docs\reports\phase1_step9_apply_after_snapshot.md` (2026-12-07 01:22)
- السجل الكامل: `D:\mi-pro\storage\logs\phase1_step9_apply.log`
- **النسخة الاحتياطية (BackupService):** `D:\mi-pro\storage\backups\mi_pro_20261207_011948.sql` — SHA-256 `39675d805d1f9a9e0b2e3c4ef4ab3285abf43b893693976f94bc8acac5195b7b` — اختبار الاسترجاع: نجاح اختبار الاستعادة الفعلي: تم استرجاع 31 جدولاً (48415 صفاً) والتحقق من بصمة SHA-256 بنجاح.
- **نسخة mysqldump (بايت بايت، فيها routines وtriggers):** `D:\mi-pro\storage\backups\mi_pro_phase1_step9_20261207_012147.sql` — SHA-256 `b7f9a928ca32f7552fe3a026751a7c5ac0257603fd5a92e6f34b22897831f169` — اتسترجعت في `mipro_restore_check` وعدد الصفوف اتقارن جدول جدول: **مطابق** (31 tables / 48417 rows restored into mipro_restore_check, every table's row count equal to mi_pro at dump time)

## الملخص

| البند | قبل | بعد | الفرق |
|---|---|---|---|
| عدد الأوامر (المقايسات) | 65 | 65 | 0 |
| **إجمالي الموانع** | 413 | 404 | -9 |
| أخطاء قواعد | 68 | 67 | -1 |
| بنود غير مراجعة | 122 | 114 | -8 |
| أسئلة مانعة بلا إجابة | 223 | 223 | 0 |
| أوامر مختلفة عن أولاب | 5 | 5 | 0 |
| أوامر عليها D-12B | 1 | 1 | 0 |
| أوامر عليها V-31 | 2 | 2 | 0 |
| مجموع إجمالي المقاول | 11,081,373.12 | 11,081,373.12 | +0.00 |
| أوامر اتغيرت | | 1 | |

- ملخص اللقطة قبل: 65 أمر — إجمالي الموانع 413 — أوامر مختلفة عن أولاب 5 — D-12B على 1 أمر — V-31 على 2 أمر.
- ملخص اللقطة بعد: 65 أمر — إجمالي الموانع 404 — أوامر مختلفة عن أولاب 5 — D-12B على 1 أمر — V-31 على 2 أمر.

## أمر 172

| | # | رقم الأمر | النظام: نوع / عقد / سنة | أولاب | إجمالي المقاول | أخطاء قواعد | غير مراجع | أسئلة مانعة | **الموانع** | D-12B / V-31 |
|---|---|---|---|---|---|---|---|---|---|---|
| قبل  172 | 262089911 | 430 / 4400023690 / 2026 | 430 / 4400023690 / 2026 ✓ | 794,361.46 | 1 | 8 | 5 | **14** | V-31:warning |
| بعد  172 | 262089911 | 430 / 4400023690 / 2026 | 430 / 4400023690 / 2026 ✓ | 794,361.46 | 0 | 0 | 5 | **5** | V-31:warning |

## الخطوات

| # | الخطوة | كود الخروج | الوقت (ث) | سطر النتيجة | تقرير الخطوة |
|---|---|---|---|---|---|
| 1 | `database\migrations\007_olap_staging.php` | 0 | 0.2 | APPLIED MIGRATION 007 on DB=mi_pro | stdout بس (في السجل) |
| 2 | `scripts\import_olap.php` | 0 | 12 | IMPORTED on DB=mi_pro: jobs upserted=22336, types upserted=67 / موقف_أوامر_عمل_مقاول.xlsx sha256:89b8823c8b1d1f74 + مراجعة_مقايسات_التوزيع.xlsx sha256:b2dbc7113425e4ba | stdout بس (في السجل) |
| 3 | `database\migrations\009_work_order_composite_key.php` | 0 | 0.2 | APPLIED MIGRATION 009 on DB=mi_pro: already applied | stdout بس (في السجل) |
| 4 | `database\migrations\010_olap_work_order_headers.php` | 0 | 0.5 | APPLIED MIGRATION 010 on DB=mi_pro: existing changed=0 unchanged=60 exceptions=5 inserted=0 held_back=10 refreshed=0 (0.34s) | `D:\mi-pro\docs\reports\migration010_mi_pro_apply.md` |
| 5 | `database\migrations\005_p02_question_codes_and_catalog.php` | 0 | 0.2 | APPLIED MIGRATION 005 on DB=mi_pro | stdout بس (في السجل) |
| 6 | `database\migrations\008_catalog_2021_completion.php` | 0 | 0.2 | APPLIED MIGRATION 008 on DB=mi_pro: {"already":224} skipped=0 | stdout بس (في السجل) |
| 7 | `database\migrations\011_site_answer_rows.php` | 0 | 1.4 | APPLIED MIGRATION 011 on DB=mi_pro: answers_moved=0 rows_synced=0 boq_archived=0 trench_archived=0 trench_boq_recalc=0/0 template_archived=0 totals_fixed=0 rules_changed=0/65 exceptions=0 review_carried=0 unreviewed_172=8 (1.3s) | `D:\mi-pro\docs\reports\migration011_mi_pro_apply.md` |
| 8 | `database\migrations\012_site_question_split.php` | 0 | 0.7 | APPLIED MIGRATION 012 on DB=mi_pro: questions_updated=0 questions_added=0 rule_registered=0 v38_flagged=0 orders_reevaluated=0 new_blocking_orders=1/65 (0.5s) | `D:\mi-pro\docs\reports\migration012_mi_pro_apply.md` |
| 9 | `database\migrations\013_trench_review_inheritance.php` | 0 | 1.3 | APPLIED MIGRATION 013 on DB=mi_pro: inherited=8 not_inherited=0 recalculated=0 backfilled=91 backfill_planned=91 totals_fixed=0 rules_changed=1 exceptions=0 blockers=413->404 (1.1s) | `D:\mi-pro\docs\reports\migration013_mi_pro_apply.md` |
| 10 | `database\migrations\014_site_answer_trench_overlap_rule.php` | 0 | 0.2 | APPLIED MIGRATION 014 on DB=mi_pro: rule_registered=1 v39_orders=0 orders_reevaluated=0 approved_skipped=0 (0s) | `D:\mi-pro\docs\reports\migration014_mi_pro_apply.md` |

## الأوامر اللي اتغيرت (1)

| # | رقم الأمر | النوع | العقد | السنة | أولاب | إجمالي المقاول | أخطاء قواعد | غير مراجع | أسئلة مانعة | **الموانع** | D-12B / V-31 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 172 | 262089911 | 430 | 4400023690 | 2026 | ✓ | 794,361.46 | 1 → **0** | 8 → **0** | 5 | 14 → **5** | V-31:warning |

