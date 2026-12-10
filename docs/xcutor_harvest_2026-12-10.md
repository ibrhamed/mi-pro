# حصاد Xcutor / HORUS ACOS لثغرات MI PRO (2026-12-10)

> قراءة بس. المصدر: نسخة المالك المفكوكة في
> `C:\Users\ibrha\AppData\Local\Temp\claude\s\907668358432\scratchpad\xcutor_src\xcutor`
> (اختصارها تحت: `X/`). محدش شغّل أو استورد أي كود منها. أسماء كلاسات MI PRO اتأكدت بـ grep في `D:\mi-pro\src`
> (OcrService، TrenchCalcEngine، SmartSuggestionEngine، BoqPreparationService، RulesEngine، DocumentRepository، IntakeService).
> ملحوظة: `segments_table.py` و`asbuilt_calc.py` و`engine.py` بتوع HORUS **مش موجودين** في النسخة دي. اللي بيقابلهم هنا
> `app/takeoff_groups.py` و`app/automatic_bill.py` و`web/segment-decisions.js`.

## الملخص

| # | الثغرة | الحكم | أهم ملف في Xcutor |
|---|---|---|---|
| 1 | نوع الشارع لكل مقطع والكشط | **اتحلّت** (نفس القاعدة، ومعاها اختيار لكل مقطع ومعنى العرض) | `app/automatic_bill.py:143-149`، `app/takeoff_groups.py:37` |
| 2 | قراءة شهادات VLF/PD والمعمل | **مش موجودة** (فيه بس تصنيف للصفحة/الملف إنه «اختبارات») | `app/source_reuse.py:20` |
| 3 | علامات العبور «LxNP» | **اتحلّت** (ومعاها التقاط العلامات المتقطعة ومقارنتها بجدول الرسم) | `app/asbuilt.py:6`، `app/accessory_reader.py:51-57` |
| 4 | المقايسة من «بيان الأعمال المنفذة» | **جزئي** (قاعدة عدد الكابلات + م³ الزيادة + 301010308 موجودة؛ اشتقاقها من البيان الموقّع وحفر اللحام 8.5×1.5×0.8 مش موجودين) | `app/automatic_bill.py:118-141`، `app/certificate_tables.py` |
| 5 | موازنة المواد | **اتحلّت** (بس أسماء الأعمدة مختلفة؛ اقرا التحذير) | `app/material_takeoff_balance.py:104-117` |
| 6 | الصفحات المكررة بين المرفقات | **جزئي** (بصمة بصرية لكل صفحة، بس بتتقارن على مستوى الملف كله) | `app/drawing_choices.py:9-29` |
| 7 | المرفق المعتمد، وطابور الاستثناءات، ومراجعة الاكتمال | **اتحلّت** | `app/approved_attachment.py`، `app/workflow.py:37-53,195-196`، `app/completion_review.py` |
| 8 | لوحة المراجعة (قرار / اقتراحات / معلومة) | **اتحلّت** (الفرز ده بالظبط موجود) | `app/segment_decisions.py:10-75`، `app/workflow.py:195-196` |

---

## 1. نوع الشارع لكل مقطع وكشط الأسفلت

### الكود والقاعدة

