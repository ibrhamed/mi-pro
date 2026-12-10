# الدفعة 22 — تصاريح بلدي صامتة (V-33 / D-13 / D-08B)، بنود المختبر الـ 17، وdecided_by

- **الحساب:** ultra، 2026-12-10، فرع `wip-b22` (من `2dbcb2f2` + `8a068789` من main)، قاعدة الشغل `mipro_wt_b22` (نسخة mysqldump من mi_pro بعد الدفعة 21، واتطبق عليها 075 الأول عشان تبقى زي live بعد الدفعة 20).
- **الفلوس:** ولا أمر اتحرك (077: changed_orders=0، وrecalc_all dry-run: changed_orders=0). #172 = 1,151,528.74 / 77,084.86 بالظبط.
- **الترتيب على live:** الدفعة 20 (075) الأول، وبعدين الدفعة 22. ولو 075 مش متطبقة، 077 بتسيب جزء decided_by وبتقول كده في التقرير، و075 بعدين بتكتب نفس الخريطة.

## A. تصاريح بلدي (L-10، المالك 2026-12-10 «ممنوع تصاريح بلدي في أي حساب أو مقارنة أو تنبيه»)

| الفحص | اللي اتعمل (`src/RulesEngine.php`) |
|---|---|
| V-33 | جزء «تصاريح الحفر (بلدي) مع وجود حفر إسفلتي» بقى تحت `!self::PERMIT_CHECKS_SILENCED` (:1735-1737). الأزبلت وصرفية SAP زي ما هم (block_155) |
| D-13 | `$permitDups = []` لما الصمت شغال (:601-606). الملفات المكررة لسه تحذير، والعنوان بقى «تم رصد مرفقات مكررة داخل الحزمة» (:639) |
| D-08B | الفرع كله تحت `!self::PERMIT_CHECKS_SILENCED` (:443-449) |

- نفس آلية V-11 في الدفعة 20: الكود محفوظ للمرحلة 3، والصمت بثابت واحد `RulesEngine::PERMIT_CHECKS_SILENCED` (:1817-1828، الـ docblock اتحدّث).
- في `src/RuleRegistry.php`، الـ formula بتاعة V-33 وV-13 بتقول إن جزء التصاريح صامت. وV-08B بقى info وصامت. والقاعدة ما اتمسحتش، و`is_active` فضل 1.
- 077 عملت نسخة جديدة لكل قاعدة في `rule_versions`: ‏V-33 v2، وV-13 v2، وV-08B v2 (warning ← info)، وS-07 v3 (source_ref).

### فحص D-08B: هل بيحدد رقم العقد أو سنة الأسعار؟ **لأ.**

- **سنة الأسعار:** `CatalogRepository::detectPriceYear` / `contractPriceYear` (`src/CatalogRepository.php:588-624`) بتقرا `work_orders.contract_no` بس، من `CONTRACT_PRICE_YEARS`. والرقم ده جاي من رأس الأمر (أولاب، migration 010) أو من إدخال الأمر.
- **رقم العقد اللي في التصريح:** `OcrService::parseBaladyPermits` (`src/OcrService.php:680`) بياخد أول 4400xxxxxx في نص **أي** مرفق، وبيطلّعه كبند OCR اسمه `CONTRACT:` (:232-237). البند ده بيستخدمه مكانين بس:
  1. D-08B (اللي اتصمت دلوقتي).
  2. `SubmissionPackDataBuilder` بند الحزمة 5 (:203-208)، وده بيقرا تحذير D-08B بس، وما بيكتبش عقد ولا سنة.
- **ولا مكان تاني** في `src/` بيقرا `CONTRACT:` أو بيكتب contract_no أو price_year من مرفق.
- **اختبار B22-1b:** مرفق فيه عقد 4400023690 على #74 (اللي عقده 4400014765): العقد فضل 4400014765 والسنة 2021، ومفيش D-08B.

### التنبيهات الحية قبل وبعد (mipro_wt_b22، كل الأوامر في النطاق = 66، تقييم في transaction واترجع)

| | قبل (كود 2dbcb2f2 + 075) | بعد (الدفعة 22 + 077) |
|---|---:|---:|
| كل الملاحظات | 371 | 369 |
| V-33 (كله) | 65 | 63 |
| **V-33 فيه «بلدي»** | **19** | **0** |
| D-13 | 0 | 0 |
| D-08B | 0 | 0 |
| أي ملاحظة فيها بلدي / تصريح / تصاريح | 19 | 0 |

