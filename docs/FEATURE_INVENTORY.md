# MI PRO — الجرد الهندسي الكامل وخطة إعادة التنظيم (المرحلة A — قراءة فقط)

**تاريخ الجرد:** 2026-12-06  
**نطاق الفحص:** قراءة فقط لملفات الكود في `G:\ملفاتي\mi-pro`، وقاعدة البيانات `mi_pro`، وملف الاختبارات `tests/EngineeringTestSuite.php`، ومقارنتها بوثيقتي المرجع (`MI-PRO-Rules-Spec` و `Maayar-Inventory`). لم يُعدَّل أي ملف كود أو صف بيانات أثناء هذا الجرد.

**حالة Git الحالية:** المجلد `G:\ملفاتي\mi-pro` **لا يحتوي على مستودع `.git` حالياً** (سيُنشأ مستودع Git مع `.gitignore` وفرع عمل منفصل فور الموافقة على المرحلة B وقبل أي تعديل).

**الأرقام الموثقة من القرص وقاعدة البيانات:**
- إجمالي ملفات المشروع المفحوصة: **65 ملفاً** (منها **58 ملف PHP** تشمل `public/index.php` بـ 2,059 سطراً و`templates/orders/show.php` بـ 2,185 سطراً، و22 كلاساً في `src/`، و18 سكربتاً في `scripts/`، و18 قالباً في `templates/`).
- قاعدة البيانات `mi_pro`: **21 جدولاً** — أبرز الصفوف الحقيقية: `work_orders=65`، `contract_items=952`، `sec_contracts=22`، `sec_materials_catalog=161`، `wo_boq_items=140`، `wo_documents=39`، `wo_ocr_results=38`، `wo_materials=42`، `wo_trench_rows=65`، `wo_qty_calc_rows=12`، `wo_warnings=264`، `audit_events=159`، `backup_runs=24`، `users=5`.
- الجداول المنشأة والفارغة حالياً من بيانات تشغيلية حقيقية (`0 rows`): `sap_movements`، `wo_decisions`، `wo_drawing_counts`، `wo_financial_lifecycle`، `wo_site_answers`، `wo_versions`.

---

## 1. خريطة الميزات الشغالة (Feature Map)