| البند | الملف والسطر | القاعدة بالظبط |
|---|---|---|
| تصنيف كل مقطع | `X/app/takeoff_groups.py:37` | `asphalt_class: Literal['unknown','main_secondary','maintained','walkway']='unknown'`. بيتحفظ في facts المقطع، وفيه version. |
| عرض المصان وحقوله | `takeoff_groups.py:34-36,69` | `maintained_street_width` (>0)، و`maintained_width_reference` (إجباري لو manual)، و`maintained_width_mode` auto/manual. |
| التصنيف المجهول = ثغرة | `takeoff_groups.py:406` | أي AS من غير تصنيف تطلع ثغرة «رئيسي/فرعي أو مصان أو ممرات». **مفيش default.** |
| **الكشط في المقايسة** | `X/app/automatic_bill.py:143-148` | `main_secondary: max(0, 1 − W) × L`، و`maintained: max(0, pw − W) × L` لو pw معروف، وإلا تطلع issue «عرض الكشط الكلي غير ثابت». الكود 306010004 لعقد 2021، و**306010006** لعقد 2026 (4400023690). ولا كود لـ walkway. |
| إعادة السفلتة | `automatic_bill.py:144` | `306010001 = L × W` (W = عرض **النموذج**، مش العرض الهندسي). |
| W = عرض جدول النموذج | `X/app/model_excavation.py:15-29`، `model_section_rules.json` | MV: 1→0.4، 2→0.6، 3→0.9، 4→1.2، 5→1.5، 6→1.8، 8→2.4. LV: 1-3→0.4، 4→0.5، 5→0.6. العمق MV=0.8 وLV=0.65. |
| من العرض المقاس للمصان | `X/app/milling_model.py:6-22` | `extra`: total = عرض + عرض الخندق. `total`: لازم ≥ الخندق وإلا invalid. `0` = مفيش كشط. الفاضي = `missing_measurement` (مش صفر). |
| عرض الخندق الافتراضي (هندسي) | `X/app/engineering_rules.py:23-32` | AS: `W = 0.20 × (n+1)`، والعمق MV 0.85 / LV 0.65 (هندسي، منفصل عن النموذج). |
| تصدير النموذج | `X/app/official_excel.py:62-75`، `official_2026_inputs.py:42-52` | المصان من غير `maintained_street_width` بيوقف التصدير. الخلايا: CA9 رئيسي/فرعي، CA10 مصان، CA11 ممرات. P = العرض الكلي. |

### مصدر التصنيف وطريقة الاختيار

| المصدر | فين | ملاحظة |
|---|---|---|
| اختيار المستخدم لكل مقطع (dropdown) | `X/web/segment-decisions.js:8` | قائمة «تصنيف الأسفلت في النموذج»: اختر / رئيسي-فرعي / مصان / ممرات. لو اخترت «مصان» يظهر صندوق الكشط (`:46`)، وفيه العرض المشتق تلقائياً أو تصحيح يدوي بمرجع (`:20-24`). |
| علامة كشط مرسومة يدوي | `X/app/milling_marks.py:7-69` | المستخدم يحدد مستطيل على الرسم ويربطه بمقاطع AS من نفس الصفحة، مع العرض والمعنى (`extra`/`total`). الاستبدال يلغي ربط المقطع بالعلامة القديمة بس، والقديم يفضل محفوظ (`:54-59`). |
| علامة حمرا «L×W» على الرسم | `X/app/asbuilt_segments.py:5,105-111` | `kind='milling_zone'` اقتراح بس، و`semantics=None` ومعاه تحذير إن العرض المكتوب مش بيثبت إذا كان إضافي ولا شامل. |
| ترتيب المصادر المسموح بيها | `X/docs/ASBUILT_ENGINEERING_RULES_SPECIFICATION.md:83-95` | ملاحظة على الرسم، أو مستند معاملة، أو محضر قياس معتمد، أو تأكيد المستخدم (بالفاعل والوقت والسبب). **مفيش أولوية تلقائية**: لو المصادر اتعارضت تتحفظ كلها لحد ما حد يحسمها. اللون واسم الملف وشكل الطريق والجهد مش بيحددوا التصنيف. |
| اقتراح خاص بأمر معيّن | `X/app/conversation_rules.json:248` (nazla_asphalt) | «رئيسي/فرعي» للنزلة 252065378/460 بس. |

### إيه اللي يتنقل لـ MI PRO

| ينقل | فين في MI PRO | ملاحظة |
|---|---|---|
| القاعدة نفسها | `TrenchCalcEngine` (:1974-1981 موجودة بالفعل) | MI PRO بيطبق `(1−w)×L` بشرط w<1، و`protectedMilling` فيه max(0). **مفيش حاجة تتنقل في الصيغة.** |
| معنى العرض extra/total، والفرق بين 0 والفاضي | `TrenchCalcEngine::streetClassSource` + حقل جديد للمعنى | ينفع لمستند المالك «N M» لما ميبقاش واضح إذا كان العرض كلي ولا إضافي. |
| تصنيف «ممرات» (walkway) | `TrenchCalcEngine` (موجود `$isAlley` لعقد 2021 → 306020008) | Xcutor ما بيطلعش كشط للممرات، وبيرفع issue للإعادة (`automatic_bill.py:122-123`). |
| علامة الكشط على الرسم | `SketchChecks` / صفحة إطار الحفريات | مقطع ← عرض ← معنى، مع استبدال محفوظ. |

