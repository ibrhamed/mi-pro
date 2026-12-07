# ملاحظات المهندس على DB-1 (وكيل قراءة فقط، 2026-12-07)

المراجع اتأكد من بندين بس: محول `TFMR` غير مكتشف، وcollation الجداول `utf8mb4_unicode_ci`. الباقي منقول من الوكيل.

## مكان الربط في الكود
- `src/SmartSuggestionEngine.php:60-77` (`MATERIAL_TO_BOQ_MAP`، 16 مادة، استثناء 401/801 لـ `8111005/6`)، `:85-92` (مجموعات)، `:734-823` (أكواد ثابتة وfallback بالوصف).
- مستهلكين: `RulesEngine.php:504-521, 1156-1157` · `TrenchCalcEngine.php:558` · `OrderFrameChecks.php:54,105` · `public/index.php:2652`.
- ثوابت منفصلة: `RulesEngine.php:1115-1126, 1150` · `SiteQuestionService.php:211-228`.

## عيب قائم
`8569114` وصفه `TFMR,...` والكود بيدور على `TRANSFORMER`/`PACKAGE SUB`/`محول` (`SmartSuggestionEngine.php:801`، `SiteQuestionService.php:220`)، فالمحول مش بيتشاف. يتصلح في commit لوحده.

## عيوب مسودة `021_draft_knowledge_tables.sql` (ما تتنفذش زي ما هي)
- من غير `COLLATE utf8mb4_unicode_ci` ← الـ JOIN هيفشل.
- الزرع من CSV هيفشل: قيم `relation`/`qty_basis` عربي، و`price_year` فاضي للملحقات، و`unlinked` برة الـ ENUM.
- ناقص `exclude_wo_types` (من غيره الفحص يطلب `304010101` على 401/801 وV-30 يمنعه).
- مفيش منع لبندين `active` لنفس المادة/السنة/العلاقة، ومفيش CHECK ولا `updated_at`.
- الأربع تغييرات تتفصل: migration للجدول لوحده، وidempotent.

## الفحص المانع
- دالة في `RulesEngine::evaluate()` بشدة `error` (المنع موجود: `public/index.php:1048-1056` و`templates/orders/show.php:99`).
- `RN-039` حاجز `V-42` لنفس الفحص كـ warning. رفعه لـ error بموافقة المالك.
- `changeStatus` بيفحص علامات الفريم بس، فمسارات غير `/status` بتعدي أخطاء القواعد.
- صفوف `active` لسنة العقد بس، وتجميع المواد على نفس البند، و`per_site` وجود بس، والاستثناء قرار مسجل لكل بند.
- **قرار قبل التنفيذ:** نقص الكمية على 172 هيمنع كمان `305010301` (31/60) و`305010302` (62/64) و`305020102` (19/26)، ودي كميات قررها المالك. توصية المهندس: البند المفقود والمعدة الناقصة `error`، ونقص الكابل/الوصلة/النهاية `error` يقفله قرار مسجل.

## الترتيب
1. الجدول + زرع ثوابت الكود الـ16 كما هي.
2. `MaterialLinkRepository` والكود احتياطي. الناتج مطابق قبل وبعد.
3. زرع CSV (تغيير سلوك، بتقرير فرق للأوامر الـ5).
4. `V-42` + `RuleRegistry` + زر إصلاح في `review.php`.
5. إصلاح `TFMR`.
6. `tests/run_tests.ps1` و`scripts/apply_batch.ps1`.
