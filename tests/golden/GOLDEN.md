# اللقطة الثابتة للاختبارات `mipro_golden` (المبدأ ب-2)

الاختبارات (`tests\run_tests.ps1`) بتشتغل على `mipro_test`، وده بيتعمل نسخة من `mipro_golden`، **مش من الحي**.
يعني لو حد ضغط زرار على الحي، الاختبارات اللي فيها أرقام ثابتة مش هتقع. أما تغييرات الحي، فبتطلع في تقرير الانحراف
`scripts\drift_report.php` (`docs\reports\drift_<التاريخ>.md`)، وده تقرير وبس، مش اختبار.

## اللقطة الحالية = الحي المعتمد بعد دفعة 8

- **ما اتاخدتش من الحي الحالي.** الحي اتغير من الواجهة بعد دفعة 8 (الساعة 22:04:53، الحدث 1763، «حفظ أعداد الكروكي» على 172).
- **الطريقة:** `scripts\golden_snapshot.ps1 -Mode build`
  1. `storage\backups\mi_pro_batch8_apply_20261208_212204.sql` (نسخة mysqldump بايت بايت من الحي قبل خطوات دفعة 8 بثواني،
     SHA-256 `0480ca6fde6630df5a1c03af04b318877e6ccf33d3219a1e1e48ee57ce211033`، ومسجلة في `docs\reports\batch8_mi_pro_apply.md`)
     اتسترجعت في قاعدة مؤقتة `mipro_golden_build`.
  2. اتشغلت عليها ترقيات دفعة 8 بالترتيب وبنفس طريقة `scripts\apply_batch.ps1 -Batch 8` (php من غير args، و`MIPRO_DB_NAME` = القاعدة المؤقتة):
     029، و030، و031، و032.
  3. الأرقام اتراجعت (`-Expect`): 172 = 1,157,761.74 / 78,666.86، و#74 = 2,576,651.26 / 307,523.85، و#4 = 4,573,114.02،
     و#16 = 302,521.90، و#46 = 5,715.00، و#173 = 2,146,587.40.
  4. القاعدة المؤقتة اتعملها dump (بايت بايت، واتسترجع في قاعدة فحص وعدد الصفوف اتقارن جدول جدول) في `storage\backups\golden\`،
     واتحمّل في `mipro_golden`، والقاعدة المؤقتة اتشالت.
- **الـ checksum:** في سجل اللقطات تحت وفي `tests\golden\golden.json`:
  - SHA-256 لملف الـ dump بتاع اللقطة.
  - بصمة البيانات: عدد الصفوف و`CHECKSUM TABLE … EXTENDED` لكل جدول، وSHA-256 للبصمة كلها.
- **الوقت:** `as_of` = وقت انتهاء دفعة 8 على الحي (2026-12-08 21:23:02). `built_at` = وقت عمل اللقطة.
  و`audit_max_id` = آخر حدث في `audit_events` جوه اللقطة. تقرير الانحراف بيعتبر أي حدث على الحي بعده «جديد».

أمر البناء اللي اتشغل:

```
powershell -ExecutionPolicy Bypass -File scripts\golden_snapshot.ps1 -Mode build `
  -SourceDump storage\backups\mi_pro_batch8_apply_20261208_212204.sql `
  -SourceSha 0480ca6fde6630df5a1c03af04b318877e6ccf33d3219a1e1e48ee57ce211033 `
  -Steps database\migrations\029_version_items_planned_qty.php,database\migrations\030_archive_readded_307020002_order74.php,database\migrations\031_archive_sketch_push_order172.php,database\migrations\032_order172_recon_lines.php `
  -Expect "172=1157761.74/78666.86;74=2576651.26/307523.85;4=4573114.02;16=302521.90;46=5715.00;173=2146587.40" `
  -AsOf "2026-12-08 21:23:02" -Reason "state of live mi_pro after batch 8 (docs/reports/batch8_mi_pro_apply.md)"
```

## كل تشغيل اختبارات

`tests\run_tests.ps1` بيشغّل `scripts\golden_snapshot.ps1 -Mode verify` الأول. ولو `mipro_golden` مش موجودة أو بصمتها اتغيرت،
بتتحمّل تاني من ملف الـ dump المسجل (بعد التأكد من الـ SHA-256 بتاعه)، وبعدين `mipro_golden` بتتنسخ في `mipro_test`.
الحي (`mi_pro`) ما بيتقريش خالص في التشغيل العادي.