**تعارضات لازم تتراجع:**
- **كود 2026:** Xcutor بيستخدم 306010006 للتصنيفين، وMI PRO بيستخدم 306010004 للرئيسي و306010005 للمصان. يتراجع على كتالوج عقد 2026 (contracts-auditor). مينفعش نختار واحد بالتخمين.
- **W:** Xcutor بيحسب الكشط بعرض **جدول النموذج**، مش `(n+1)×0.2`. لازم نتأكد إن `trenchWidth` في MI PRO هو عرض النموذج، لأن عند 4 كابلات MV مثلاً عرض النموذج 1.2 والهندسي 1.0.
- MI PRO بيشترط `pWidth > 1.0` للمصان، وXcutor مش بيشترطه.
- `nazla_asphalt` قرار لأمر واحد، **ما يتنقلش** كقاعدة عامة (حسب قاعدة «صلّح المحرك، مش الأوامر»).

---

## 2. شهادات VLF/PD والمعمل

| البند | الملف والسطر | اللي موجود |
|---|---|---|
| تصنيف الصفحة | `X/app/source_reuse.py:10-25` (`:20`) | `roles_for_page` بيعلّم الصفحة `tests` لو فيها `CABLE TEST REPORT` أو `CABLE TESTING REPORT` أو `INSULATION RESISTANCE TEST` أو `HIGH VOLTAGE TEST REPORT`. **مفيش قراءة لبند ولا لكمية.** |
| تصنيف من اسم الملف | `X/app/priority/workflow.py:57-66` | `guess_kind`: `test` لو الاسم فيه «h.t» أو «اختبار». |
| فهرس صفحات مرجع المالك | `priority/workflow.py:92-97` | `page_index.test_reports` بيتحول لقسم `test`. |
| شهادة الأعمال (مش اختبار) | `X/app/certificate_tables.py:19-65` | بتقرا جدول شهادة SEC، وده مكانه في الثغرة 4. |

**الحكم: مش موجودة.** مفيش أي ربط بين شهادة VLF/PD وبند وكمية. اللي ينفع يتنقل هو قائمة عناوين الصفحات بس، تتضاف لـ `OcrService` كتصنيف «اختبارات». القارئ الدقيق يفضل mq-whsource (حسب الذاكرة)، والكمية تتاخد من اللي الشهادة مكتوب فيها بس (الفاضي = 0).

---

## 3. علامات العبور «LxNP» ← 302010002

| البند | الملف والسطر | القاعدة |
|---|---|---|
| Regex | `X/app/asbuilt.py:6` | `(?<!\d)(\d+(?:\.\d+)?)\s*[Xx×]\s*(\d+)\s*P\b`، وبيتحفظ `kind='pipe'` و`pipe_total = L × N` (`:110-111`). |
| تجميع العلامة من أجزاء الصفحة | `X/app/asbuilt_segments.py:95-104` | نفس الـ regex على الكلمات بعد تجميعها. |
| علامة متقطعة «6X» … «2P» | `asbuilt_segments.py:112-122` | الجزء اللي آخره `X` بيتربط بجزء آخره `P` على مسافة ≤80pt، **بشرط يكون واحد بس**. بيتحفظ `pipe_fragment` ومعاه `candidate_pipe_total`، والحالة pending وتحذير. |
| ترقية الجزء لاقتراح | `X/app/accessory_reader.py:51-57` | `basis='split_pipe_tokens'` ومعاه تحذير «راجع الموضعين»، ومش بيتقبل تلقائي. |
| جدول الرسم «مواسير … M» | `accessory_reader.py:30-39,114-128` | قيمة الجدول مرجع مستقل. القيم المكررة المتطابقة بتتعرض مرة واحدة، ولو القيم مختلفة تطلع مراجعة. المقارنة: `reviewed_total` و`proposed_total` (null لو فيه موضع مجهول) و`reference`. |
| تحويلها لبند | `X/app/automatic_bill.py:62-65` | `['6','contractor','MV'] → 302010002`، و`['4','contractor','LV']` في 2026 `→ 302010001`. غير كده تطلع issue «يحتاج مطابقة القطر والتوريد والجهد». |
| قاعدة المالك | `X/app/conversation_rules.json:148` (pipe) | «6×1P = 6م مواسير؛ الطول×العدد داخل نطاق العبور فقط… لا تكرار للحفر». |
| سبب الفرق | `X/app/reconciliation.py:7` | علامات المواسير بتتجمع مرة واحدة، والاختلاف بين نسخ الرسم يفضل فرق مصدر. |

