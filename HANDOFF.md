# MI PRO — HANDOFF (2026-12-06، آخر تحديث 14:20)

## المرجع
- **المرجع الوحيد: `docs/MASTER_PROMPT.md` الإصدار 2** (14:20)، وROADMAP.md متكتب منه. `FIX_PLAN.md` اتأرشف في `docs/archive/FIX_PLAN_2026-12-06.md`.
- إحنا في **المرحلة 1 (الأساس)**. **ممنوع الكتابة على `mi_pro` لحد الخطوة 9**، والتطبيق يتعمل مرة واحدة في الآخر.
- نص الخطة الأصلي في `docs/MASTER_PROMPT.md`. في `CLAUDE.md` اتضافت إشارة للخطة ولأولاب بس. قواعد «اسأل في حالتين بس» و«ممنوع الكتابة على mi_pro لحد آخر المرحلة» مكتوبة في ROADMAP.md. تعديل قواعد السؤال نفسها في CLAUDE.md اترفض من نظام الصلاحيات، فمحتاج المستخدم يعتمده بنفسه.

## الحالة الحالية
- الفرع: `fix/fix-plan`، من غير push ولا tags.
- `157e44c` أسعار مقاول 2021:
  - عطل الإزاحة اتصلح في المستوردين: المطابقة بقت بـ `code_2021` بدل كود 2026.
  - migration 006 ملت 153 سعر وصححت 35 سعر متزحزح.
  - **migration 006 اتطبقت على `mi_pro` قبل تعليمة المنع.** قرار المستخدم إنها تفضل زي ما هي. الباك أب: `storage/backups/mi_pro_20261206_135410.sql`، واختبار الاسترجاع بتاعه نجح.
  - الـ 67 بند اللي اختلافهم مش واضح موجودين في `docs/audits/2021_price_review_67.csv`.
- أولاب (OLAP):
  - `src/OlapReportImporter.php`: الأعمدة بأسماء العناوين، والمفتاح (رقم + نوع + عقد).
  - migration 007 بتعمل جداول `olap_work_orders` و`olap_wo_types` وبتزرع ربط الأنواع.
  - `scripts/import_olap.php` و `scripts/olap_diff_report.php`.
  - اتطبقوا على **mipro_test بس**: 22,336 شغلانة، و18,329 رقم أمر، و67 نوع، و0 تعارض بين التقريرين.
  - تقرير الفروقات على mi_pro كان قراءة بس، ونتيجته في `docs/reports/olap_diff.md`: 65 أمر، منهم 13 مطابق، و47 فيهم فروقات (العقد 37، والنوع 10)، و5 غامضين.
- أمر 172 على live لسه: عقد 4400014765، وإجمالي 792,119.32، و13 مانع، و12 سؤال.

## أوامر التشغيل
- البيئة: PHP 8.3 (`C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe`)، وMySQL 8.4 من Laragon على 127.0.0.1:3306، والقاعدة `mi_pro`.
- **السيرفر الحقيقي** على http://127.0.0.1:8085. ده بيشغّله في الخلفية، من جذر المشروع في PowerShell:
  ```powershell
  Start-Process -FilePath 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe' -ArgumentList '-S','127.0.0.1:8085','-t','public','public\index.php' -WorkingDirectory (Get-Location) -WindowStyle Hidden -RedirectStandardError storage\logs\server_8085.log -RedirectStandardOutput storage\logs\server_8085.out.log
  ```
  - التأكد: `(Invoke-WebRequest http://127.0.0.1:8085/login -UseBasicParsing).StatusCode` لازم يرجع 200.
  - الإيقاف: `Stop-Process -Id (Get-NetTCPConnection -LocalPort 8085 -State Listen).OwningProcess`
  - بديل بنافذة ظاهرة: `Start-MI-PRO.bat`.
  - لازم تبعت الـ router `public\index.php`.
- **الاختبارات**: `powershell -ExecutionPolicy Bypass -File tests/run_tests.ps1 -Suite all`. بتنسخ mi_pro لـ mipro_test وبتشغّل سيرفر اختبار على 8086، وما بتلمسش الداتا الحقيقية.

## الاختبارات (آخر تشغيل)
- Engineering: الـ 24 suite اشتغلوا كلهم. فيه فشل واحد معروف بيستنى قرار، وهو Lightning (أكواد P0-2)، والـ exit = 3.
- Acceptance: 16/16.

## الخطوة التالية بالظبط (المرحلة 1)
- **اتعمل:**
  - كتالوج 2021 كامل (migration 008، اتجربت على mipro_test).
  - البحث الصارم حسب العقد، والبحث بكود 2021.
  - `run_tests.ps1` بيطبّق 005 و007 و008 على نسخة الاختبار.
  - مرجع أمر 252017451. **الأمر ده مش موجود في mi_pro، وما اتعملوش أي تعديل.**
- **الخطوات الجاية:**
  1. المفتاح المركّب (رقم + نوع + عقد) في `work_orders` (migration)، وحسم الـ 11 الغامضين بالنوع اللي في اسم ملف SAP/المرفقات.
  2. migration تطبيق رؤوس الأوامر من أولاب (العقد، والنوع، والسنة)، مع dry-run وجدول قبل/بعد.
  3. D-01..D-15: نشيل ربطها بالأنواع.
  4. قاعدة العمالة 0.5×–3×.
  5. ترتيب الأنواع اللي من غير سيناريو حسب عدد الأوامر.
  6. أرشفة صفوف R-04 المكررة في 172.
  7. الخطوة 9.