| # | الميزة | المسار / الشاشة | الملف / الكلاس | الجداول | الاختبار المغطي |
|---|---|---|---|---|---|
| F-01 | تسجيل الدخول والخروج وحماية CSRF والجلسات | `GET/POST /login`, `POST /logout` | `src/Auth.php`, `src/Security.php`, `templates/login.php` | `users` | Suite D, K, M, N, O, P, Q, S, T, U |
| F-02 | صلاحيات الأدوار (RBAC — 5 أدوار) وإدارة المستخدمين | `GET /admin/users`, `POST /admin/users/create`, `POST /admin/users/{id}/role` | `src/Auth.php`, `templates/admin/users.php` | `users`, `audit_events` | Suite D, L |
| F-03 | النسخ الاحتياطي واختبار الاستعادة الفعلي SHA-256 | `GET /admin/backup`, `POST /admin/backup/create`, `POST /admin/backup/{id}/verify` | `src/BackupService.php`, `scripts/scheduled_backup.php`, `templates/admin/backup.php` | `backup_runs` + كل الجداول الـ 21 | Suite F, L |
| F-04 | سجل أوامر العمل (بحث، فلاتر حالة/عقد/مرحلة، ترقيم، `Ctrl+K`) | `GET /orders` | `src/WorkOrderRepository.php`, `templates/orders/index.php` | `work_orders`, `wo_boq_items`, `wo_documents`, `wo_warnings`, `wo_financial_lifecycle` | Suite D, G, K, S, T |
| F-05 | لوحة المسار التنفيذية القابلة للطي (9 مراحل) + موجز MI PRO | `GET /orders` (`#exec-pipeline`, `#ep-brief-drawer`) | `src/WorkOrderRepository.php::getExecutivePipelineSummary`, `templates/orders/index.php` | `work_orders`, `wo_documents`, `wo_boq_items`, `wo_warnings`, `wo_financial_lifecycle` | Suite S |
| F-06 | المفضلة (AJAX Star) + عرض جدول/بطاقات + كثافة مضغوطة + CSV | `POST /orders/{id}/star`, `GET /orders?starred=1`, `GET /orders/export.csv` | `src/WorkOrderRepository.php`, `public/index.php`, `templates/orders/index.php` | `work_orders` (`is_starred`) | Suite T |
| F-07 | إنشاء أمر عمل يدوي (صفحة + نافذة سريعة) | `GET/POST /orders/create` | `src/WorkOrderRepository.php`, `templates/orders/create.php`, `templates/orders/index.php` | `work_orders`, `wo_status_log`, `sec_contracts` | Suite B, C, H, K |
| F-08 | الاستقبال الذكي للملفات والفولدرات (إنشاء أمر تلقائي) | `POST /orders/intake` | `public/index.php`, `src/DocumentRepository.php`, `src/OcrService.php`, `src/ExcelParserService.php` | `work_orders`, `wo_documents`, `wo_ocr_results`, `wo_materials`, `wo_qty_calc_rows` | Suite J (جزئياً عبر خدمة التجهيز) |
| F-09 | شاشة أمر العمل بـ 6 تبويبات + مسار 7 خطوات + الخطوة التالية المقترحة | `GET /orders/{id}?tab=...` | `public/index.php`, `src/BoqPreparationService.php`, `src/CalculationEngine.php`, `templates/orders/show.php` | كل جداول `wo_*` | Suite E, J, K, M, O, Q |
| F-10 | إدارة المرفقات (رفع مفرد/متعدد، معاينة، تنزيل، قراءة، حذف) | `POST /orders/{id}/documents/upload`, `upload-batch`, `GET .../view|download`, `POST .../parse`, `delete` | `src/DocumentRepository.php`, `src/OcrService.php`, `src/ExcelParserService.php` | `wo_documents`, `wo_ocr_results` | Suite J, M |
| F-11 | قراءة PDF المتجه (AutoCAD) وOCR للصور/الممسوح بدون إنترنت | `OcrService::processDocument`, `scripts/extract_pdf.py`, `scripts/winrt_ocr.ps1` | `src/OcrService.php`, `scripts/extract_pdf.py`, `scripts/winrt_ocr.ps1` | `wo_ocr_results` | Suite L, N, O, R, T |
| F-12 | محللات المرفقات المتخصصة (أزبلت، تصاريح بلدي، شهادة مختبر PDF، YSMS0H9، تقرير مستودع، مقايسة UDS) | `OcrService::detectEntities` + `ExcelParserService::parseUdsFile` | `src/OcrService.php`, `src/ExcelParserService.php` | `wo_ocr_results`, `wo_materials`, `wo_qty_calc_rows` | Suite L, N, O, R, T |
| F-13 | تعديل نص OCR يدوياً وترحيل صفوف الحفر من الكروكي | `POST /orders/{id}/documents/{docId}/ocr-manual`, `ocr-to-trench` | `src/OcrService.php`, `src/TrenchCalcEngine.php` | `wo_ocr_results`, `wo_trench_rows` | Suite L, N, Q |
| F-14 | جدول الحفريات وحساب الكميات بقواعد العقد الموحد (2021/2026) | `POST /orders/{id}/trench/add|delete|calculate` | `src/TrenchCalcEngine.php` | `wo_trench_rows`, `wo_boq_items`, `contract_items` | Suite N, O |
| F-15 | إدخال سريع للبنود الإضافية + بنود المختبر + أعداد الكروكي | `POST /orders/{id}/extras/save`, `lab-tests/save`, `drawing-counts/save` | `src/TrenchCalcEngine.php` | `wo_drawing_counts`, `wo_boq_items` | Suite K |
| F-16 | أسئلة الموقع (الإصدار المبدئي: 5 أسئلة ثابتة + «كل ما تبقى لا») | `POST /orders/{id}/site-questions/answer`, `bulk-no` | `src/TrenchCalcEngine.php::siteQuestions`, `saveSiteAnswer` | `wo_site_answers`, `wo_boq_items` | تغطية محدودة |
| F-17 | جدول حصر الكميات المستورد ومقارنة وحسم الفروقات | `POST /orders/{id}/quantities/add|delete|sync-boq`, `discrepancies/apply-calc` | `src/ExcelParserService.php`, `src/BoqPreparationService.php` | `wo_qty_calc_rows`, `wo_boq_items` | Suite J |
| F-18 | بيان الأعمال (BOQ) + بحث فوري بالكتالوج + تصفية حية + إعادة تسعير 2021↔2026 | `POST /orders/{id}/boq/add|update|delete|reprice|verify|verify-all` | `src/BoqRepository.php`, `src/CatalogRepository.php`, `src/CalculationEngine.php` | `wo_boq_items`, `contract_items`, `work_orders` | Suite B, C, E, H, P |
| F-19 | المراجعة السريعة خطوة بخطوة بجانب الكروكي (AJAX + Enter) | `POST /orders/{id}/boq/{itemId}/quick-review` | `public/index.php`, `src/BoqRepository.php`, `templates/orders/show.php` | `wo_boq_items`, `audit_events` | Suite M |
| F-20 | التجهيز التلقائي الشامل بضغطة واحدة + إكمال البيانات الناقصة | `POST /orders/{id}/auto-prepare`, `meta/autofill`, `meta/update` | `src/BoqPreparationService.php`, `src/SmartSuggestionEngine.php` | `work_orders`, `wo_documents`, `wo_trench_rows`, `wo_boq_items`, `wo_materials` | Suite J, M, Q |
| F-21 | محرك الاقتراحات الذكية + قوالب السيناريوهات الستة + التعلم التاريخي | `POST /orders/{id}/suggestions/apply`, `scenario/apply` | `src/SmartSuggestionEngine.php`, `storage/historical_wo_rules.json` | `wo_boq_items`, `wo_materials`, `wo_trench_rows`, `wo_ocr_results` | Suite M, N, P, Q, S |
| F-22 | محرك التدقيق والجاهزية (D-01..D-16B) + قائمة ما قبل 155 + تسجيل قرارات | `POST /orders/{id}/review/run`, `decisions/add` | `src/RulesEngine.php`, `src/TrenchCalcEngine.php::recordDecision` | `wo_warnings`, `wo_decisions`, `work_orders` | Suite C, O, R |
| F-23 | اعتماد الأمر، قفل النسخة، وفتح إصدار جديد v2+ | `POST /orders/{id}/status`, `new-version`, `delete` | `src/WorkOrderRepository.php`, `src/BoqRepository.php`, `src/TrenchCalcEngine.php::recordApprovedVersion` | `work_orders`, `wo_versions`, `wo_status_log`, `audit_events` | Suite C, D |
| F-24 | دورة التحصيل المالي (شهادة ← مستخلص ← ضريبة 15% ← تحصيل) | `POST /orders/{id}/lifecycle/save` | `src/LifecycleRepository.php`, `src/CalculationEngine.php` | `wo_financial_lifecycle`, `audit_events` | Suite C, E, K |
| F-25 | صرفيات SAP المركزية ومواد الأمر + واجهة بحث المواد | `GET /sap`, `POST /sap/import`, `POST /orders/{id}/materials/add|delete`, `GET /api/materials/search` | `src/SapRepository.php`, `src/ExcelParserService.php`, `templates/sap/index.php` | `sap_movements`, `wo_materials`, `sec_materials_catalog` | Suite I, M |
| F-26 | إدارة كتالوج العقد الموحد (بحث، إضافة، تعديل، استيراد Excel، حذف) | `GET /catalog`, `POST /catalog/save|import|{id}/delete`, `GET /api/catalog/search`, `/catalog/template` | `src/CatalogRepository.php`, `templates/catalog/index.php` | `contract_items` | Suite G, H |
| F-27 | التصدير الرسمي (Excel 12 ورقة، حزمة 7 نماذج PDF، طباعة BOQ، نموذج 155، الشهادة) | `GET /orders/{id}/export/xlsx|full-pack|print|form155|certificate` | `src/ExportService.php`, `src/SimpleXlsx.php`, `templates/orders/export_*.php` | `work_orders` + كل جداول `wo_*` | Suite E, K, N, O, P |
| F-28 | لوحة التحكم التنفيذية + تصدير محفظة Excel + التقرير اليومي + مراقب `/health` | `GET /dashboard`, `/dashboard/export.xlsx`, `/reports/daily-brief`, `/health`, `/help` | `src/DashboardRepository.php`, `scripts/watch_and_brief.php`, `templates/dashboard/index.php`, `templates/reports/daily_brief.php` | `work_orders`, `wo_warnings`, `wo_financial_lifecycle`, `contract_items` | Suite I, U |

