# MI PRO — HANDOFF (2026-12-06، آخر تحديث 13:30)

## الحالة الحالية
- الفرع: `fix/fix-plan` متفرّع من `wip-stage5`. ما فيش push ولا tags.
- آخر commits:
  - `eb3f0b5` P0-1 (كود بس): صفوف الحفر من الكروكي بقت idempotent، والأطوال اللي مش منطقية بتترفض، وV-25 بقت مانع حرج فوق 20%.
  - `5fbdd0d` / `f568c5b`: جداول dry-run لـ P0-2، وP1-8 (سنة الأسعار بتتحدد من العقد).
  - `9b5cd22` / `08d3476`: إعادة استيراد SAP لأمر 172 (بموافقة)، وتكلفة المواد الناقصة بقت NULL («ناقصة»).
  - قبلهم: P0-T (الاختبارات معزولة على mipro_test)، وP0-4 (استيراد SAP بأسماء الأعمدة)، وP1-7 (تحذيرات PHP).
- migration 003 اتلغت بقرار المستخدم، وفضلت على `wip-stage5` من غير ما تتشغل.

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

## مشاكل مفتوحة / قرارات
1. P0-2: المستخدم وافق على (A) حسب رسالة الـ coordinator. المطلوب: باك أب، ثم dry-run، ثم migration لتصحيح الأكواد، ثم تحديث اختبار Lightning. وكمان إيقاف D-01..D-15 من غير ما نمسحها، وQ-13 يتربط ببند أو يتعلم «بدون بند تعاقدي»، وأسعار 2021 الناقصة (191 بند) ندوّر عليها في `D:\Deskt` و`C:\Users\ibrha\OneDrive\Alsahly` قراءة بس.
2. P0-1: أمر 172 لسه فيه صفوف مكررة وصف NG 7971 م. الرقم 7971 هو مجموع 207 علامة «xx.0NG» على كروكي الشبكة كلها (المستند 66، محطات S/45141..45145)، يعني مش خطأ قراءة. إعادة حساب 172 تعديل داتا محتاج موافقة، والرقم النهائي المستخدم بيعتمده من المستند.
3. مصدر تكلفة المواد (قائمة أسعار مواد / SAP material master): مستني ملف من المستخدم.

## الخطوة التالية بالظبط
1. P0-2 apply: البحث عن أسعار 2021 (قراءة بس)، ثم باك أب + dry-run، ثم migration 005، ثم تقرير أمر 172 قبل وبعد.
2. P0-1: إعادة حساب 172 بعد الموافقة، ثم «صائد المراجع».
3. P0-3 ← P0-6 ← P0-5 ← P1-9 ← P2-10 ← tag v1.1-stable.
