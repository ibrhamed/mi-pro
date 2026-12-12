# MI PRO — جرد الميزات ومصفوفة الفجوات (2026-12-09، ultra)

مصدر الأدلة: قراءة الكود الفعلي + استعلامات SELECT على `mi_pro` (لقطة 2026-12-09) + تدقيق جنائي سابق (وكلاء قراءة فقط) + `docs/reviewer/audit/*`.
**قاعدة الحالة:** «VERIFIED» تعني دليل رقمي أو اختبار شغّال. وجود صفحة أو جدول لا يكفي. نتيجة الحزمة الكاملة على `wip-batch11` تُضاف في قسم 5 بعد انتهائها.

## 1) الحالة الحية (SELECT، 2026-12-09)
| البند | القيمة |
|---|---|
| أوامر العمل | 22,332 (review 22,327 · ready 5 · **approved 0**) |
| أمر 172 (262089911) | مقاول 1,159,951.74 · استشاري 77,084.86 (مطابق HANDOFF 14:30) |
| أوامر عليها مقايسة | 25 أمراً / 173 بنداً (تكامل: إجمالي الأمر = مجموع سطوره على كل الأوامر، وسطر = كمية × سعر) |
| `wo_versions` / `sap_movements` / `wo_financial_lifecycle` | فاضية (مسار الاعتماد والمالية لم يشتغلا حياً) |