**الحكم: اتحلّت.** MI PRO عنده بالفعل `OcrService::crossingPipeLabels` (:1762) و`crossingPipeTotal` (:1785).
ينقل لـ `OcrService` حاجتين: (1) التقاط العلامة المتقطعة كمرشح pending، (2) مقارنة مجموع العلامات بجدول «مواسير» اللي على الرسم وتطلع في لوحة المراجعة.
**تعارض:** Xcutor بيطلب القطر والتوريد والجهد علشان يحدد الكود. ولازم نتأكد إن قرار MI PRO D2 بيغطي ربط 302010002 من غير القطر.

---

## 4. المقايسة من «بيان الأعمال المنفذة» / حساب الكميات

| البند | الملف والسطر | القاعدة |
|---|---|---|
| قراءة شهادة SEC حرفياً | `X/app/certificate_tables.py:19-65` | أعمدة: `ITEM NO.`، `UNIT`، `QUANTITY` أو `ACTUAL QUANTITY`، `UNIT COST`، وعمود المقاول (`مقاول\|لواقم`)، و`PLANNED`، و`BALANCE`. الأعمال: `|qty×rate − amount| ≤ 0.01` وإلا خطأ. المواد: `planned − actual = balance`. الكود 7-10 أرقام. البند المتكرر بين الصفحات = خطأ «يلزم تعيين النسخة الحالية». |
| شكل الصف | نفس الملف `:37-49` | `{row_key, kind, code, unit, actual, source_sha, source_page, source_row, source_bbox, description, estimated?, source_balance?, rate?, amount?}`. |
| ملف المالك المسلّم = مرجع مقارنة | `X/app/workflow.py:224-229`، `reconciliation.py:4-15` | `owner-submitted-reference:<oid>` في xc_meta، ويتعرض سبب لكل بند. **مش بيتنسخ كحصر.** README:175: «لا يرحّل أرقام الملف إلى الرسم لإخفاء الفروق». |
| مراجعة مواد المرجع (بترجع) | `X/app/submitted_review.py:22-40` | hash المرجع ومعاه سبب إجباري، والمستودع يفضل زي ما هو. |
| **كود الحفر حسب عدد الكابلات** | `X/app/automatic_bill.py:124-133` | MV: `301010000 + base + min(n,4) − 1`، و base=213 (AS رئيسي/مصان)، 205 (AS ممرات)، 201 (NG/بلاط). LV: base=107/103/101، و `+1` لو n≥4. الكمية = L لكل مجموعة جهد. |
| **م³ الزيادة > 4 كابلات** | `automatic_bill.py:136`، `model_excavation.py:27` | `extra = L × U(n)` لو n>4، وإلا 0. MV U = 0.24×(n−4) (5→0.24، 6→0.48، 8→0.96). الكود 301010304 (AS)، و301010302 (ممرات)، و301010301 (غير كده). |
| **البلاط 301010308** | `automatic_bill.py:138-141` | الأساس = Σ `L × rate(كود الحفر الأساسي)` لـ T/CONC، و**7% هي سعر الكتالوج**، فمتتضربش تاني (`reconciliation.py:6`). النسخة القديمة `calculations.py:92-95` كانت بتستبعد الإنترلوك. |
| عرض البلاط | `conversation_rules.json:119` | MV = max(0.40, n×0.30)، وLV = max(0.40, (n+1)×0.10). |
| اللحامات والنهايات | `automatic_bill.py:77-84` | `305020102` لكل وصلة 15ك.ف حتى 500، و`305020402` لكل نهاية محطة عادية (طرف الـ 110 مستبعد). |
| سماحات الكابل | `automatic_bill.py:157-160` | 304010202 += 3م لكل نهاية + 2م لكل لحام كامل (1م لكل طرف)، مرة واحدة بس. |
| **حفر اللحام 8.5×1.5×0.8** | — | **مش موجود.** مفيش أي أثر له. |