---

## 2. خريطة القواعد الحالية ومراجعها (Rules Map)

### 2.1 قواعد التحقق والحوكمة (في `src/RulesEngine.php`)

| الكود الحالي | الاسم المقترح (Spec §3) | الموقع الدقيق | المنطق الحالي | المرجع التعاقدي / التوثيقي |
|---|---|---|---|---|
| `D-01` | `V-01` | `RulesEngine.php:75-90` | تحقق من وجود `contract_no` و`location` | تنظيمي داخلي (بلا صفحة دليل — متطلب جودة إدخال) |
| `D-02A/B/C` | `V-33` | `RulesEngine.php:95-108` | تحقق من إرفاق الكروكي، صرفية SAP، وحساب الكميات | قائمة ما قبل 155 (بنود 3، 4، 6) |
| `D-03 / D-03A / D-03B / D-03C` | `V-26 / V-28` | `RulesEngine.php:113-153` | منع بيان فارغ، منع كميات صفرية، منع أسعار ناقصة (`NULL`)، ملاحظة بنود خارج الكتالوج | مبدأ `NULL≠0` + العقد الموحد |
| `D-09` | `G-01` | `RulesEngine.php:147-149` + `public/index.php:875` | بوابة حوكمة: منع اعتماد أي أمر يحتوي بنوداً بحالة `auto_extracted` | مواصفات الحوكمة §4.1 و §8 (ثابتة) |
| `D-04` | `V-32` | `RulesEngine.php:158-183` | إجمالي الاستشاري ≤ المقاول، وتنبيه عند تجاوز النسبة 25% | **بلا مرجع رقمي موثق** لعتبة 25% (تحتاج ربطها بنطاق `type_stats`) |
| `D-05` | `V-05` | `RulesEngine.php:188-214` | مطابقة `wo_qty_calc_rows` مقابل `wo_boq_items` بفارق > 0.01 | تنظيمي داخلي (ملاحظة: يتعارض رقمه مع فجوة `D-05` في معيار) |
| `D-06 / D-06A` | `V-06` | `RulesEngine.php:219-244` | منع `net_qty < 0` في SAP (مرتجع > مصروف) + تنبيه مواد بلا بنود | قواعد المستودع — **ملحوظة تضارب:** في معيار `D-06` هي معادلة أطوال الكابلات! |
| `D-07` | `V-07` | `RulesEngine.php:249-261` | تحقق قديم لأمر 402 يبحث عن أكواد وهمية قديمة `D-01/D-06/D-15`! | **بلا مرجع / قاعدة قديمة ميتة** (الأكواد الحقيقية 9 أرقام!) |
| `D-08` | `V-08` | `RulesEngine.php:266-286` | مطابقة `detected_wo_number` من OCR مع رقم الأمر | تنظيمي داخلي |
| `D-08B` | `V-26` | `RulesEngine.php:326-336` | تعارض رقم العقد المسجل مع العقد المستخرج من تصاريح بلدي | تصاريح بلدي + العقد الموحد |
| `D-10 / D-10B` | `V-10` | `RulesEngine.php:341-368` | اختبارات VLF/PD ≤ `floor(النهايات/2)` + تطابق عدد VLF مع PD | **تعارض 1 في Spec §2** (يتعارض مع أمر 262089911: 15 مساراً مقابل 18 نهاية) — يحتاج حسم هندسي في المرحلة 0 |
| `D-11 / D-11B` | `V-11` | `RulesEngine.php:373-429` | كشط الشوارع المصانة مقابل عرض تصريح بلدي + بندا 22–23 + عجز طول التصاريح (> 10م) | قائمة ما قبل 155 (بندان 22 و23) + تصاريح بلدي (عتبة 10م **بلا مرجع**) |
| `D-12A / D-12B` | `V-12` | `RulesEngine.php:434-508` | المنفذ > المصروف (> 1%) + نسبة المنفذ/المخطط خارج `0.5–1.5` | الدليل الإرشادي §6 (تمديد الكابل بلا سماحية) + فحص نسبة `0.5–1.5` |
| `D-13` | `V-13` | `RulesEngine.php:513-544` | كشف المرفقات المكررة وتصاريح بلدي المكررة | تنظيمي داخلي (جودة الحزمة) |
| `D-14` | `V-14` | `RulesEngine.php:549-564` | تنبيه تجاوز 60 يوماً من `delivery_date` دون اعتماد | الدليل الإرشادي §17 (مهلة التنفيذ وغرامة التأخير) |
| `D-15` | `V-33` | `RulesEngine.php:715-820` | قائمة تدقيق 23 مستنداً قبل 155 (`buildPre155Checklist`) | نموذج قائمة ما قبل إجراء 155 الرسمي (23 بنداً) |
| `D-16 / D-16B` | `V-16` / `G-02` | `RulesEngine.php:569-617` | بنود UDS غير المدرجة بالمنفذ + فارق > 30% عن UDS يستوجب تقريراً فنياً وصلاحية 3-2-2 | إجراء SEC `3-2-2` (الدليل الإرشادي §13 ص9) |