## 2) جرد الميزات
| # | الميزة | الحالة | الدليل / ما ينقص |
|---|---|---|---|
| A1 | تسجيل أمر العمل وتتبعه | IMPLEMENTED AND VERIFIED | `/orders`, `/orders/intake`, مفتاح (رقم+نوع+عقد) UNIQUE حياً؛ رأس الأمر من أولاب 22,331 أمراً (استيراد بسكربت لا واجهة) |
| A2 | إدارة العقود | PARTIALLY IMPLEMENTED | `sec_contracts` (22) للقراءة فقط، لا واجهة تعديل (PRD F-32)، لا تواريخ سريان (G1) |
| A3 | تصنيف الأوامر | PARTIALLY IMPLEMENTED | `olap_wo_types` 67 نوعاً، 58 بلا سيناريو (G9) |
| A4 | الحالة الفنية والمالية | PARTIALLY IMPLEMENTED | 12 مرحلة تشغيل `LifecycleRepository`، مجموعات أولاب في `RadarService`؛ لوحة مسار بمتوسط الأيام لم تُبنَ بعد |
| B1 | استخراج موازنة UDS (YSMS0H9) | IMPLEMENTED BUT NOT VERIFIED | `OcrService::parseYsms0h9Screen` + معادلة ±0.011 + `needs_review`؛ لم يُقَس على مستندات محجوزة |
| B2 | بيان المستودع | PARTIALLY IMPLEMENTED | قراءة الشاشة بمعادلة الرصيد؛ المرتجع والرصيد لا يُخزَّنان، السطر الثاني لنفس الكود يُسقَط (MAT-7) |
| B3 | استيراد SAP المركزي `/sap/import` | PARTIALLY IMPLEMENTED (معيب) | MAT-1/MAT-2؛ جدول فاضٍ ولا مرجع حركة |
| B4 | قراءة الكروكي/As-Built | PARTIALLY IMPLEMENTED | `DrawingReader`, `tools/*`؛ 64 من 262 صف حفر بلا `source_ref`؛ الدقة غير مقاسة |
| B5 | تصنيف المرفقات وكشف التكرار | PARTIALLY IMPLEMENTED | بالاسم والامتداد فقط؛ لا بصمة محتوى (MAT-6) |
| C1 | تحديد كود البند والتسعير بسنة العقد | IMPLEMENTED BUT NOT VERIFIED | تسعير صارم بالسنة؛ ثغرات CALC-01/02/09/10 |
| C2 | محركات الكمية | IMPLEMENTED BUT NOT VERIFIED | `TrenchCalcEngine`, `SmartSuggestionEngine`؛ لا امتحان دقة (0 معتمد) |
| C3 | تتبع المصدر لكل كمية | PARTIALLY IMPLEMENTED | `source_ref` على البنود (21 من 173 بلا مصدر)، لا شيء على `wo_materials` |
| C4 | إصدارات القواعد | IMPLEMENTED AND VERIFIED | `rules` + `rule_versions` (59) + `RuleRegistry` |
| D1 | UDS الفعلية منفصلة عن المستودع | PARTIALLY IMPLEMENTED | شاشات: نعم؛ مسارات إكسل والزر العكسي: لا (MAT-3/4/10/11) |
| D2 | المصروف/المرتجع/الصافي | PARTIALLY IMPLEMENTED | أعمدة موجودة لكن NOT NULL DEFAULT 0 (DB-3) → الناقص صفر |
| D3 | فروقات الموازنة | PARTIALLY IMPLEMENTED | EXEC/VAR في تبويب المواد؛ V-42 لم يُنفَّذ (MAT-5) |
| E1 | ربط المادة بالبند | IMPLEMENTED BUT NOT VERIFIED | `material_item_links` 149 + خرايط الكود الاحتياطية؛ مراجعة المالك معلّقة |
| E2 | تحقق المادة من مواصفة البند | **NOT IMPLEMENTED → قيد التنفيذ** | فرع `wip-audit-insights`: `MaterialSpec` (تحليل نوع/جهد/مقطع/وحدة، conflict فقط حين تتوفر القيمتان) |
| E3 | مراجعة بشرية للربط غير المؤكد | PARTIALLY IMPLEMENTED | `/material-links` لكن التأكيدات غير مستخدمة (العلم false) |
| F1 | متوسط زمن الاعتماد لكل نوع | **NOT IMPLEMENTED → قيد التنفيذ** | تواريخ أولاب موجودة (`cert_approved_at`…)؛ فرع `wip-audit-insights` |
| F2 | الرفض وإعادة التقديم | BLOCKED | لا سجل رفض/ملاحظات استشاري (G6)؛ يحتاج ملف من المالك |
| F3 | استهلاك المواد التاريخي | BLOCKED جزئياً | لا مقايسات معتمدة (0) ولا `sap_movements`؛ يعتمد على دفعات (A) |
| F4 | أداء العقود/الأوامر | PARTIALLY IMPLEMENTED | `DashboardRepository`/`RadarService` (جاهزية، مالية)؛ لا مؤشر لكل عقد |
| G1 | المراجعة الفنية والاعتماد | PARTIALLY IMPLEMENTED | بوابة الفريم + موانع في الراوت؛ FLOW-1 ثغرة الرجوع من المعتمد؛ لم يُشغَّل حياً |
| G2 | فصل الأدوار | NOT IMPLEMENTED | FLOW-2: لا مقارنة معدّ/معتمد؛ مستخدمان فعليان بدور admin |
| G3 | شهادة الإنجاز / الفوترة / التحصيل | PARTIALLY IMPLEMENTED | `LifecycleRepository` (رقم/تاريخ/مبلغ الشهادة والمستخلص، التحصيل، مرجع الدفع، استيراد التحصيل)؛ الجدول فاضٍ |
| G4 | الربحية | BLOCKED | تعريف الربح قرار مالك (أولاب فيها labor/materials/indirect cost)؛ لا أخترع صيغة |
| H1 | نموذج حساب الكميات (مخرج مستقل) | PARTIALLY IMPLEMENTED | لا تصدير مستقل؛ ما يقابله `export_print` وأوراق Excel 2-4 |
| H2 | شهادة قياس الأعمال | PARTIALLY IMPLEMENTED | `export_certificate.php` ملخص مالي بلا بنود/مصادر (RPT-1) |
| H3 | كشف موازنة المواد | PARTIALLY IMPLEMENTED | 4 تمثيلات مختلفة، والحزمة الكاملة تطبع الناقص صفراً (RPT-2) |
| I1 | الصلاحيات | PARTIALLY IMPLEMENTED | مصفوفة أدوار موجودة؛ مسارات كتابة بلا فحص (SEC-1/2) |
| I2 | سجل التدقيق والإصدارات | PARTIALLY IMPLEMENTED | `audit_events` 1,800+؛ كتالوج/SAP/دخول بلا حدث؛ لا سلسلة هاش؛ `wo_versions` فاضٍ |
| I3 | النسخ الاحتياطي | IMPLEMENTED BUT NOT VERIFIED | `BackupService` + مهمة يومية؛ لقطة غير متسقة والتحقق بعدد الجداول فقط (DB-9) |
| I4 | الاختبارات | IMPLEMENTED BUT NOT VERIFIED | EngineeringTestSuite (8,697 سطراً) + AcceptanceTestSuite + tests/team + golden؛ KNOWN-FAIL مُقنَّع (TEST-1)؛ لا اختبار أرقام للمخرجات (TEST-4) |
| I5 | النشر | IMPLEMENTED AND VERIFIED | `Deploy-Live.ps1`, `apply_batch.ps1`, بوابات فلوس؛ آخر نشر `7beed17` |
| I6 | إعادة بناء القاعدة من الملفات | PARTIALLY IMPLEMENTED | `schema.sql` يغطي 21 من 37 جدولاً، لا `schema_migrations` (DB-1/2) |