**الحكم: جزئي.** Xcutor بيعتبر البيان الموقّع **مرجع مقارنة**، مش مصدر بيتنسخ منه. اللي ينقل:
- `certificate_tables` (أعمدة SEC + فحص الكمية×السعر) ← `OcrService` (قارئ جديد للشهادة) + `BoqPreparationService::detectDiscrepancies`.
- جدول الأسباب لكل كود (`reconciliation.REASONS`) ← نصوص للوحة المراجعة (قسم «معلومة»).
- قاعدة min(n,4) وم³ الزيادة متطابقة مع MI PRO R-05 (`(mv−4)×0.24×L`)، فمفيش تغيير.
**تعارض:** حفر اللحام ورقم التقسيم لكل مقطع لازم ييجوا من مصدر رسمي في MI PRO، مش من Xcutor.

---

## 5. موازنة المواد

| عمود Xcutor | المصدر الوحيد | الملف والسطر | يقابله في MI PRO |
|---|---|---|---|
| `planned` | UDS «التقديرية»، اقتراح بس | `X/app/uds_planned.py:6-34` | **مالوش مقابل** (MI PRO مش بيستخدم التقديرية) |
| `issued` | UDS «الكمية الفعلية» **بس** | `X/app/intake.py:20,69-70` | **PLANNED** (= UDS الفعلية) |
| `warehouse_used` | بيان المستودع «المستخدم بالموقع» **بس**، ولازم الشيت يكون مطابق ومراجَع | `X/app/material_settlement.py:8-37` | **ISSUED** (بيان المستودع) |
| `returned` | المرتجع المكتوب صريح بس | `intake.py:70` | مرتجع |
| `takeoff_used` | الحصر من الرسم: كابل + لحام + نهاية + السماحات المؤكدة + المعدات اللي أكّدها المالك | `X/app/material_takeoff_balance.py:19-99` | **EXEC** |

- القواعد (`material_takeoff_balance.py:104-117`): `difference = takeoff − warehouse_used`، و`remaining = issued − takeoff − returned`. أي قيمة null بتفضل null.
- الكود المتنازع عليه في UDS أو المستودع = null (`:108-109`). ولو تغطية الكابل ناقصة، `takeoff_partial=true` (`:113`).
- `warehouse_evidence`: لو القيم اختلفت يبقى `conflicting_sources`، ولا التاريخ ولا ترتيب الملفات بيحسم. ولو الكود مش موجود في الشيت يبقى `not_in_source` (مش صفر).
- قاعدة المالك `conversation_rules.json:205`: «المخطط والمصروف والمستخدم بالمستودع والمؤكد بالرسم قيم منفصلة؛ تأكيد الحصر لا يبدل أصل المستودع».
- الملء بالإضافة بس (fill-only): `workflow.py:252-275` بيملأ الحقول الفاضية بس، ومن مصادر مطابقة، ومعاه audit قبل/بعد.

**ينقل لـ:** `SmartSuggestionEngine::materialVariance` / `materialFrameValues` (الحالات: verified / conflicting_sources / not_in_source / reread_conflict) و`takeoff_partial`.
**تحذيرات:**
- **الأسماء معكوسة:** `issued` في Xcutor هو PLANNED في MI PRO. متنقلش الأسماء كما هي.
- `material_settlement.py:35` بيرجع للقيمة المحفوظة `m['used']` لو مفيش بيان مستودع خالص. ده **مخالف** لقاعدة MI PRO (ISSUED = بيان المستودع بس، من غير بديل)، فمتنقلش السطر ده.

---

## 6. الصفحات المكررة بين المرفقات