### 2.2 قواعد الحفريات والإعادة والاشتقاق من الكروكي (في `src/TrenchCalcEngine.php`)

| الكود الحالي | الاسم المقترح | الموقع الدقيق | المنطق الحالي | المرجع |
|---|---|---|---|---|
| `R-04` | `T-01` | `TrenchCalcEngine.php:152-335` | عروض الخندق (LV: 0.4/0.5/0.6...، MV: 0.4/0.6/0.9/1.2...) وأكواد الحفر الخطي المزدوجة | الدليل الإرشادي §9-1 و §9-2 + قاعدة البيانات في HORUS |
| `R-05` | `T-02` | `TrenchCalcEngine.php:300-335` | الحفر التكعيبي الإضافي: `0.065×(LV-4)×L` و `0.24×(MV-4)×L` | الدليل الإرشادي §9-4 + ورقة `قاعدة البيانات` في HORUS |
| `R-06` | `T-03` | `TrenchCalcEngine.php:339-362` | إعادة السفلتة `306010001`، الممرات `306020008` (2021 فقط)، الصبات `306020009` | الدليل الإرشادي §9-3 + المثال ص8 |
| `R-07` | `T-04` | `TrenchCalcEngine.php:913-929` | كشط رئيسي `(1-w)×L`، كشط مصان `(pw-w)×L` (`306010004` في 2021 / `306010005` في 2026)، وفرادة `306010003` (`w>1`) على الأسفلت المصان (AS) بس — مش على الشوارع الرئيسية / الفرعية (قرار المالك 2026-11-23، OR-32 = HORUS `runtime/boq/alameen/engine.py:159-165`) | الدليل الإرشادي §9-3 + مطابقة 0.000 مع ص6 أمر 252065378 (فرادته من صفوف مصان بس) + قرار المالك OR-32 |
| `R-09` | `T-05` | `TrenchCalcEngine.php:281-285, 365-378` | حفر يدوي `301030001` + النسبة الصخرية `301010307` ونسبة البلاط/الصبة `301010308` (كمية بالريال من جدول أسعار 2021/2026) | الدليل الإرشادي §9-4 و §9-5 + جدول أسعار جدة 2021/2026 (ملاحظة: جدول الأسعار مدمج لجدة فقط، لا يدعم الـ 16 إدارة بعد!) |
| `R-11` | `T-06` | `TrenchCalcEngine.php:380-386` | إعادة البلاط + البردورات `306020012 = trenchWidth` | الدليل الإرشادي §9-6 + ص6 أمر 252065378 |
| `D-01..D-04, D-07` | `K-01..K-04, K-07` | `TrenchCalcEngine.php:554-644` | اشتقاق نهايات LV (`×2`)، لحامات SP، نهايات MV، واختبارات MV | **خطأ مكتشف:** `D-07` يستخدم الكود الوهمي `701000001` بدل `310000020/23` أو `311000016/18`! و`D-06` غير منفذة هنا بالكامل |
| `R-14` | — | `TrenchCalcEngine.php:652-700` | إدخال سريع لـ 12 بند حفرية دقيقة/HDD/تمديد/لحام/نهاية | نموذج حساب الكميات الرسمي (واجهة إدخال وليست قاعدة حساب) |

