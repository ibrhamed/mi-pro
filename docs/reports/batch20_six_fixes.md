# الدفعة 20: الستة تصليحات المؤكدة (2026-12-10، ultra)

- **الفرع:** `b20` من `dff1adb7` (الكود الحي: 74 و173 حيين). **القاعدة:** `mipro_wt_b20` = نسخة من `mi_pro` (mysqldump قراءة بس).
- **المرجع الوحيد للتعارضات:** `docs/CONFLICTS_LEDGER.md` (في `D:\mi-pro`، مش متتبّع في git)، و`docs/xpro_sec_adoption_2026-12-10.md`.
- **migration 075** (`database/migrations/075_batch20_six_fixes.php`): dry-run ← apply (changed=1065) ← re-run changed=0، وCHECKSUM (contract_items، rules، rule_versions، work_orders، wo_boq_items، audit_events) زي ما هو. التقارير: `docs/reports/migration075_mipro_wt_b20_dryrun.md` و`_apply.md`.
- **recalc_all --dry-run** على `mipro_wt_b20` بعد 075: scope=66، excluded=20، **changed_orders=0**، rules_changed=0، وكل البوابات OK.
- **`scripts/apply_batch.ps1 -Batch 20`:** الخطوات 075 ← recalc_all. بوابات الفلوس: 92030727 = 0.00 / 0.00، و#172 = 1,151,528.74 / 77,084.86 بالظبط، و#4 = 4,573,114.02 / 548,773.69، و#16 = 700,208.40 / 84,025.00، و#74 = 2,505,189.26 / 298,943.31، و#173 = 3,347,334.05 / 401,680.08. والنطاق: ولا أمر تاني يتحرك. الملف LF ومن غير control characters، والـ parser بتاع PowerShell = 0 errors.

## فرق الفلوس