- الـ 19 أمر: 16، و44، و45، و46، و47، و49، و51، و53، و54، و56، و57، و58، و59، و60، و61، و62، و63، و74، و173.
- منهم 2 كان V-33 عليهم بسبب التصاريح بس، فاتشالت (65 ← 63). والـ 17 التانيين لسه عليهم V-33 عشان الأزبلت أو صرفية SAP.
- recalc_all dry-run: ‏rules_changed=19، وchanged_orders=0.

## B. بنود المختبر الـ 17 (307010001–307050003)

- **الحالة قبل الدفعة:** كانوا متعلّمين `cancelled_in_2026 = 1` من migration 061 (الصفوف 1856–1872، المصدر «المقارنة» + UDSMtrlMnl2026D).
- **اللي اتعمل:** 077 قرت `Contracts.xlsx` نفسه (SHA-256 `3a56b3b5…5868`، نفس البصمة في `D:\HORUS ACOS\` وفي مجلد التنزيلات، الملف ما اتلمسش). كل كود من الـ 17 موجود في صف واحد بس على «العقد الموحد لعام 2021» بنفس `price_2021` (الصفوف 2407–2423)، ومفيش ولا صف «… 2026».
- **المرجع:** اتضاف على `cancelled_2026_ref` بنفس صيغة 061، مثلاً: « · تأكيد: Contracts.xlsx صف 2411 = «العقد الموحد لعام 2021» بس، مش في «العقد الموحد لعام 2026»». المرجع القديم ما اتمسحش.
- **المحرك:** كان أصلاً مش بيقترحهم على أمر 2026 (`CatalogRepository::isCancelledCodeForYear`، وده في `SmartSuggestionEngine` addCandidate :1456-1460 لكل مصدر: S-05 وشهادة المختبر والتاريخ)، ومش بيسعّرهم (`resolvePriceForOrder` = NULL). B22-3 بيثبت ده: أمر 2026 فيه شهادة مختبر وإسفلت ← صفر كروت مختبر، وأمر 2021 ← الكروت موجودة.
- **الأوامر:** مفيش ولا سطر منهم على أمر 2026. الموجود على #16 و#74 بس (2021)، وما اتلمسش.

## C. decided_by (المنسّق 2026-12-10، L-37)

| القاعدة | قبل | بعد |
|---|---|---|
| V-12D، وV-38، وT-04، وV-47 | owner | ai «موافقة عامة، مش قرار لكل قاعدة — محتاج تأكيد المالك» (الاقتباس القديم اتحفظ comment) |
| S-07 | owner | ai «المالك 2026-12-10 (L-10): شيل عدّ تصاريح بلدي (P2)؛ الباقي (P1 بالسطح): ai / موافقة عامة — محتاج تأكيد المالك» |
| K-02 | `CONFLICTS_LEDGER.md:68 L-34` | `:69 L-34` |
| S-13 | `:67 L-33` | `:68 L-33` |

- **عدد owner في الخريطة:** 15 ← 10. وفي جدول rules ‏9، لأن S-13 مش صف في الجدول.
- **الـ ledger:**
  - سطر L-37 اتوسّع لـ 13 قاعدة (الخمسة الجداد، و«محتاج تأكيد المالك»)، واتعدّل في مكانه من غير سطر جديد، فما فيش أرقام سطور اتزحزحت.
  - L-10 اتكتب فيه إن V-33 / D-13 / D-08B اتنفذوا.
  - اتضاف سطر في سجل التحديث.
- **B22-4** بيفحص إن كل اقتباس `CONFLICTS_LEDGER.md:N L-xx` في الخريطة واقع على السطر الصح.

## D. تنضيف

- `src/BoqPreparationService.php:117-121`: الـ docblock ما بقاش بيقول إن P2 بيتجهز على 402 / 430 / 441 / 460. بقى بيقول إن مفيش قاعدة بتستخدم `stageable: true` النهارده، وإن P1 اقتراح بس.
- `source_ref` بتاع S-07: «P1 حسب نوع الأمر وسطح الحفر (S-07) — 19 شهادة معتمدة، docs/supplementary_rules_derivation_2026-12-09.md §4 (من غير تصاريح بلدي، L-10)».

## run_tests.ps1 (طلب المنسّق)

- **اتشال تخفيف 010 ورجع الفحص الصارم:**
  - 010 اتشال من `$firstApplyOnClone`.
  - كود الفحص المحصور اتشال: `$scoped010Id`، و`Get-WoScopedSignature`، و`Assert-Scoped010FirstApply`، وسطور `$is010`، ومعاهم الـ comment.
  - الملف رجع زي `2dbcb2f2`، ومعاه سطرين comment بيقولوا كده.
- **الشرط:** الـ golden يتعمله refresh من live بعد نشر الدفعة 20 (`-RefreshGolden`) قبل التشغيل الكامل للدفعة 22.
- **077 في `$pendingSteps` و`$firstApplyOnClone`** (قرار المنسّق 2026-12-10)، ومعاها comment «remove after batch 22 is live + -RefreshGolden»:
  - التشغيل الكامل للدفعة 22 بيحصل بعد ما الدفعة 20 تبقى live والـ golden يتعمله refresh، فالـ golden هيبقى فيه 075 ومن غير 077.
  - الـ entry هو `077_….php --apply`. وrun_tests بيعمل أول dry-run بإنه يزوّد `--dry-run` على الـ entry، فـ 077 بقت تخلّي `--dry-run` يكسب على `--apply` لو الاتنين موجودين (قبل كده كانت بترفض الاتنين مع بعض بـ exit 1).
- **ليه B20-7 لسه بينجح:**
  - B20-7 بيعيد تشغيل 075 `--apply` ومستني changed=0. و075 بتعمل `syncDecidedBy()` بالـ `RuleRegistry::DECIDED_BY` الجديدة.
  - على golden فيه 075 بس، الإعادة دي كانت هتغيّر decided_by لـ 6 قواعد، والاختبار يفشل.
  - لكن 077 في `$pendingSteps`، والخطوات (2d) كلها بتتشال قبل السويتات. فأول apply لـ 077 بيعمل sync لـ decided_by قبل B20-7، وإعادة 075 بتلاقي القيم مظبوطة (changed=0).
  - 075 مش في `$pendingSteps`، فمحدش بيعيد تشغيلها قبل 077.
  - فحص نص القواعد في 075 (`M075_RULE_TEXT`) بيقارن العنوان والمعادلة والـ severity لـ V-11 وS-07 بس. و077 بتغيّر source_ref بتاع S-07 بس، فإعادة 075 مش بتعمل version جديد.
  - اتأكدت بالمحاكاة على `mipro_wt_b22_g` تحت.

## migration 077 على mipro_wt_b22

| التشغيل | النتيجة |
|---|---|
| `--dry-run` | state=before changed=27 changed_orders=0 rules=4 lab_refs=17 decided=6، واترجع |
| `--apply` | state=before changed=27 changed_orders=0 (‏`docs/reports/migration077_mipro_wt_b22_apply.md`) |
| `--apply` تاني | state=already changed=0 |
| `--dry-run` تاني | state=already changed=0 |
| `recalc_all --dry-run` | scope=66 excluded=20 synced=0 **changed_orders=0** rules_changed=19، وكل البوابات OK (‏`docs/reports/recalc_batch22_mipro_wt_b22_dryrun.md`) |

- **decided=6:** ‏V-12D، وV-38، وT-04، وV-47، وS-07، وK-02. وS-13 مش صف في جدول rules.

## apply_batch.ps1 -Batch 22

- ValidateSet ورسالة الـ throw.
- الخطوات: 077 `--apply` ← recalc_all.
- moneyNeutral:

  | الأمر | المقاول / الاستشاري |
  |---|---|
  | #4 | 4573114.02 / 548773.69 |
  | #16 | 700208.40 / 84025.00 |
  | #74 | 2505189.26 / 298943.31 |
  | #172 | 1151528.74 / 77084.86 |
  | #173 | 3347334.05 / 401680.08 |

- moneyGated = '0'، وسطر steps_source، وblock التعليق بنفس شكل الدفعة 20 / 21.

## الاختبارات (harness في الـ scratchpad على mipro_wt_b22، ومعاه سيرفر اختبار على 127.0.0.1:8122)

| Suite | النتيجة |
|---|---|
| B22 (‏1a، 1b، 2، 3، 4، 5، 6) | PASS |
| B20 | PASS (بعد تعديل B20-2a وB20-5 تحت) |
| B21 | PASS |
| O173 | PASS |
| O74 | PASS |
| P1E | PASS |
| A (lint، 205 ملف) | PASS |

**تعديلات الـ assertions** (كل واحد جنبه القرار والملف:السطر، ومفيش اختبار اتشال أو اتعمله skip):

- **AK E2** (`tests/EngineeringTestSuite.php` ~2408): D-08B ما بقاش info / warning، بقى مش موجود (L-10 `docs/CONFLICTS_LEDGER.md:39`).
- **Suite O D-13 / مستند 33**: D-13 على تصاريح مستند 33 بقى صامت في الحالتين (L-10). اتأكدت بـ probe على mipro_wt_b22: مفيش D-13 لما المستند متفعّل.
- **B20-2a**: عدد `!self::PERMIT_CHECKS_SILENCED && ` من 2 لـ 4 (L-10).
- **B20-5**: S-07 من owner لـ ai، وعدد owner من 15 لـ 10 (L-37 `docs/CONFLICTS_LEDGER.md:52`).
- **عدّادات النهاية:** «ALL 44 SUITES RAN» و«ALL 45 … PASSED».

**ما اشتغلش هنا:**
- Suite AK وSuite O كاملين: Suite O بيرفض أي قاعدة غير `mipro_test` في probe مستند 33، وAK محتاجة سياق السويتات اللي قبلها. ده شغل التشغيل الكامل.
- **تحذير قديم اتصلّح (طلب المنسّق):** B20-3b كان بيطبع `Undefined array key "contract_no"` من `src/SubmissionPackDataBuilder.php:208`. السطر بقى `(($order['contract_no'] ?? '') ?: 'غير محدد')`، ومفيش تغيير في السلوك: المفتاح الناقص والفاضي الاتنين بيطلعوا «غير محدد» زي الأول.

## محاكاة الحالة الجاية: `mipro_wt_b22_g` (= الـ golden بعد الدفعة 20)

- **البناء:** من `mi_pro_pre22.sql`، وبعدين 075 `--apply` وrecalc_all `--apply` **بكود الدفعة 20** (`git archive 2dbcb2f2`). يعني decided_by فيه القيم القديمة: 075 = changed=1067، وrecalc = changed_orders=0.
- **الخطوات بترتيب run_tests (2d).** الـ signature = عدد الصفوف وCHECKSUM لكل جدول، من غير صفوف الباك أب:

  | الخطوة | النتيجة | الـ signature |
  |---|---|---|
  | 010 (إعادة صارمة) | existing changed=0 inserted=0 refreshed=0 | زي ما هي |
  | 077 `--apply --dry-run` | DRY-RUN changed=27 (rules=4 lab_refs=17 decided=6)، واترجع | زي ما هي |
  | 077 `--apply` (أول مرة) | state=before changed=27 changed_orders=0 #172=1,151,528.74/77,084.86 | audit_events، contract_items، rule_versions، rules |
  | 077 `--apply` (إعادة) | state=already changed=0 | زي ما هي |
  | recalc_all `--dry-run` | changed_orders=0 rules_changed=19 | زي ما هي |
  | recalc_all `--apply` (أول مرة) | changed_orders=0 rules_changed=19 (الـ 19 أمر بتوع V-33 «بلدي») | wo_warnings، work_orders (readiness) |
  | recalc_all `--apply` (إعادة) | changed_orders=0 rules_changed=0 | زي ما هي |

- **السويتات على `mipro_wt_b22_g`** (harness، وسيرفر 127.0.0.1:8122): A، وP1E، وO74، وO173، وB21، و**B20** (ومعاه B20-7: إعادة 075 بعد 077 = changed=0)، و**B22**، كلهم PASS، ومن غير تحذير `contract_no`.

## Suite AX على 74 (طلب المنسّق، بعد دمج main 3a4145a6)

- بعد شيل P2، `$axRawAll` بقت `[]`، ففحص `withoutRejected` عليها ما بقاش بيختبر حاجة.
- **اتضاف فحص حقيقي:** قائمة مصطنعة `[309010515, 0307020002, 304010102]` بتعدّي على `withoutRejected` مع `$axRej74 = rejectedSuggestionCodes(74)` الحقيقية. النتيجة: 309010515 و0307020002 بيقعوا، و304010102 بيفضل.
- ده بيحمي قاعدة الأمان «رفض أي شخص على 74 ما بيرجعش يتجهّز تاني».
- اتشيّك على `mipro_wt_b22_g` و`mipro_wt_b22`: PASS، و`rej74` = [309010515، 307020002].

## مفتوح / محتاج قرار

- **عنوان قسم الحزمة رقم 4** (`src/SubmissionPackDataBuilder.php:244`، «4. الكروكي المنفذ (As-Built) وتصاريح الحفر (بلدي)»): اتساب — عنوان مستند، مستني قرار المالك لو عايز يشيله.
- **الخمس قواعد (L-37):** `ai` لحد ما المالك يأكّد أي واحدة منهم بتاريخ.