### 2.3 منطق وقواعد مدفونة في الكود (في `SmartSuggestionEngine.php` و`OcrService.php`)

| الوصف | الموقع الدقيق | المرجع / الحالة |
|---|---|---|
| جدول ربط 16 مادة SAP ↔ BOQ + استبعاد `304010101` لأوامر `401/801` | `SmartSuggestionEngine.php:25-42, 399-415` | الدليل الإرشادي §6 ص4 (موثق) |
| جدول ربط `MAT_GROUP` (6 بادئات) ↔ BOQ | `SmartSuggestionEngine.php:49-56, 428-436` | مستخلص من شاشات `YSMS0H9` الحقيقية (فئة B) |
| مصفوفة صلاحيات الاعتماد (1م / 10م / 50م+ وتقرير فني > 30%) | `SmartSuggestionEngine.php:63-91` | إجراء `3-2-2` (الدليل الإرشادي §13 ص9) |
| سماحات الكابلات (5م/وصلة LV، 3م/نهاية MV 500، 2م/لحام SP) | `SmartSuggestionEngine.php:100-136` | كشف النهايات والسماحات v4 (ملحوظة: معروضة كمعلومة فقط وليست مربوطة بتسامح D-06) |
| نسب اختبارات المختبر التقديرية (1/100م تربة، 1/400م إسفلت، 1/650م مارشال) | `SmartSuggestionEngine.php:515-535` | **بلا مرجع في الدليل** ← يجب تصنيفها فئة C فقط (تعارض 4 في Spec §2) |
| قواعد التعلم التاريخي من 60 شهادة (عتبة ≥ 70%، حد 4 بنود) | `SmartSuggestionEngine.php:545-575` + `storage/historical_wo_rules.json` | أرشيف تاريخي فعلي (ملاحظة: عينات < 5 أوامر مثل 442/467/460 لا تُوسم بعد بـ «عينة صغيرة»!) |
| تحليل رموز الأوتوكاد (`3+1AS=3m`، `12CP=0 حفر`، `9X5P=45m`) | `OcrService.php:221-345` | مفاتيح ورموز المخطط الرسمية |
| الأسعار الثابتة الـ 17 للمختبر لفك الشهادة الممسوحة | `OcrService.php:550-568` | شهادة إنجاز المختبر الرسمية (**مكررة** في `contract_items` و`hydrate_252065378.php`) |

---

## 3. خريطة التكرار والتداخل (Duplication Map)

| # | الوظيفة المكررة | الأماكن المتداخلة | المشكلة الناتجة |
|---|---|---|---|
| DUP-1 | **استقبال وتصنيف وقراءة الملفات** | 1) `public/index.php:439-585` (`/orders/intake`)<br>2) `public/index.php:1075-1159` (`/documents/upload-batch`)<br>3) `public/index.php:1547-1593` (`/documents/upload`)<br>4) `BoqPreparationService.php:118-160`<br>5) `scripts/import_wo_folder.php:85-150` | كل مسار يصنّف نوع الملف (`doc_type`) ويستخرج رقم/نوع الأمر ويستدعي القراء بطريقة مختلفة! كما لا يوجد تقسيم آلي لملف PDF مجمّع. |
| DUP-2 | **التسعير وربط 2021 ↔ 2026** | 1) `CatalogRepository::resolvePriceForOrder` & `resolveConsultantPriceForOrder`<br>2) `TrenchCalcEngine.php:399, 473, 626, 682, 735` (5 مواضع تتجاهل `resolveConsultantPriceForOrder` و`findByCodeAnyYear`!)<br>3) `ExcelParserService.php:504-505` (يتجاهل `consultant_price_2021`)<br>4) `BoqRepository.php:260-275`<br>5) `SmartSuggestionEngine.php` (3 مواضع)<br>6) `public/index.php:1424-1500` | عدم اتساق أسعار الاستشاري وأكواد 2021 بين شاشات الإدخال المختلفة؛ `saveSiteAnswer()` يحوّل السعر الناقص إلى `0.0` (مخالفة لمبدأ `NULL≠0`!). |
| DUP-3 | **توليد بنود BOQ الإضافية والمختبر** | 1) `TrenchCalcEngine::saveAndApplyDrawingCounts` (`701000001` خطأ!)<br>2) `TrenchCalcEngine::addQuickSecExtras` و `addLabTestItems`<br>3) `SmartSuggestionEngine::buildSuggestions` و `applyScenarioPreset`<br>4) `OcrService::parseLabCertificatePdf` (أسعار مكررة) | نفس البند يمكن توليده من 3 مسارات بقواعد وأسعار مختلفة. |
| DUP-4 | **مصادر قوالب التصدير (نموذج 155 / SEC-26 / SEC-08 / قائمة 23)** | 1) `ExportService.php:205-330` (مصفوفات مدمجة يدوياً)<br>2) `templates/orders/export_form155.php`<br>3) `templates/orders/export_full_pack.php`<br>4) `templates/orders/export_print.php` & `export_certificate.php` | تعديل أي نص أو بند في نموذج 155 أو SEC-26 أو SEC-08 يتطلب التعديل في 3 ملفات منفصلة. |
| DUP-5 | **ملخصات المحفظة والتقارير واستعلامات SQL مكررة** | 1) `DashboardRepository.php`<br>2) `WorkOrderRepository::getExecutivePipelineSummary`<br>3) `public/index.php:279-316` (`/reports/daily-brief` SQL مكرر)<br>4) `scripts/watch_and_brief.php` (نفس SQL مكرر حرفياً!) | نفس استعلام الأوامر المتأخرة والحرجة مكتوب مرتين. |
| DUP-6 | **تضخم ملفات المونوليث** | `public/index.php` (2,059 سطراً — 57 مساراً) و `templates/orders/show.php` (2,185 سطراً — 6 تبويبات + نوافذ + JS) | صعوبة الصيانة وارتفاع احتمال كسر تبويب عند تعديل آخر. |

