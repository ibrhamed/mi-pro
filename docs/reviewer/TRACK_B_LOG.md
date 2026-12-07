- `53a30b9` (2026-12-07 03:39, `track-ui` / `D:\mi-pro-ui`, منفذ `8087`, قاعدة `mipro_test_b`): **RN-040 / B5** — تبسيط صفحة الأمر: 3 بطاقات في المراجعة، زر أساسي واحد، إزالة الشريط السبع وبانر الخطوة التالية والأزرار الخمسة المكررة، جدول إصدارات موحّد في التسليم. النتيجة على `/orders/172`: **12 زر ظاهر** (بعد أن كان 41–69)، وصفر تكرار. للدمج من Ultra بعد المراجعة: `templates/orders/show.php`، `templates/orders/tabs/review.php`، `templates/orders/tabs/log.php`، `public/assets/css/app.css`.
- `RN-040 BOQ addendum` (2026-12-07 03:42, `track-ui` / `D:\mi-pro-ui`, منفذ `8087`): تبويب بيان الأعمال (`templates/orders/tabs/boq.php` + `public/assets/css/app.css`) — حذف أزرار حفظ/حذف/المصدر من كل سطر، تعديل الكمية بالضغط في نفس المكان (`Enter` حفظ / `Esc` إلغاء)، قائمة `⋯` ومفتاح `Delete`، ووسم مصدر هادئ. النتيجة على `/orders/172?tab=boq`: **2 زر ظاهر** (بعد أن كان 82، الهدف ≤ 10).
- `RN-040 v2 review fixes` (2026-12-07 03:45, `track-ui` / `D:\mi-pro-ui`):
  1. أي عدد غير مستورد في جدول «أعداد من المخطط» يظهر الآن `—` + `لم يُستورد المخطط بعد` بثقة `C` (إلغاء عرض `0` بثقة `A`).
  2. إزالة كل العمليات الحسابية من `review.php` بالكامل؛ القالب يعرض فقط القيم الجاهزة من المحرك (`$cableAllowances`, `$drawingCounts`, `$olapJob`).
  3. **طلبات لـ Ultra (حقول محرك ناقصة للعرض المباشر في RN-040 بدون حساب بالقالب):**
     - إرجاع `source` و`confidence_tier` لكل حقل داخل `drawingCounts` من `TrenchCalcEngine::getDrawingCounts()` (بدلاً من أرقام مجردة فقط).
     - إرجاع مصفوفة جاهزة `derived_equations` (معادلات مكتوبة مثل «221 + 11×5 = 276 ✓ يطابق جدول الرسم» + عدد نهايات LV حسب الطرف الموصّل RN-038) من المحرك (`TrenchCalcEngine` / `RulesEngine`).
     - إرجاع `olap_diff` و`olap_diff_pct` محسوبَين مسبقاً من المحرك عند وجود `$olapJob['labor_cost']`.