| البند | الملف والسطر | القاعدة |
|---|---|---|
| بصمة لكل صفحة | `X/app/drawing_choices.py:9-29` | لكل صفحة: `sha256(get_text(sort=True))` و`sha256(pixmap@1.25x.samples)`، بعد ما تتصفّر الدورة (rotation=0). البصمات بتتجمع في digest واحد **للمستند كله**. الحدود: ≤5 صفحات، و≤8MB، و≤2500pt. فيه كاش LRU لـ 96 digest. |
| تجميع النسخ المتطابقة | `drawing_choices.py:30-60` | الأزبلت المتطابق بصرياً بيبان نسخة واحدة ومعاها aliases و`copies`. «الأصول محفوظة، ولا يدمج المسارات». |
| تكرار نفس الملف | `X/app/priority/workflow.py:84-90` | نفس الـ sha يتعرض مرة واحدة، ومعاه `aliases`. |
| تكرار الصف بين الصفحات | `certificate_tables.py:62-63` | نفس `row_key` = خطأ. |

**الحكم: جزئي.** الأداة الأساسية موجودة (بصمة نص + بكسل لكل صفحة)، لكن المقارنة على مستوى الملف كله، ومفيش رسالة «الصفحات X–Y مكررة من المرفق N».
**ينقل لـ:** `DocumentRepository` (فيه `contentHash` لكل ملف بالفعل) أو `IntakeService`: يتحفظ لكل صفحة `(doc_id, page, text_hash, pixel_hash)`، وبعدين يتقارن بين المرفقات النشطة، والصفحات المتتالية اللي بتتطابق تتجمع في مدى. الصفحات **تتعلّم بس** (أرشفة، مش حذف).

---

## 7. المرفق المعتمد، وطابور الاستثناءات، ومراجعة الاكتمال

| البند | الملف والسطر | القاعدة ونموذج البيانات |
|---|---|---|
| المرفق المعتمد | `X/app/approved_attachment.py:9-35` | لازم يتطابق مع **sha المرجع المسلّم بالظبط**، وهوية (tenant، wo، type، contract) مطابقة، والملف مربوط بالأمر، و`statement` المالك إجباري. Receipt: `{identity, sha, statement, confirmed_at, basis:'explicit_owner_confirmation', consultant_approved, uds_attached, external_write_performed:false}`. `state()` بتعيد حساب `valid` في كل قراءة. لو نفس الـ sha اتسجل تاني، بيرجع نفس الـ receipt (idempotent). |
| أدلة المراجعة (ABRC) | `X/app/asbuilt_review.py:20-21,99-114`، `migrations/asbuilt_review.sql:27-41` | الحالات `Confirmed/Assumed/Pending/Rejected`. أنواع الدليل: `drawing_locator/photo/transaction_document/measurement_record/user_confirmation`. فيه `missing_evidence[]`، والحذف ناعم (`deleted_at/by/reason`)، والدليل المكرر بيترفض (`:616`). |
| طابور الاستثناءات | `X/app/workflow.py:37-53,77-78,195-196` | كل issue: `{key,title,reason,tab,responsibility,category,decision_needed,blocks_preparation,required_at,action}`. شغل النظام = `system_processing`، ومش بيطلب إدخال تاني. |
| تصنيف القرار | `X/app/handoff_rules.py:49-62` | `required_at=='contractor_estimate'` معناه إنه بيوقف التحضير، وغير كده يبقى `followup`. |
| ترتيب الطابور | `X/app/review_intelligence.py:3-37` | conflict 100، connectivity 80، measurement 70، classification 60، completion 40. `financial_impact=None` (الترتيب هندسي). |
| الجاهزية | `X/app/workflow_readiness.py:4-25` | ملف المقاول (blockers) منفصل عن المتابعات اللاحقة. اعتماد الاستشاري وتعديل UDS = `not_verified_here`. |
| مراجعة الاكتمال | `X/app/completion_review.py:7-47` | قراءة بس: تغطية المصدر، والثغرات لها أولوية (المكرر والمختلف = 1)، و«أكثر من رسم» = أولوية 1، والمواد الناقصة، والمقارنة بالبنود. وفيه `fingerprint` sha256 للـ payload. |
| إيصال مراجعة الاستثناءات | `X/app/material_settlement.py:93-99` | `valid` بس لو `basis` (الـ hash) ما اتغيرش. |