## تحديث اللقطة بعد أي دفعة تطبيق

بعد ما دفعة تتطبق على الحي (`scripts\apply_batch.ps1 -Mode apply`) وتنجح، **وقبل ما حد يشتغل على الواجهة**:

1. شيل ترقيات الدفعة من `$notYetLive` في `tests\run_tests.ps1` (زي التعليقات اللي هناك).
2. شغّل:
   `powershell -ExecutionPolicy Bypass -File tests\run_tests.ps1 -RefreshGolden -GoldenReason "after batch N (docs/reports/batchN_mi_pro_apply.md)"`
   - ده بيعمل `scripts\golden_snapshot.ps1 -Mode refresh`، يعني mysqldump للحي (قراءة بس) واسترجاع فحص، وبعدين `mipro_golden`.
   - وبيزوّد سطر في السجل تحت، ويحدّث `golden.json`، وبعدين يشغّل الاختبارات كلها على اللقطة الجديدة.
3. اعمل commit لـ `tests\golden\GOLDEN.md` و`golden.json` مع الدفعة، وبعدين شغّل `tests\run_tests.ps1` العادي من تاني
   (بوابة `scripts\Deploy-Live.ps1` بترفض أي ملف تحت `tests\` اتكتب بعد بداية التشغيل).

`-RefreshGolden` ممنوع في أي وقت تاني، لأنه بياخد ضغطات الواجهة على الحي جوه بيانات الاختبار.

## نسخة حالة الحي للترقيات اللي لسه ما اتطبقتش (`$notYetLive`)

فيه ترقيات بتتكتب على حالة الحي **بعد** اللقطة، زي 033 (دفعة 9): دي بترجّع السطر 1157 اللي اتأرشف في حفظ 22:04:53.
الترقيات دي ما ينفعش تشتغل على `mipro_test`، لأن اللقطة لسه فيها السطر 1157 نشط و172 = 1,157,761.74.
عشان كده `tests\run_tests.ps1` بيعدّيها على `mipro_test`، وبعدين في الخطوة 2e بيشغّلها (dry-run، وبعده أول تطبيق، وبعده إعادة تشغيل
لازم ما تغيّرش حاجة) على `mipro_preapply`. و`mipro_preapply` دي بتتسترجع من نسخة **ثابتة** للحي:

| الوقت | الطريقة | الملف | SHA-256 | جداول / صفوف | لمين |
|---|---|---|---|---|---|
| 2026-12-08 23:43:17 | `scripts\golden_snapshot.ps1 -Mode capture` (mysqldump للحي، قراءة بس، واسترجاع فحص) | `storage\backups\golden\mi_pro_livestate_20261208_234301.sql` | `6b6c6bc9e1938bb9ca14a5fe5992a9b8117e15cbd675a46413f96404c7cfe625` | 37 / 49114 | 033 (دفعة 9). الحي وقتها: 172 = 1,136,044.74 / 77,220.96، وآخر حدث 1765 |

لو اتكتبت ترقية جديدة على حالة حي أحدث: اعمل `-Mode capture`، وحط الملف والـ SHA-256 في `$liveStateDump` / `$liveStateSha256`
في `tests\run_tests.ps1`، وزوّد سطر هنا. وبعد ما الدفعة تتطبق وتعمل `-RefreshGolden`، الترقية تطلع من `$notYetLive`.

## سجل اللقطات

| built_at | الطريقة | as_of | ملف الـ dump | SHA-256 للـ dump | بصمة البيانات (SHA-256) | جداول / صفوف | audit_max_id | أرقام الأوامر (مقاول/استشاري) | السبب |
|---|---|---|---|---|---|---|---|---|---|
| 2026-12-08 23:32:46 | build | 2026-12-08 21:23:02 | `mipro_golden_build_golden_20261208_233219.sql` | `6313eb7d5136c0ba7e0122d9ba79f0015bb6e7ce3801827ca53f1559dfb2d79b` | `1980a1bf781a50ebc1221608e6dd1c6d56a89b6e58910cf9c258a854ae5a35dd` | 37 / 49108 | 1762 | #172 1157761.74/78666.86; #74 2576651.26/307523.85; #4 4573114.02/548773.69; #16 302521.90/35828.98; #46 5715.00/364.00; #173 2146587.40/256502.05 | state of live mi_pro after batch 8 (docs/reports/batch8_mi_pro_apply.md) |
| 2026-12-09 02:02:11 | refresh (from live) | 2026-12-09 02:01:39 | `mi_pro_golden_20261209_020139.sql` | `d10930986ba82305165273553abf8bde5b31505b5b768a6f1199b097f81bd541` | `7473a7b7cce25fdd673ce22c90e31bc68ff739fce12ab13f66864f8a11fd4e73` | 37 / 49129 | 1771 | #172 1157761.74/78666.86; #74 2576651.26/307523.85; #4 4573114.02/548773.69; #16 302521.90/35828.98; #46 5715.00/364.00; #173 2146587.40/256502.05 | after batch 9 (docs/reports/batch9_mi_pro_apply.md, 033 on live 2026-12-09 01:57) |
| 2026-12-09 14:21:59 | refresh (from live) | 2026-12-09 14:21:35 | `mi_pro_golden_20261209_142135.sql` | `5b30554030997a70424f3c1416dec1830dae70e8df7fe03e03c5ec371f70d5f8` | `3747c3ec1c1d0e0c197274e9ce44cb97b020b1938e15469b8b1cf1c6d19dd44b` | 37 / 49443 | 2012 | #172 1159951.74/77084.86; #74 2576651.26/307518.75; #4 4573114.02/548773.69; #16 302521.90/35828.98; #46 5715.00/364.00; #173 2146587.40/256498.37 | after batch 10 (docs/reports/batch10_mi_pro_apply.md) |
| 2026-12-09 20:50:03 | refresh (from live) | 2026-12-09 20:49:43 | `mi_pro_golden_20261209_204943.sql` | `078a901e7b6fa46ac65910e4471398aed04bddca773e97a434e288f15b20f537` | `069658168aaea6698d9534cb54468600f7650697c4d5b24e21c97b4895efd547` | 37 / 49528 | 2036 | #172 1159951.74/77084.86; #74 2576651.26/307518.75; #4 4573114.02/548773.69; #16 302521.90/35828.98; #46 5715.00/364.00; #173 2146587.40/256498.37 | after batch 12 (docs/reports/batch12_mi_pro_apply.md) |
| 2026-12-09 22:00:32 | refresh (from live) | 2026-12-09 22:00:05 | `mi_pro_golden_20261209_220005.sql` | `06cdba67929ad5f9b0590b4addbfe8b025a21f70551eb6897b9b03ca4bc1788f` | `b5a20bcd312b767c9d04d5f68aa1b5bac0fdfaf3324749bee148079dba45fd10` | 42 / 49531 | 2038 | #172 1159951.74/77084.86; #74 2576651.26/307518.75; #4 4573114.02/548773.69; #16 302521.90/35828.98; #46 5715.00/364.00; #173 2146587.40/256498.37 | after batch 13 (docs/reports/batch13_mi_pro_apply.md) |
| 2026-12-10 02:21:50 | refresh (from live) | 2026-12-10 02:21:33 | `mi_pro_golden_20261210_022133.sql` | `cef94343422b5f29057ee68daed07d277dff0555d41c8ac283d4fdff39a25f93` | `4e51838f631ff8d73b55125c887fb4f8a79c8b461068b91121dbd2fcab0ac725` | 42 / 49659 | 2149 | #172 1151528.74/77084.86; #74 2576651.26/307518.75; #4 4573114.02/548773.69; #16 302521.90/35828.98; #46 5715.00/364.00; #173 2146587.40/256498.37 | after batch 14 (docs/reports/batch14_mi_pro_apply.md) |
| 2026-12-10 12:58:18 | refresh (from live) | 2026-12-10 12:57:58 | `mi_pro_golden_20261210_125759.sql` | `3db67a67a2383a8628f68f61081086c2a2a98561d3bb20a9e9453be69bd9fe66` | `96b5ebd4e51bd8e558d7f858fee2b00cd3addea7772d317ed5960f78736164b4` | 44 / 49889 | 2257 | #172 1151528.74/77084.86; #74 2505189.26/298943.31; #4 4573114.02/548773.69; #16 700208.40/84025.00; #46 5292.80/338.56; #173 3347334.05/401680.08 | after batch 20 (docs/reports/batch20_mi_pro_apply.md, live 3a4145a6 12:56; 21 = docs/reports/batch21_mi_pro_apply.md) |