---

## 4. الكود الميت، السكربتات المؤقتة، ومخالفات الحوكمة/الأمان

### 4.1 سكربتات مخصوصة بأمر بعينه (ممنوعة حسب القواعد)
| الملف | السبب | القرار المقترح |
|---|---|---|
| `scripts/hydrate_252065378.php` | يحقن بيانات المختبر ومواد SAP لأمر `252065378` يدوياً | **يتشال** بعد تحويله لحالة القبول `AC-02` عبر المسار العام (وبعد موافقتك) |
| `scripts/sync_252065378_submitted.php` | يحقن 21 صف حفرية و28 بند BOQ وملخص تصاريح لأمر `252065378` يدوياً | **يتشال** بعد إثبات `AC-02` من الملفات الخام وحدها (وبعد موافقتك) |

### 4.2 سكربتات ترحيل/استيراد لمرة واحدة
| الملف | الحالة | القرار المقترح |
|---|---|---|
| `scripts/migrate_governance.php`, `scripts/migrate_starred.php` | ترحيلات لمرة واحدة مبعثرة | **تتدمج** في نظام ترحيلات مرقّم في `database/migrations/` |
| `scripts/import_2021_prices.php`, `scripts/import_horus_crosswalk.php`, `scripts/import_real_sources.php` | استيراد مراجع الكتالوج لمرة واحدة | **تُحفظ** ضمن `database/seeds/` أو تُدمج في أداة استيراد موحدة للكتالوج |
| `scripts/bulk_hydrate_alsahly.php`, `scripts/cleanup_and_reprocess_ocr.php`, `scripts/sync_alsahly_asbuilt.php` | سكربتات معالجة دفعية مؤقتة بمسارات ثابتة | **تتشال** بعد نقل وظيفة المعالجة الدفعية إلى `IntakeService` (وبعد موافقتك) |
| `scripts/setup_production_team.php` | **مخالفة أمان:** يحتوي كلمات مرور أولية بنص صريح | **يتشال فوراً في المرحلة 0** ويُستبدل بآلية CLI/إدارة تقرأ من `.env` وتفرض تغيير كلمة المرور عند أول دخول |

### 4.3 كود ميت ومخالفات حوكمة مكتشفة
1. **قاعدة `D-07` في `RulesEngine.php:250-261`:** تفحص وجود أكواد قديمة غير مستخدمة (`D-01/D-06/D-15`) بدل أكواد العقد الموحد (9 أرقام) — عملياً كود ميت يعطي تنبيهاً كاذباً على كل أمر 402!
2. **كود `701000001` في `TrenchCalcEngine.php:615`:** كود غير موجود في الكتالوج الرسمي — ينتج عنه بند غير مسعّر (`NULL`) عند حفظ أعداد الكروكي.
3. **حذف صلب (Hard Delete):** `WorkOrderRepository::deleteOrder()` و `DocumentRepository::delete()` يحذفان السجلات والملفات نهائياً بلا أرشيف ناعم وبلا منع بعد الاعتماد.
4. **ملف `.env` غير موجود بعد:** إعدادات قاعدة البيانات موجودة في `config/config.php` مباشرة، وحقل `must_change_password` غير موجود في جدول `users`.
5. **غياب دور «مالك القواعد» (`rule_owner`):** الأدوار الحالية 5 (`admin`, `engineer`, `reviewer`, `approver`, `finance`) ولا يوجد فصل لصلاحية تعديل سجل القواعد.

---

## 5. قائمة تكافؤ الميزات (Feature Parity Checklist — يجب بقاؤها 100% بعد إعادة التنظيم)