**ينقل لـ:** `BoqPreparationService::buildWorkflowStepper` / `missingSources` (decision_needed وblocks_preparation وresponsibility)، و`RulesEngine` (أولويات الفئات). والإيصال اللي بيبطل لما الدليل يتغير ينفع لـ `ApproveFlowService`.

---

## 8. لوحة مراجعة الأمر (قرار / اقتراحات / معلومة)

| قسم MI PRO | المقابل في Xcutor | الملف والسطر |
|---|---|---|
| **محتاج قرار** | `decisions = issues where decision_needed`، و`category='evidence_review'` للمسارات الغامضة | `workflow.py:47-50,195` |
| **اقتراحات (+)** | `proposals[field] = {value, reason, sources[]}` ومعاها `conflicts[]`. **مش بتستبدل المحفوظ أبداً.** والتطبيق بيتم في دفعة atomic، ومعاه undo مقفول بالـ version | `segment_decisions.py:10-75` (context)، `:121` (batch)، `:92` (undo) |
| اقتراح نطاق التنفيذ | `construction_rule.suggestion` → `{value, reason, sources}` | `construction_rule.py:11-17` |
| **معلومة** | `followups` (`blocks_preparation=False`)، و`system_processing`، وأسباب الفروق لكل كود | `workflow.py:52,196`، `reconciliation.py:4-15` |
| أولوية جوه القسم | فئات `review_intelligence` | `review_intelligence.py:3-9` |

**ينقل لـ:** `SmartSuggestionEngine` (شكل الاقتراح `{value, reason, sources}`) و`BoqPreparationService` (تقسيم decisions/followups). القاعدة المهمة: «الاقتراح له مصدر وسبب ولا يستبدل التصحيح اليدوي» (`conversation_rules.json:220`).

---

## قرارات المالك المسجلة في Xcutor

مفيش معرّفات `OR-xx` في النسخة دي. القرارات متسجلة بـ `authority: user_correction` أو `current_user_correction` أو `source_inference`.