| الأمر | قبل | بعد | الفرق |
|---|---:|---:|---:|
| 92030727 (#22678، عقد 0020841012) | 0.00 / 0.00 | 0.00 / 0.00 | 0 (مفيش ولا سطر مقايسة) |
| #172 (262089911) | 1,151,528.74 / 77,084.86 | 1,151,528.74 / 77,084.86 | 0 (سطر 308010515 يدوي، ما اتلمسش) |
| #4 / #16 / #74 / #173 | زي ما هما | زي ما هما | 0 |
| باقي الأوامر | — | — | 0 (recalc_all changed_orders=0) |

## 1. العقد 0020841012 ← PriceList212 (قائمة 2021)

- **القرار:** المالك 2026-12-03 (PriceList212)، واتأكد 2026-12-10 في xpro-sec codex-QA 004: «PriceList212 لـ 4400008652 و20841012». `docs/CONFLICTS_LEDGER.md` L-24 (اتحسم 2026-12-10، المالك).
- **الكود:** `src/CatalogRepository.php:610` `'0020841012' => 2021` في `CONTRACT_PRICE_YEARS`، والـ docblock (:596-605، :645) اتصحح: قرار المالك المؤرخ أعلى من دليل الموظف.
- **الاستشاري:** 0. السبب `CatalogRepository::hasConsultant()` (:46-53): كل عقد قبل 4400014762 من غير استشاري (المالك 2026-12-09 «مكنش في استشاري قبل 2021»، L-23). وده نفس اللي بيحصل لـ 4400008652. ومفيش نسبة 12% هنا: الـ 12% بتاعة عقود 2021 اللي من 4400014762 وطالع بس.
- **البيانات (075):** الأمر 92030727 (#22678) اتكتب عليه price_year من NULL لـ 2021، وprice_list_ref من '' لـ «العقد الموحد 2021»، زي ما مستورد أولاب بيكتب لأي عقد 2021.
- **الفلوس:** الأمر ده مفيهوش ولا سطر مقايسة (olap_header)، فهو 0.00 / 0.00 قبل وبعد.
- **مش متعمل (برّه البند):** جملة ق-هـ في `docs/owner_questions_from_refs_2026-12-09.md:43` لسه بتقول «خارج التسعير». L-24 بيقول «ق-هـ يتصحح»، بس ده مش من الست بنود.

## 2. تصاريح بلدي برّه الحساب

- **القرار:** المالك 2026-12-10 «تصاريح بلدي برّه أي حساب أو مقارنة أو تنبيه» (ذاكرة permits-out-of-scope؛ L-09 وL-10)، والمالك 09-29 «تصريح العمل 308010515 = كمية 1 لكل معاملة» (RN-033 §3، `docs/REVIEW_NOTES.md:736`)، وRN-030 تصحيح 02:08 (`docs/REVIEW_NOTES.md:627-635`). وتعديل المنسّق: السطر اليدوي يفضل زي ما هو، والقاعدة على المحرك بس.
- **2أ. V-11 / D-11 / D-11B:**
  - `src/RulesEngine.php:1807-1814` فيها `PERMIT_CHECKS_SILENCED = true`.
  - فرع التصريح في D-11 (:541-542) وD-11B كله (:570-571) بقوا صامتين، والكود متساب زي ما هو للمرحلة 3. ده نفس أسلوب «يتعرض/يسكت حسب المرحلة» اللي في `MATERIAL_INFO_CODES`، و`is_active => 0` بتاع K-05.
  - فرع D-11 اللي مش بيقرا تصريح (كشط من غير مرفق طلب الجهة الخدمية، بندي 22 و23) ما اتغيرش.
  - `src/RuleRegistry.php:557`: V-11 بقى severity info، ومكتوب في العنوان والمعادلة إن المقارنة بالتصاريح متوقفة. وفي الداتابيز، 075 عملت للقاعدة نسخة جديدة في rule_versions، و`is_active` فضل 1، والقاعدة ما اتمسحتش.
- **2ب. 308010515:**
  - `src/SmartSuggestionEngine.php:350`: ‏`permitsExpected()` بقت ترجع 1 لكل معاملة لأي نوع جهد منخفض، ومن غير مضاعف حسب السطح. أنواع الجهد المتوسط بس = 0، و430 والباقي = سؤال Q-01.
  - الفروع القديمة 1/2/4/5 اتنقلت لـ `permitsBySurfaceLegacy()` (:369) للمرجعية بس.
  - P2 (عدد «PERMITS: unique=») اتشال من الحساب (:1921، :1940).
  - `src/SiteQuestionService.php:345`: سؤال Q-01 ما بقاش يقترح عدد تصاريح بلدي.
  - `src/RuleRegistry.php:610`: نص القاعدة S-07 اتحدّث (075 عملتلها نسخة جديدة).
- **السطر اليدوي:** سطر #172 رقم 3218 (308010515 = 11 × 50، source=manual، created_by=1، 2026-12-06 15:42، إجابة Q-01) **ما اتلمسش**. والبوابة 172 = 1,151,528.74 / 77,084.86 بالظبط. الاختبار B20-2b بيبني سطر يدوي 309010515 × 11 على #74 جوه transaction بيترجع، ويشغّل المحرك والإجماليات والقواعد، والسطر بيفضل 11.
- **أوامر تانية فيها 308010515 جاي من التصاريح:** مفيش سطر حي غير #172 (يدوي). في الأرشيف: #172 308010515 × 1، و#74 309010515 × 13 (سطرين)، ودول مؤرشفين من قبل ومش مؤثرين.
- **الفلوس:** 0.

## 3. ترتيب الحزمة: الكميات الأول

- **القرار:** المالك 2026-12-05 «الكميات أولاً» (L-19، الجزء المحسوم بس).
- **الكود:** `src/SubmissionPackDataBuilder.php:233-237`، في حزمة الشبكات: 1 = جدول حساب الكميات، و2 = بيان الأعمال المنفذة. ومكان 155 والقائمة (الجزء المفتوح من L-19) ما اتلمسش. حزمة العدادات (401 / 801) ما اتغيرتش.
- **الفلوس:** 0، ده عرض وترتيب بس.

## 4. مصدر السعر على contract_items

- **القرار:** المالك 2026-12-06 «كتالوج كل عقد يتبني من ملف العقد الرسمي: … والمصدر (الملف + رقم الصف)» (K 1.11؛ `docs/xpro_sec_adoption_2026-12-10.md` صف 9).
- **الـ Schema (075):** اتضافت 4 أعمدة nullable، VARCHAR(255): ‏`source_2026`، و`consultant_source_2026`، و`source_2021`، و`consultant_source_2021`. والقيمة بالشكل «الملف › الورقة › صف N».
- **المصدر:** `D:\Deskt\HORUS_LARAVEL_DATA\contract-sources\2026_حساب كميات عقد 2026 النهائي.xlsx`، والـ SHA-256 = SHA256SUMS. الـ migration بترفض التشغيل لو الـ hash اختلف.

| العمود | الورقة / العمود | اتملى (= الصف الرسمي) | NULL |
|---|---|---:|---:|
| source_2026 | «العقد الموحد» D | 920 | 85 |
| consultant_source_2026 | «عقد الأستشاري» C (894)، وإلا Cnslt26.csv سجل N (22) | 916 | 89 |
| source_2021 | PriceList212 F (بـ code_2021) | 874 (من 874 سعر) | 131 |
| consultant_source_2021 | Cnslt21 F (بـ code_2021) | 793 (من 877) | 212 |

- الكتابة بتحصل بس لو السعر المخزّن = قيمة الصف بالظبط.
- **الـ NULL مش تخمين:** دي بنود مصدرها ملف تاني، زي ورقة «الخدمات» في `G:\…جدول الكميات…xlsx` (مش موجود على الجهاز)، أو سعرها مشتق من قاعدة (2021 = 12%، و2026 = 8%).
- **ولا سعر اتغير:** البوابة بتقارن بصمة الأسعار قبل وبعد.
- **الفلوس:** 0.

## 5. `decided_by` لكل قاعدة في RuleRegistry

- **القرار:** `docs/xpro_sec_adoption_2026-12-10.md` P2، ومعاه طلب المنسّق.
- **الكود:**
  - `src/RuleRegistry.php:405`: ‏`DECIDED_BY` = خريطة لكل قاعدة: [owner / official / ai، التاريخ، الاستشهاد].
  - `decidedBy()` و`syncDecidedBy()` (:501). و`seedDefaultRules()` بيكتب القيمة كمان في أي تثبيت جديد.
- **الـ Schema (075):** ‏`rules.decided_by` ENUM('owner','official','ai')، و`rules.decided_ref` VARCHAR(255) = «التاريخ — الاستشهاد».
- **القاعدة اللي اتمشى عليها:** owner لو فيه قرار أو كلام مالك مؤرخ في الوثائق. official لو القاعدة قايمة على وثيقة عقد أو كتالوج أو نموذج SEC. ai في أي حالة تانية. ولو قاعدة مش في الخريطة بتبقى ai من غير استشهاد، وعمرها ما بتتخمّن owner.
- **العدد:** owner 23، وofficial 28، وai 23 (74 = 72 قاعدة في الداتابيز + S-13 + G-154).
- **اتراجعوا كـ «owner» بس محتاجين نظرة (القرار عام، مش قاعدة بقاعدة):**
  - S-01، وS-02، وS-03، وS-11.
  - K-08: جزء «لحام MV 3م» ملوش نص مالك (L-20).
  - V-42، وV-54، وV-56.
  - T-04.
- **محسوبين official مع إن عليهم كلام مالك في سطر مفتوح:** V-14، وV-15، وV-30، وV-33.

| القاعدة | decided_by | التاريخ | الاستشهاد |
|---|---|---|---|
| G-01 | ai | — | no owner/official citation found (source_ref «مبدأ الحوكمة الأساسي — بوابة D-09», internal governance) |
| G-02 | official | — | source_ref «إجراء صلاحيات الاعتماد SEC (3-2-2)»; docs/FEATURE_INVENTORY.md:93 «الدليل الإرشادي §13 ص9» |
| G-03 | ai | — | no owner/official citation found (source_ref «حوكمة الإصدارات والحذف الناعم (§8)», internal spec) |
| G-154 | ai | — | no owner/official citation found (RuleRegistry.php:499 «ضوابط النزاهة والشفافية G-154»; docs/handover/02_SRS.md:499) |
| K-01 | official | — | source_ref «الدليل الإرشادي للعقد الموحد — §5 الكروكي المنفذ (As-Built)» |
| K-02 | owner | 2026-12-08 | docs/CONFLICTS_LEDGER.md:68 L-34 «اتحسم 2026-12-08، المالك: 32*2=64 لان المغذي متصل من الطرفين» |
| K-03 | official | — | source_ref «الدليل الإرشادي — §5-3 وصلات الجهد المتوسط 13.8 ك.ف» |
| K-04 | official | — | source_ref «الدليل الإرشادي — §5-4 نهايات الجهد المتوسط» |
| K-05 | ai | — | no owner/official citation found (reserved; docs/PHASE0_DECISIONS.md:3 «قرارات هندسية») |
| K-06 | ai | — | no owner/official citation found (PHASE0_DECISIONS.md:13 #6: 3% from MI-PRO-Rules-Spec §2.6 + Maayar-Inventory §6) |
| K-07 | ai | — | no owner/official citation found (PHASE0_DECISIONS.md:8 #1: count from معيار, order 262089911 = 15 paths) |
| K-08 | owner | 2026-12-06 | docs/SMART_LINKS_REQUEST.md:53-54 «قواعد المالك العامة… سماحية كابل الجهد المنخفض 2.5 م لكل طرف… 3 م… تغذية 500» |
| S-01 | owner | 2026-12-04 | docs/xpro_sec_adoption_2026-12-10.md:92 «اقتراحات ملحق اللوحات… (المالك 2026-12-04)… S-01» |
| S-02 | owner | 2026-12-06 | docs/SMART_LINKS_REQUEST.md:44-49 owner request «الاقتراح العكسي بثلاث درجات… (توسيع S-02)» |
| S-03 | owner | 2026-12-05 | docs/xpro_sec_adoption_2026-12-10.md:92 «النهايات والوصلات والاختبارات تتقترح… (المالك 2026-12-05)» |
| S-04 | ai | — | no owner/official citation found (source_ref «أرشيف الشهادات المنفذة type_stats») |
| S-05 | ai | — | no owner/official citation found (source_ref «بلا مرجع موثق — اقتراح فئة C») |
| S-06 | official | — | source_ref «متطلبات إجراء 222 GIS قبل 155 (S-06)» |
| S-07 | owner | — | docs/REVIEW_NOTES.md:736 «تصريح العمل 308010515 = كمية 1 لكل معاملة… (قرار المالك 09-29)» |
| S-08 | official | — | source_ref «مقايسة UDS التقديرية (D-16 / S-08)» |
| S-09 | official | — | source_ref «الدليل الإرشادي — §9-3 و§9-6 (S-09)» |
| S-10 | official | — | source_ref «دليل رموز الأزبلت SEC (S-10)» |
| S-11 | owner | 2026-12-05 | docs/xpro_sec_adoption_2026-12-10.md:92 «والوصلات… تتقترح والمستخدم يأكد (المالك 2026-12-05)… S-11» |
| S-12 | ai | — | no owner/official citation found (source_ref «موازنة المواد وإجراءات المستودع SEC», no concrete doc) |
| S-13 | owner | 2026-12-07 | docs/CONFLICTS_LEDGER.md:67 L-33 «اتحسم 2026-12-06 23:34 و2026-12-07 00:20، المالك (MI PRO)» |
| T-01 | official | — | source_ref «الدليل الإرشادي للعقد الموحد — §9-1 و§9-2 ص8» |
| T-02 | official | — | source_ref «الدليل الإرشادي — §9-4 جدول الحفر التكعيبي» |
| T-03 | official | — | source_ref «الدليل الإرشادي — §9-3 إعادة الأوضاع» |
| T-04 | owner | 2026-12-06 | docs/REVIEW_NOTES.md:121 RN-017 «الطبقة النهائية للأسفلت: على AS بس (قرار المالك…)»; register E17 الفرادة |
| T-05 | official | — | source_ref «الدليل الإرشادي — §9-4 و§9-5 ص8» |
| T-06 | official | — | source_ref «الدليل الإرشادي — §9-6 البلاط والبردورات» |
| V-08B | ai | — | no owner/official citation found (source_ref «ضوابط العقود الموحدة 2021/2026», no concrete doc) |
| V-10 | ai | — | no owner/official citation found (PHASE0_DECISIONS.md:8 #1 engineering decision from معيار) |
| V-11 | owner | 2026-12-10 | docs/CONFLICTS_LEDGER.md:39 L-10 «(مالك) 2026-12-10: ممنوع تصاريح بلدي في أي حساب أو مقارنة أو تنبيه» |
| V-12 | owner | 2026-12-09 | src/RulesEngine.php:586 «D-12A / D-12B… اتشالت بقرار المالك 2026-12-09 («يكفي، في مقارنة…»)» |
| V-12D | owner | 2026-12-08 | docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md:248 «قرار المالك 2026-12-08… «اعتمد السبعة (Recommended)»» |
| V-13 | ai | — | no owner/official citation found (source_ref «ضوابط تدقيق حزمة التسليم», no concrete doc) |
| V-14 | official | — | source_ref «الدليل الإرشادي — §17 مدد التنفيذ والغرامات» |
| V-15 | official | — | source_ref «إجراء SEC-155 — قائمة التسليم الرسمية (23 مستنداً)» |
| V-16 | official | — | source_ref «إجراء تعديل المقايسات (3-2-2) — الدليل الإرشادي» |
| V-20 | official | — | source_ref «ملحق شرح بنود العقد الموحد — بنود تمديد الكابلات 3040xxxxx» |
| V-21 | official | — | source_ref «الدليل الإرشادي — ربط صرفية المواد ببنود التمديد §6» |
| V-22 | ai | — | no owner/official citation found (source_ref «مواصفات MI PRO §3.1 — V-22») |
| V-23 | ai | — | no owner/official citation found (source_ref «مواصفات MI PRO §3.1 — V-23 وقرار المرحلة 0 رقم 6») |
| V-24 | owner | 2026-12-08 | src/RulesEngine.php:1424 «V-24: نهايات LV = الأطراف الموصّلة بس (K-02 / قاعدة R2، قرار المالك 2026-12-08)» |
| V-25 | official | — | source_ref «الدليل الإرشادي — §6 و§9 اتساق الحفر والتمديد» |
| V-26 | official | — | source_ref «قوائم أسعار العقد الموحد 2021 و2026 (V-26)» |
| V-27 | official | — | source_ref «جدول المطابقة الرسمي 2021↔2026 (V-27)» |
| V-28 | official | — | source_ref «مواصفات وحدات القياس في العقد الموحد (V-28)» |
| V-29 | official | — | source_ref «الدليل الإرشادي — حزم التركيبات المتكاملة (V-29 + S-03)» |
| V-30 | official | — | source_ref «الدليل الإرشادي للعقد الموحد + استثناء أوامر العدادات 401/801» |
| V-31 | owner | 2026-12-09 | src/RulesEngine.php:1665 «V-31… اتشالت بقرار المالك 2026-12-09»; REVIEW_NOTES.md:525 RN-027 (المالك 07-12) |
| V-32 | ai | — | no owner/official citation found (source_ref «إحصاءات الشهادات التاريخية type_stats») |
| V-33 | official | — | source_ref «قائمة تدقيق ما قبل 155 (V-33 → D-15)» |
| V-34 | ai | — | no owner/official citation found (source_ref «حوكمة الحذف الناعم وسجل الأرشيف») |
| V-36 | ai | — | no owner/official citation found (OLAP data; thresholds 0.5×/3.0× RulesEngine.php:1702-1703 from MASTER_PROMPT.md:43) |
| V-37 | ai | — | no owner/official citation found (OLAP data; thresholds 0.5×/3.0× RulesEngine.php:1702-1703 from MASTER_PROMPT.md:43) |
| V-38 | owner | 2026-12-06 | docs/REVIEW_NOTES.md:108 RN-015 «مبدأ دائم من المالك… النظام بيمسك أخطاء المستخدم» |
| V-39 | ai | — | no owner/official citation found (reviewer RN-020 under delegation, REVIEW_NOTES.md:303; review note on migration 013) |
| V-42 | owner | 2026-12-08 | docs/conversation_log_addendum_2026-12-08.md:9 «وافق المالك… «أيوه طبّق الاتنين»… تطبيق B-007» |
| V-43 | owner | 2026-12-07 | docs/reviewer/RN-038_LV_ENDS_RULE.md:1-2 «قرار المالك: نهايات الجهد المنخفض… 2026-12-07 03:06 قرار مالك نصي» |
| V-44 | ai | — | no owner/official citation found (source_ref «مراجعة commit 6530b48 MEDIUM 2») |
| V-45 | official | — | source_ref «PriceList212.csv = قائمة 2021 الوحيدة» (reviewer RN-041 §3, no owner quote) |
| V-46 | ai | — | no owner/official citation found (docs/reviewer/RN-059_BATCH1_GATE_AND_252113059.md:7 reviewer (C) decision) |
| V-47 | owner | 2026-12-08 | docs/B2_ENGINE_FIXES_SPEC_2026-12-08.md:249 «R-04: السطر اللي راجعه إنسان ما يتغيرش… والفرق يطلع تحذير» |
| V-48 | owner | 2026-11-26 | D:/Deskt/mq-whsource/docs/DECISION_LOG.md:1150 ADR-154 «· 2026-11-26 · [CONFIRMED — المالك: «لو حللت الملفات…»]» |
| V-49 | owner | 2026-11-25 | D:/Deskt/mq-whsource/docs/DECISION_LOG.md:98,103 ADR-020 «[CONFIRMED — قرار المستخدم]… تعديل (قرار المستخدم 2026-11-25)» |
| V-53 | ai | — | no owner/official citation found (DECISION_LOG.md:1293 B-004 bug fix, no owner quote on the rule) |
| V-54 | owner | 2026-11-25 | D:/Deskt/mq-whsource/docs/DECISION_LOG.md:306 ADR-052 «SP قصاد الوصلات… [CONFIRMED — طلب المالك «ابدأ نقل الأربعة»]» |
| V-55 | owner | 2026-11-25 | D:/Deskt/mq-whsource/docs/DECISION_LOG.md:84,143 ADR-017/025 «جدول مخطط الأز بلت هو المعتمد… قرار المستخدم» |
| V-56 | owner | 2026-11-25 | D:/Deskt/mq-whsource/docs/DECISION_LOG.md:254-256 ADR-042 «Yes, build it»… «(متطابق بين 0.9 و1.15)» |
| V-57 | ai | — | no owner/official citation found (OCR token normalisation, source_ref) |
| V-58 | official | — | source_ref «UDSMtrlMnl2026D.xlsx «بنود عمل ملغية من العقد» (82 صف)» + «المقارنة» 2026 |
| V-59 | official | — | source_ref «2021_الملحق التفصيلي لشرح بنود العقد الموحد.xlsx «الملف الشامل» العمود H» |

## 6. تصحيح وثيقة

- **القرار:** L-23 (اتحسم 2026-12-09، المالك «مكنش في استشاري قبل 2021»، واتحسم 2026-12-10 في xpro-sec QA 004).
- **الملف:** `docs/owner_decision_4400014765_pricelist_2026-12-10.md`. اتنسخ من `D:\mi-pro`، لأنه مش متتبّع هناك، واتصلّح سطر 9: بقى «4400008652 = PriceList212، **بلا استشاري**» بدل «+ Cnslt21».
- **الكود:** كان صح من الأول (`hasConsultant`).
- **الفلوس:** 0.

## الاختبارات

| الاختبار | القاعدة | النتيجة |
|---|---|---|
| Suite B20: ‏B20-1 لـ B20-7 (اختبار لكل بند + إعادة 075) | mipro_wt_b20 | 8 PASS / 0 FAIL |
| O173 (رجوع) | mipro_wt_b20 | 4 PASS / 0 FAIL |
| O74 (رجوع) | mipro_wt_b20 | 3 PASS / 0 FAIL |
| P1E (رجوع) | mipro_wt_b20 | 32 PASS / 0 FAIL |
| BI-1 لـ BI-5 + Suite O D-10..D-14 (الاختبارات اللي اتعدّلت: P1 = 1، ومفيش P2، وD-11B صامت) | نسخة رمي `mipro_wt_b20_bi` | كله PASS ما عدا «D-10 على 74»، وده **فاشل قبل الدفعة كمان** (نفس الشريحة على كود `dff1adb7` = نفس الفشل). D-10 مالوش علاقة بالدفعة دي |

- اتعدّلت 4 اختبارات قديمة كانت بتثبّت السلوك اللي المالك لغاه:
  - BI-3: ‏P1 18/19 بالسطح ← 1 لكل معاملة، والفروع القديمة متختبرة على `permitsBySurfaceLegacy`.
  - BI-4: ‏P1 4 ← 1.
  - BI-5: ‏P2 3 ← P1 1.
  - Suite O: ‏D-11B على مستند 33 ← صامت.
- Suite BI كاملة ما اشتغلتش، لأنها بتطبّق migration 036، وده ممنوع.