- [ ] **FP-01:** تسجيل الدخول/الخروج، حماية CSRF، والجلسات الآمنة.
- [ ] **FP-02:** صلاحيات RBAC (HTTP 403 للمهندس على الاعتماد، الحذف، المستخدمين، النسخ الاحتياطي، وسجل القواعد).
- [ ] **FP-03:** النسخ الاحتياطي والتحقق من الاستعادة الفعلي مع بصمة SHA-256 + المهمة المجدولة اليومية.
- [ ] **FP-04:** سجل أوامر العمل: البحث الفوري (`Ctrl+K`)، الفلاتر (الحالة، سنة العقد، المرحلة، المفضلة ★)، الترقيم، التبديل جدول/بطاقات، الكثافة المضغوطة، وتصدير CSV.
- [ ] **FP-05:** لوحة المسار التنفيذية القابلة للطي (9 مراحل) + درج «موجز MI PRO الذكي» + عرض «آخر إصدار معتمد».
- [ ] **FP-06:** إنشاء أمر عمل يدوي (صفحة ونافذة سريعة) + استقبال الملفات والفولدرات المتعددة.
- [ ] **FP-07:** قراءة PDF المتجه (AutoCAD) وOCR للصور/الممسوح بدون إنترنت (`PyMuPDF + WinRT + Tesseract`) + تصحيح نص OCR يدوياً.
- [ ] **FP-08:** المحللات الـ 6 المتخصصة (رموز الأزبلت `AS/NG/T/I/CP/3+1AS/9X5P/2M/4M/SP`، تصاريح بلدي، شهادة المختبر الممسوحة، `YSMS0H9 + MAT_GROUP`، تقرير مستودع المقاول، ومقايسة `UDS`).
- [ ] **FP-09:** محرك الحفريات `TrenchCalc` بمطابقة `0.000` للمثال الرسمي ص8 (`74,302.00 / 5,131.20 ر.س`) ولـ 21 صف أمر `252065378`.
- [ ] **FP-10:** أعداد الكروكي المشتقة (`K-01..K-07`) + الإدخال السريع للبنود الإضافية والمختبر.
- [ ] **FP-11:** حصر الكميات المستورد + كشف وحسم الفروقات بين الحصر وبيان الأعمال.
- [ ] **FP-12:** بيان الأعمال المسعّر بـ `NULL ≠ 0`، بحث الكتالوج الحي، التصفية الفورية، تتبع المصدر والمعادلة، وتعديل/حذف البنود.
- [ ] **FP-13:** المراجعة السريعة خطوة بخطوة بجانب الكروكي (`Enter` / AJAX) + تأكيد الكل + بوابة `D-09` الثابتة.
- [ ] **FP-14:** التجهيز التلقائي الشامل + الإكمال التلقائي للبيانات الفارغة مع إظهار المصدر.
- [ ] **FP-15:** محرك الاقتراحات الذكية (`SAP↔BOQ`، البنود المتلازمة، العكسي للمواد، التعلم التاريخي، قوالب السيناريوهات الستة، تعديل الكمية قبل التطبيق).
- [ ] **FP-16:** التسعير والتحويل الكامل `2021 ↔ 2026` (952 بنداً، 842 مطابقة، أسعار المقاول والاستشاري للسنتين).
- [ ] **FP-17:** جميع قواعد التدقيق (`D-01..D-16B` + قائمة ما قبل `155` الـ 23 بنداً) مع تسجيل القرارات وأزرار الإصلاح السريع.
- [ ] **FP-18:** اعتماد الأمر، قفل الإصدار، حفظ لقطة الإصدار (`wo_versions`)، وفتح إصدار جديد `v2+`.
- [ ] **FP-19:** دورة التحصيل المالي (الشهادة، المستخلص، الضريبة 15%، الخصم، الصافي، التحصيل).
- [ ] **FP-20:** صرفيات SAP المركزية + مواد الأمر + بحث كتالوج المواد الـ 161.
- [ ] **FP-21:** إدارة كتالوج العقد الموحد (عرض، إضافة/تعديل، استيراد Excel، قوالب تنزيل).
- [ ] **FP-22:** التصدير الرسمي الموحّد بتكافؤ `0.01 ر.س`: Excel (12 ورقة HORUS/السهلي)، حزمة 7 نماذج PDF، طباعة المقايسة، نموذج 155، والشهادة.
- [ ] **FP-23:** لوحة التحكم التنفيذية + تصدير Excel للمحفظة + التقرير اليومي التنفيذي (`/reports/daily-brief`) + مراقب `/health` + مهمة `MI-PRO-DailyBrief`.
- [ ] **FP-24:** الحفاظ على كل البيانات الحقيقية في `mi_pro` بدون فقدان أي سجل.

---

## 6. خطة الترتيب والهيكل المستهدف (المرحلة B — للتنفيذ بعد موافقتك فقط)

### 6.1 الهيكل المستهدف المقترح (`src/`)
```text
src/
├── Core/          Database, Env, Security, Auth, Helpers, AuditLogger, BackupService
├── Intake/        IntakeService (مسار واحد لاستقبال/تقسيم/تصنيف/قراءة كل الملفات + الفولدرات)
├── Extraction/    DocumentExtractorInterface + AutoCadExtractor, BaladyPermitExtractor,
│                  LabCertExtractor, YsmsExtractor, WarehouseExtractor, UdsExtractor, ExcelExtractor
├── Pricing/       PricingService (المصدر الوحيد لأسعار 2021/2026، أسعار الاستشاري، والمطابقة 2021↔2026)
│                  + CatalogRepository + CalculationEngine
├── Rules/         RuleRegistry (جدولا rules و rule_versions بـ K/T/V/S/Q/G + الأسماء البديلة)
│                  + TrenchCalcEngine + RulesEngine + DrawingRulesEngine
├── Suggestions/   SuggestionEngine (فئات A–D، بطاقة الاقتراح، أسباب الرفض، التعلم type_stats)
├── SiteQuestions/ SiteQuestionService (كتالوج Q-01..Q-15 في قاعدة البيانات حسب نوع الأمر + بوابة المنع)
├── Workflow/      WorkOrderRepository, BoqRepository, LifecycleRepository, SoftDelete & Versioning
├── Export/        SubmissionPackDataBuilder (مصدر بيانات واحد) + ExportService (Excel/CSV) + قوالب PDF
└── Http/          Router + Controllers مقسمة (OrdersController, ReviewController, DocumentsController,
                   BoqController, ExportController, AdminController, DashboardController)
```