## 3) تسوية عيوب التدقيق السابق (ما تغيّر)
- رجوع الكتالوج 2021←2026 (R5 القديم): **اتصلّح** (تسعير صارم بالسنة). الباقي كامن: CALC-01/02.
- صيغتا اختبار الأسفلت: **اندمجتا** في `TrenchCalcEngine::labTestsExpected`.
- `boq/add` و`trench/add`: عليهما `orders.edit` (قائمة ROADMAP قديمة).
- خطأ اتصال PDO: **ليس عيباً** (رسالة عامة). المفاتيح الأجنبية على `wo_*`: موجودة.
- قيد التنفيذ على `wip-audit-p1`: MAT-1، MAT-4، RPT-2/CALC-03، FLOW-1 (جزء)، SEC-1/2. الباقي بالأسفل.

## 4) الأعمال المتبقية حسب الأولوية (لا تكرار لوحدات موجودة)
| P | المهمة | يعيد استخدام | يحتاج | القبول |
|---|---|---|---|---|
| P0 | `disbursed/returned/net/unit_cost` تقبل NULL + `issued_origin` + `source_ref` على `wo_materials` (DB-3, MAT-9/13) | `MaterialScreenFill`, `RowArchive` | **migration + موافقة المالك على التطبيق** | لا يظهر 0.00 مع غياب البيان في أي مخرج |
| P0 | منع تخمين السنة والعقد (CALC-01/02) | `CatalogRepository::priceYearInfo` | **قرار مالك**: هل «العقد الافتراضي 2026» مقصود؟ | عقد خارج الخريطة ← لا سعر + مانع |
| P1 | `changeStatus` يعيد كل البوابات + لا خروج من المعتمد إلا `/new-version` + فصل المعدّ/المعتمد | `OrderFrameChecks`, `RulesEngine` | **قرار مالك** على الاستثناء | اختبار اعتماد بمانع D-09 يُرفض |
| P2 | بصمة SHA-256 للمرفق + `MaterialNet` (V-42) + حفظ المرتجع/الرصيد | `DocumentRepository`, `RulesEngine` | migration | نفس الملف باسمين = مجموعة مواد واحدة |
| P3 | `price_year/price_origin` على البند، حذف الكتالوج = تعطيل، تدقيق الكتالوج | `BoqRepository`, `CatalogRepository` | migration | إعادة إنتاج سعر أي سطر بعد تعديل الكتالوج |
| P4 | ربط `MaterialSpec` بالربط كتحذير B (قاعدة V جديدة) | `RuleRegistry` | **موافقة المالك على قاعدة V** | صفر «جاهز» غلط على المحجوزة |
| P5 | مصفوفة أدوار + اختبارها + سلسلة هاش للتدقيق + مستخدم DB محدود | `Auth`, `AuditLogger` | — | كل POST بصلاحيته |
| P6 | `MaterialBalance` view-model واحد + ختم حالة/إصدار + مصدر ومعادلة في المطبوعات | `ExportService`, قوالب `export_*` | — | مطابقة أرقام المخرجات للقاعدة |
| P7 | تكامل رؤى أولاب في «موجز اليوم/الرادار» (بلا شاشة جديدة) + امتحان المحجوزة | `RadarService`, `DashboardRepository` | مدخلات المحجوزة (G8) | رقم دقة من قياس فقط |
| P8 | تصليحات AG-5 المفتوحة | قوالب | — | تقرير AG-5 |
| P9 | `schema_migrations` + توليد `schema.sql` + لقطة نسخ متسقة | `BackupService`, `apply_batch.ps1` | migration | بناء قاعدة فارغة = golden |

## 5) نتائج التنفيذ (تُحدَّث)
تُلحق لاحقاً: نتيجة الحزمة الكاملة على `wip-batch11`، ونتائج فرعي `wip-audit-insights` و`wip-audit-p1`.
