# تقرير المهمة A — ثغرتا الصلاحيات G1 وG2

## النتيجة

| الثغرة | النتيجة | من يستطيع استغلالها حالياً؟ |
|---|---|---|
| G1 — `POST /orders/intake` | مؤكدة: المسار يرفع الملفات ويستدعي `autoPrepare` من دون `requirePermission` أو فحص حالة الاعتماد قبل التجهيز. | أي مستخدم مسجّل غير `viewer` يستطيع الوصول للمسار؛ يشمل ذلك `finance` و`rule_owner`. |
| G2 — إضافة وتحديث بند المقايسة | مؤكدة: مسارا الإضافة والتحديث لا يستدعيان `requirePermission('orders.edit')`. | `finance` و`rule_owner` يستطيعان الوصول للمسارين على أمر مفتوح، رغم عدم امتلاكهما `orders.edit`. |

> تحديد الأدوار هنا مبني على قائمة الأدوار والصلاحيات في `src/Auth.php`، وليس على استعلام لحساب عدد المستخدمين الفعليين في جدول `users`.

## G1 — تجهيز تلقائي عبر الاستلام

**الدليل:** في [public/index.php](/D:/mi-pro/public/index.php:572)، يبدأ مسار الاستلام من دون `requirePermission`. يعثر على الأمر أو ينشئه في الأسطر 638–661، ثم يرفع الملفات، وفي السطر 679 يشغّل:

```php
$prepService->autoPrepare($orderId, $currentUser['id'], Auth::role());
```

لا يظهر فحص لحالة الأمر المعتمدة قبل هذا الاستدعاء. وهذا يطابق G1 كما وُصف في المواصفة، التي تشير أيضاً إلى أن `calculateAndSyncBoq` قد يؤرشف بنوداً أثناء التجهيز. المصدر: [المواصفة، G1](/D:/mi-pro/docs/SPEC_DANGEROUS_BUTTONS_PREVIEW_2026-12-09.md:69).

**الأدوار:** حاجز `viewer` العام يرفض طلبات POST لهذا الدور في `public/index.php:351–354`. أما بقية الأدوار السبعة في `src/Auth.php:13–21` فلا يمنعها هذا الحاجز من إرسال الطلب. تحديداً، `finance` و`rule_owner` لا يملكان `orders.create` أو `orders.edit` وفق `src/Auth.php:24–37`، لكنهما يستطيعان بلوغ المسار حالياً لغياب فحص الصلاحية فيه. وتذكر المواصفة أن مستخدم المسار قد يصل إلى تجهيز أمر معتمد.

**الإصلاح المقترح:** اشترط `orders.create` على نقطة الاستلام، واتبع مسار G1 في المواصفة: أبقِ الرفع وقراءة الملفات، وانقل بناء المقايسة إلى معاينة محمية بالحارس؛ لا تستدعِ `autoPrepare` مباشرة على الأمر الموجود.

```diff
 if ($routePath === '/orders/intake' && $method === 'POST') {
+    Auth::requirePermission('orders.create');
     $requirePostCsrf('/orders');
```

وبعد استلام الملفات وقراءتها، يستبدل استدعاء التجهيز المباشر بما يلي، وفق التقسيم وتوقيع الحارس المحددين في المواصفة §3-6 و§3-2:

```diff
-    $prepService->autoPrepare($orderId, $currentUser['id'], Auth::role());
+    $prepService->parsePendingDocuments($orderId, $currentUser['id']);
+    $guardedBoqAction(
+        'intake.auto_prepare',
+        $orderId,
+        '/orders/' . $orderId,
+        fn(array $params) => $prepService->buildBoq($orderId, $currentUser['id'], Auth::role())
+    );
```

هذا الجزء يعتمد على إضافة `parsePendingDocuments()` و`buildBoq()` والحارس كما تصف المواصفة؛ هذه الأسماء غير مطبقة حالياً في مسار الاستلام. المطلوب أن يرفض الحارس الأمر المعتمد، ويعرض معاينة قبل تنفيذ بناء المقايسة. وتحدد المواصفة أن رفع الملفات يظل فورياً، ثم ينتقل المستخدم إلى معاينة التجهيز: [المواصفة §3-2 و§3-6](/D:/mi-pro/docs/SPEC_DANGEROUS_BUTTONS_PREVIEW_2026-12-09.md:100).

## G2 — إضافة وتحديث بند BOQ

**الدليل:**

- مسار الإضافة يبدأ عند `public/index.php:2381`، ولا يحتوي فحص `orders.edit` قبل CSRF أو قبل إضافة البند عند `public/index.php:2417`.
- مسار التحديث يبدأ عند `public/index.php:2473`، ولا يحتوي فحص `orders.edit` قبل استدعاء `updateItem` عند `public/index.php:2495`.
- بالمقابل، مسار حذف البند التالي يستدعي `Auth::requirePermission('orders.edit')` عند `public/index.php:2505–2509`، وهو النمط المناسب للمسارين.

وتؤكد قائمة الصلاحيات أن `orders.edit` ممنوح للأدوار `admin`, `engineer`, `reviewer`, `approver` فقط، وليس `finance` أو `rule_owner` (`src/Auth.php:24–37`). قائمة الأدوار نفسها تتضمن كليهما (`src/Auth.php:13–21`).

**الإصلاح المقترح:**

```diff
 if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/add$#', $routePath, $m)) {
+    Auth::requirePermission('orders.edit');
     $orderId = (int)$m[1];
```

```diff
 if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/([0-9]+)/update$#', $routePath, $m)) {
+    Auth::requirePermission('orders.edit');
     $orderId = (int)$m[1];
```

## حالات الاختبار المطلوبة

| الحالة | الدور والطلب | النتيجة المتوقعة بعد الإصلاح |
|---|---|---|
| G1 — تجهيز أمر معتمد | `engineer` يرسل `POST /orders/intake` بملف يحمل رقم أمر معتمد، مع CSRF صالح | يُستقبل الملف، لكن لا تُغيّر المقايسة أثناء الطلب؛ ينتقل المسار إلى معاينة التجهيز، ويُرفض التأكيد إذا ظل الأمر معتمداً. |
| G1 — منع دور بلا صلاحية إنشاء | `finance` يرسل `POST /orders/intake` بملف وCSRF صالحين | `403` من `orders.create`، ولا يُنشأ أمر ولا يبدأ الاستلام. |
| G1 — منع مالك القواعد | `rule_owner` يرسل `POST /orders/intake` بملف وCSRF صالحين | `403` من `orders.create`. |
| G2 — إضافة بند | `finance` يرسل `POST /orders/{id}/boq/add` إلى أمر مفتوح، بمدخلات صحيحة وCSRF صالح | `403`، ولا يُضاف بند. |
| G2 — تحديث بند | `rule_owner` يرسل `POST /orders/{id}/boq/{itemId}/update` إلى أمر مفتوح، بمدخلات صحيحة وCSRF صالح | `403`، ولا تتغير الكمية أو الأسعار أو الإجماليات. |
| G2 — تحقق من الدور المسموح | `engineer` يرسل طلب إضافة أو تحديث صالحاً إلى أمر مفتوح | يُسمح له بالوصول إلى المسار وتُطبق قواعده المعتادة. |
| G2 — منع `viewer` | `viewer` يرسل أيّاً من طلبي الإضافة أو التحديث | `403` من حاجز POST العام، دون تغيير. |

**حدود التحقق:** هذا تقرير قراءة للكود والمواصفة؛ لم تُرسل طلبات فعلية ولم تُشغّل الاختبارات.