| المعرّف | النص (مختصر) | الملف والسطر |
|---|---|---|
| identity | كل قراءة مربوطة بالمقاول + أمر العمل + النوع + بصمة الرسم والصفحة والموضع | `app/conversation_rules.json:5` |
| scope | معدات بس / حفر وتمديد / الاتنين؛ المعدات القائمة مش تركيب جديد | `:19` |
| known | الطول والعدد والجهد من الربط الكامل؛ الربط الجزئي ما يحولش الباقي لصفر | `:33` |
| physical | الحفرية المشتركة تتحسب مرة واحدة، والطول لكل كابل | `:47` |
| engineering | العرض = (العدد+1)×0.20؛ العمق MV 0.85 / LV 0.65 (هندسي) | `:61` |
| contract | صيغ النموذج محفوظة، والتحويل للبنود منفصل، وعمق 0.80 ما يتغيرش بصمت | `:75` |
| milling | المساحة = الطول×العرض (إضافي أو شامل)؛ خانة المصان = عرض الكشط الكلي | `:89` |
| tile / tile_width | 6 اختيارات للبلاط من النموذج؛ MV=max(0.40,n×0.30)، LV=max(0.40,(n+1)×0.10) | `:104`، `:119` |
| curb | جهة أو جهتين حسب الموضع؛ متساويش طول البردورة بطول البلاط | `:134` |
| pipe | 6×1P = 6م؛ الطول×العدد جوه نطاق العبور بس | `:148` |
| cp | CP سحب، مش سطح ومش دليل على حفر | `:162` |
| ends | نهاية لكل كابل عند كل طرف محطة عادية؛ طرف الـ 110 / اللحام ما يضيفش نهاية | `:176` |
| joints | السماح 3م للنهاية و1م لكل طرف لحام؛ بكرة 500م لوحدها مش بتثبت لحام | `:190` |
| materials | المخطط والمصروف والمستخدم والمؤكد بالرسم قيم منفصلة | `:205` |
| manual / workflow | التصحيح الأحدث للموضع يتقدم؛ والحفظ يحدّث الحصر من غير اعتماد رسمي | `:220`، `:234` |
| nazla_* / entry110 / compound | قرارات خاصة بأمر 252065378/460 (رئيسي/فرعي، تربة عادية، 2م للمقطع غير المعلّم، 3+7، 1+3NG) | `:248`–`:305` |
| handoff_case_file | شهادة إنجاز المقاول = المقايسة بعد التنفيذ = موازنة الأعمال والمواد، ودول ملف واحد | `app/handoff_rules.json:13` |
| handoff_material_settlement | الفروق تتعرض بس، ومش بتوقف ملف الاستشاري ولا بتطلب إعادة إدخال | `:48` |
| handoff_approval_sequence | المقاول يجهز ← الاستشاري يعتمد ويرفق ← UDS يتعدل علشان يطابق المرفق المعتمد | `:92` |
| nazla_entrance_milling_scope | الموضع S009 بس: دخلتين 3+7، و2م إضافي (source_inference) | `:142`؛ والكود `app/handoff_rules.py:89-134` |
| post_approval_material_balance… | لما المواد تبقى «متوازن» يتطلب تحويل الأمر لـ«مراجعة المقاول للشهادة» (2026-11-08) | `:200` |
| قاعدة المالك 2026-11-09 | سطح حفرية في أزبلت لأمر منفذ = `new_trench` إلا لو فيه تصحيح | `app/construction_rule.py:7-8` |
| تأكيد 2026-10-30 | «127.5.0AS» = 127.5م (لرسم وموضع محددين) | `app/confirmed_lengths.py:1-3` |
| قرار 2026-10-29 | 20154 أمر اتقفلوا «مغلق ومنجز ومصروف» كقرار إداري | `README.md:108` |
| أسعار عقد 4400014765 | PriceList212 جدة + ملف أسعار العقد بتفويض المالك؛ والكود اللي مالوش مطابقة مالوش سعر | `README.md:128` |
| خانة المستودع الفاضية | «blank used = not used» لمستخلصات محددة، حسب سياسة المالك | `app/verified_extracts.json:46,141` |

---

## التعارض مع قواعد MI PRO

| قاعدة MI PRO | موقف Xcutor | التوصية |
|---|---|---|
| لا تخمين في البيانات | متوافق: المجهول = null، ومفيش default للتصنيف (`ASBUILT_ENGINEERING_RULES_SPECIFICATION.md:93-95`) | نتبنّاها كما هي |
| صلّح المحرك، مش الأوامر | فيه قواعد مكتوبة لأوامر معيّنة بالبصمة والإحداثيات (`handoff_rules.py:89-134`، `confirmed_lengths.py`، nazla_*) | **ما تتنقلش**. يتنقل منها المبدأ بس |
| الأرشفة بدل الحذف | ABRC فيه حذف ناعم، والاستبدال بيحفظ القديم (`milling_marks.py:54-59`). لكن `calculations.py:100` و`milling_marks.py:67` بيعملوا `DELETE` لسطور الحساب المشتقة | سطور الحساب المشتقة بس. في MI PRO نأرشفها |
| التصاريح برّه النطاق | فيه جدول `permits` في priority (`priority/workflow.py:30`) | ما يتنقلش |
| الاستشاري = 12% في 2021 | `automatic_excel.py:19`: إجمالي الاستشاري = null لو أي سعر ناقص (مش بيشتق) | يفضل اشتقاق MI PRO بالـ 12%. سلوك الـ null ما يتنقلش |
| ISSUED = بيان المستودع بس | `material_settlement.py:35` بيرجع للقيمة المحفوظة لو مفيش بيان | ما يتنقلش السطر ده |
| الفاضي في شهادة المعمل = 0 | Xcutor: الفاضي ≠ صفر بشكل عام، إلا قرار «blank used» للمستودع | نلتزم بقاعدة MI PRO في الشهادات بس |
| كود كشط 2026 | 306010006 مقابل 306010004/005 في MI PRO | يتراجع على الكتالوج (contracts-auditor) |
