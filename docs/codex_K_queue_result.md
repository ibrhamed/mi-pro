# طابور Codex — النتيجة

| # | اتعمل/ما اتعملش | الملفات | السبب |
|---|---|---|---|
| K1 | اتعمل | [apply_batch.ps1](/D:/mi-pro/_workspace/codex/scripts/apply_batch.ps1) | البوابة تقارن حالة 173 وأعداد ومعرّفات الصفوف النشطة والمؤرشفة بعد كل خطوة. تسمح للهجرة 034 فقط بأرشفة الصفوف 64–67 و1129–1130، وإضافة أكواد المواد والبنود المحددة في الهجرة. |
| K2 | اتعمل | [MaterialLinkRepository.php](/D:/mi-pro/_workspace/codex/src/MaterialLinkRepository.php)، [EngineeringTestSuite.php](/D:/mi-pro/_workspace/codex/tests/EngineeringTestSuite.php) | استثناء نوع الأمر يُطبّق قبل أولوية سنة السعر؛ أُضيف اختبار لصف سنة مستثنى وصف عام صالح. |
| K3 | اتعمل | [OcrService.php](/D:/mi-pro/_workspace/codex/src/OcrService.php)، [BoqPreparationService.php](/D:/mi-pro/_workspace/codex/src/BoqPreparationService.php)، [EngineeringTestSuite.php](/D:/mi-pro/_workspace/codex/tests/EngineeringTestSuite.php) | القراءة تتحقق من صف Tesseract المطابق لكود المادة، و`autoPrepare` يضيف تحذيرًا مانعًا للمستند عند عدم الاتساق. أُضيف اختبار لكمية موجودة في صف آخر. |
| K4 | ما اتعملش | `MaterialNet.php`، `database/schema.sql` | المخطط يحتوي `movement_date` ولا يحتوي عمود رقم أو معرّف للمستند؛ لذلك لم أغيّر مفتاح المستند أو أضف اختبار تعدد المستندات. |
| K5 | اتعمل | [EngineeringTestSuite.php](/D:/mi-pro/_workspace/codex/tests/EngineeringTestSuite.php) | أُضيف اختبار لسطر راجعه إنسان من مصدر يدوي يشارك كود بند حفر، للتأكد أن إعادة حساب الحفر لا تغيّره. لم يظهر ما يستلزم تعديل `TrenchCalcEngine.php`. |

**نتيجة `php -l`:** بلا أخطاء في `MaterialLinkRepository.php` و`OcrService.php` و`BoqPreparationService.php` و`EngineeringTestSuite.php`.

فحص صياغة PowerShell و`git diff --check` نجحا. لم أشغّل الاختبارات؛ الطابور يترك تشغيلها لـ`pro`. التغييرات باقية على `wip-codex-b10` دون commit. لا توجد أسئلة للمالك.