### 6.2 قرار صريح لكل عنصر حالي

| العنصر الحالي | القرار | التفصيل والسبب |
|---|---|---|
| `src/Database.php`, `Security.php`, `AuditLogger.php`, `BackupService.php`, `SimpleXlsx.php`, `LifecycleRepository.php`, `SapRepository.php` | **يبقى** | كود نظيف ومحدد المسؤولية؛ يُنقل داخل المجلد المناسب مع تحديث `config` لقراءة `.env`. |
| `src/Auth.php` | **يبقى ويُطوَّر** | إضافة دور `rule_owner` وإجبار تغيير كلمة المرور عند أول دخول (`must_change_password`). |
| `public/index.php` (2,059 سطراً) | **يتدمج / يُقسَّم** | تحويله لموجّه رشيق (`< 120` سطراً) يستدعي Controllers واضحة في `src/Http/`. |
| `templates/orders/show.php` (2,185 سطراً) | **يُقسَّم** | فصل التبويبات إلى قوالب جزئية (`tabs/review.php`, `tabs/documents.php`, ...) + شاشة «جاهز للمراجعة» بـ 4 صناديق مرتبة. |
| مسارات الرفع الـ 5 (`intake`, `upload`, `upload-batch`, `autoPrepare`, `import_wo_folder`) | **تتدمج في `IntakeService`** | إنهاء التكرار، وإضافة تقسيم الـ PDF المجمّع وتصنيف الصفحات وعمود «المطلوب منك». |
| `src/OcrService.php` + `src/ExcelParserService.php` | **تتدمج تحت `Extraction/`** | كل قارئ بواجهة موحدة تُرجع `(القيمة، المصدر، الثقة، المرجع)` مع إزالة تكرار أسعار المختبر الـ 17. |
| مواضع التسعير الـ 6 المتفرقة | **تتدمج في `PricingService`** | مصدر وحيد لأسعار 2021/2026 للمقاول والاستشاري، وإصلاح مخالفة `0.0` في `saveSiteAnswer()` و`701000001` في `D-07`. |
| `src/RulesEngine.php` + `TrenchCalcEngine.php` | **تُربط بـ `RuleRegistry`** | نقل كل القواعد لجدولي `rules` و`rule_versions` بالبادئات `K/T/V/S/Q/G` مع حفظ الأرقام القديمة كـ `aliases`، وحذف `D-07` الميتة (`D-01/D-06/D-15`). |
| `src/SmartSuggestionEngine.php` | **يتطور إلى `SuggestionEngine`** | تطبيق فئات الثقة `A–D`، بطاقة الاقتراح، أسباب الرفض، دمج المصادر، و`type_stats`. |
| `TrenchCalcEngine::siteQuestions()` (5 أسئلة ثابتة) | **يتدمج ويُستبدل بـ `SiteQuestionService`** | نقلها لجدول `site_questions` (`Q-01..Q-15`) حسب نوع الأمر مع بوابة منع الاعتماد. |
| `ExportService.php` + قوالب `export_*.php` | **تتدمج بياناتها في `SubmissionPackDataBuilder`** | مصدر واحد لبيانات نموذج 155 وSEC-26 وSEC-08 وقائمة الـ 23 بنداً يُغذّي Excel وPDF معاً. |
| `DashboardRepository.php` + `/reports/daily-brief` + `watch_and_brief.php` | **تتدمج الاستعلامات في `DashboardRepository`** | إلغاء تكرار SQL التقارير اليومية. |
| `WorkOrderRepository::deleteOrder` + `DocumentRepository::delete` | **يتطور لحذف ناعم** | إضافة `deleted_at/deleted_by/delete_reason` + منع الحذف بعد وجود إصدار معتمد. |
| `scripts/hydrate_252065378.php`, `scripts/sync_252065378_submitted.php` | **يتشال (بعد موافقتك)** | سكربتات مخصوصة بأمر واحد؛ تُستبدل بحالة القبول `AC-02` عبر المسار العام. |
| `scripts/setup_production_team.php` | **يتشال (بعد موافقتك)** | يحتوي كلمات مرور افتراضية؛ يُستبدل بإعداد عبر `.env` وتغيير إلزامي عند أول دخول. |
| `scripts/bulk_hydrate_alsahly.php`, `cleanup_and_reprocess_ocr.php`, `sync_alsahly_asbuilt.php` | **يتشال (بعد موافقتك)** | سكربتات مؤقتة بمسارات ثابتة؛ وظيفتها تتدمج في `IntakeService`. |
| `scripts/migrate_governance.php`, `migrate_starred.php` | **تتدمج في `database/migrations/`** | ترحيلات قاعدة بيانات منظمة وقابلة للتتبع. |
| `scripts/extract_pdf.py`, `winrt_ocr.ps1`, `scheduled_backup.php`, `watch_and_brief.php`, `import_wo_folder.php`, `Install-DailyBackupTask.ps1`, `Setup-LaragonApache.ps1` | **يبقى** | أدوات تشغيلية أساسية (تُحدَّث لاستدعاء الخدمات الموحدة وقراءة `.env`). |
