# مواصفة نقل قارئ وعارض الأزبلت من HORUS إلى MI PRO — 2026-12-09

> كتبها: [ultra] (قراءة وتحليل بس). ما اتعدّلش أي كود، وما اتشغّلش أي سيرفر أو artisan أو migration.
> الاختصارات: `H:` = `C:\laragon\www\horus` (Laravel + محرك Python مساعد). `X:` = `D:\HORUS ACOS\apps\xcutor\app` (المصدر الأصلي اللي H نسخ منه). `G:` = `G:\ملفاتي\HORUS ACOS  MAQAWELONA`. `M:` = `D:\mi-pro`. `GOLD:` = `D:\Deskt\HORUS_LARAVEL_DATA`.

## 0. الخلاصة في سطور
| النقطة | الحقيقة بالدليل |
|---|---|
| فين المحرك الحقيقي في HORUS؟ | مش في PHP. Laravel بيشغّل `H:scripts/render/pdf_render.py` (PyMuPDF) عن طريق `H:app/Services/SourceDrawingRender.php:118-142`، والأوامر متعرفة في `pdf_render.py:65-76`. القراءة نفسها في `H:scripts/render/xc/` (15 ملف، حوالي 1,855 سطر). |
| هل فيه نسخة أحدث؟ | `X:` هي **المصدر**. و`H:scripts/render/xc` نسخة منها «متقلّمة» ومن غير قاعدة بيانات (`H:scripts/render/xc/__init__.py:1-7`). منطق الكشف واحد. مثلاً `equipment_inventory.detect` هو هو، والفرق إن X فيها دوال DB زيادة (`build`, `source_inventory`). **انقل من H، لأنها نظيفة ومن غير DB.** |
| MI PRO واخد إيه أصلاً؟ | `M:tools/drawing_reader/engine/network.py` هو هو `G:engine/network.py` حرف بحرف (`diff --strip-trailing-cr` = متطابق، commit b638a636). يعني MI PRO **واخد بالفعل** قارئ MAQAWELONA (مفتاح الألوان، وعدّ الكابلات، والأطراف). **الجديد اللي يستاهل يتنقل هو قارئ H/X**: المقاطع، والمواسير، والكشط، ورموز المعدات، والوصلات، وجدول الملخص، والعارض. |
| كلام المالك «بيقرا كل المقاسات» | **صح للمقاطع.** golden أعمى على 691 قراءة أكدها المالك: التطابق 99.9%، والطول 99.7%، والسطح 99.7%، وعدد الكابلات 83.2% (`GOLD:inventory/ASBUILT_GOLDEN_20261126.md`). |
| كلام المالك «بيربط كل فيدر» | **نص صح.** الربط **بإيد المستخدم بمساعدة الرسم**: بيتتبّع المسار المتجه وبعدين المستخدم يضغط «ربط مقاطع». الـ golden **ما بيقيسش** الفيدر («feeder 0/343» قبل، وبعدها اتشال من القياس لأنه تأكيد بشري: `H:app/Console/Commands/AsbuiltGolden.php:19-20`). |
| كلام المالك «بيقرا كل حاجة على الرسم» | بيقرا الرموز والأسماء، لكن **عمره ما بيستنتج تركيب أو تنفيذ**: `action='unknown'` و`installed_quantity=None` (`H:scripts/render/xc/equipment_inventory.py:57-58`). |

## 1. المحرك المشترك: الدخل والخرج
- **الدخل:** بايتات PDF (أو صورة تتحول PDF)، وقايمة صفحات (بحد أقصى 40)، وملفات بيانات: `cable_palette.json` و`drawing_symbol_rules.json`، وملفات خاصة اختيارية (`H:app/Services/SourceDrawingRender.php:46-55`).
- **الخرج** (`H:scripts/render/xc/asbuilt.py:194`، والدالة `extract` في السطور 110-194):
```
{observations:[{page,bbox[4],raw_text,kind:segment|pipe|pipe_fragment|milling_width|milling_zone|joint|termination,
  length,surface,cable_count,voltage,proposal{cable_count,stable,sample_counts,offsets,cross,direction,warnings[],
  milling_candidates[],authority:'proposal_only'},source_id(sha20),state:'pending',method}],
 metadata_readings[], accessory_summaries[], pages[{page,width,height,method,cable_line_segments}],
 detected_work_orders[], methods[], limitations[]}
```
- `source_id` = sha256 لـ (الرسم، والصفحة، والنوع، والـ bbox، والنص) (`asbuilt_segments.py:9-10`). ده اللي بيخلّي المراجعة تفضل ثابتة لما نعيد القراءة.
- الاعتمادات: `pymupdf` بس، والمكتبة القياسية، وTesseract أو Windows OCR للصفحات الممسوحة (`asbuilt.py:62-91`). الـ venv بتاع MI PRO فيه `pymupdf` (`M:tools/drawing_reader/SOURCE.md:19`). ⚠️ قبل الاعتماد لازم نتأكد إن نسخة pymupdf متطابقة، وده بتشغيل الـ golden (البند 11).

---

## 2. القدرات العشرة

### 2.1 قياسات المقاطع حسب كود السطح (AS/NG/T/I/CP)
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه.** `asbuilt.py:7` في `PATTERN`، ونطاقه `(AS|NG|CP|T|I)`، ويقبل الصيغة المركّبة `3+1AS`. تجميع النص المتقسّم والمكانين في `asbuilt_segments.py:78-103` و`horus_marks.py:28-45`، وده بيصلّح `A5→AS` و`N6/NQ→NG` و`O→0` والفاصلة العشرية `12,5`. |
| عدد الكابلات (اقتراح) | `asbuilt.py:37-61` (`count_proposal`): خطوط ملونة موازية على بُعد أقل من 24 pt من مركز الوسم. وبعدها 3 عينات (−1.5 و0 و+1.5): لو اتفقت يبقى «ثابت»، ولو اختلفت ياخد الأغلبية ويطلع تحذير (`asbuilt_segments.py:121-140`). |
| الجهد | `MV` بس لو كل وسوم الصفحة ≤36kV، ومفيش LV/LT، ومفيش أزرق (`asbuilt.py:164-169`). |
| الوسم المركّب `+` | `length=None` ومعاه تحذير «رمز مركب: لا يثبت طول حفرية» (`asbuilt.py:170-174`). يعني **عمره ما بيعمل مقطع لوحده طوله 1 م**. |
| البرواز/الجدول | أي قراءة جوه منطقة الميتاداتا بتروح `metadata_readings` ومش بتتحسب (`asbuilt.py:160-163`، والمناطق من `drawing_layout.py:99-164`). |
| الدقة | golden أعمى: الطول 689/691، والسطح 689/691، وعدد الكابلات 575/691 (`GOLD:inventory/ASBUILT_GOLDEN_20261126.md`). وفي الأمر 262089911 (74459b) عدد الكابلات 75.3%، و252042997 جاب 100%. الأداة: `H:app/Console/Commands/AsbuiltGolden.php:86-119` (مطابقة واحد لواحد بأقرب وسم متداخل). |
| MI PRO دلوقتي | `M:tools/drawing_reader/read_drawing.py:31`، ونطاقه `LABEL=(AS|NG|CP|T|CONC)`: **مفيهوش `I`، ومفيهوش الصيغة المركّبة `+`** (الوسم ده بيضيع خالص). وكمان `network.py:24` من غير `I`. |
| فجوة من مفتاح المالك | المفتاح بيكتب `AS25` (الكود الأول)، والمحرّكين الاتنين بيستنوا `25AS` (الرقم الأول). **لازم نقبل الترتيبين** (سطر regex). و`AS3+1` حسب المفتاح معناها 3 م حفر + 1 م سماح للوصلة. HORUS بيوقفها للمراجعة، وMI PRO يطبّق قاعدة المفتاح: الطول = الرقم الأول، والسماح = التاني، والمصدر = PDF المفاتيح. |
| صعوبة النقل | **نسخ كما هو** (`asbuilt.py` و`asbuilt_segments.py` و`horus_marks.py` و`drawing_layout.py` و`confirmed_lengths.py` و`scan_reader.py`)، وبعده **تكييف صغير** للترتيب العكسي ولقاعدة `+1`. |
| ملفات MI PRO | جديد: `tools/drawing_reader/xc/` (الحزمة كلها) و`tools/drawing_reader/horus_extract.py` (غلاف بيقلّد `H:scripts/render/commands/asbuilt_extract.py:5-17`). تعديل: `src/DrawingReader.php` (تشغيل تاني بيحفظ `<time>.horus.json`) و`src/DrawingCompare.php` (يعرض الأعمدة الجديدة). |

### 2.2 مفتاح الألوان ← مقاس الكابل
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه، بس بطريقة تانية.** لوحة ثابتة من المالك `H:database/source-cable-palette.json`: أحمر MV500، وأزرق LV300، وبنفسجي LV185، وأسود LV70 (ومعاه `black_requires_conductor_evidence`). وفيه تجاوز لكل رسم بالـ sha في `H:database/source-drawing-symbol-rules.json` (`drawing_overrides` لكل رقم مسار، و`measurements` بعدد MV500/LV300). تصنيف RGB في `drawing_colors.py:12-18`، والأولوية مكتوبة في `precedence` جوه اللوحة. |
| الأسود 70 | `black_conductors.py:191` (`identified`)، ومعاه golden مستقل: `GOLD:test-fixtures/black-conductors-acceptance/golden.json`. |
| قراءة مفتاح الرسم نفسه | **مش موجودة في H.** موجودة في **MI PRO**: `network.py:48-63` (`legend()`) بيقرا «500 SQMM» ويربطه بالشرطة الملونة اللي جنبه، ولو مالقاش بيرجع لـ `drawing_key.json`. |
| الدخل والخرج | الدخل `page` و`sha`، والخرج `[(a,b,color)]` لكل خط بعد ما يشيل مناطق البرواز (`drawing_colors.py:26-41`). |
| صعوبة النقل | **تكييف:** نسيب `legend()` بتاع MI PRO هو المرجع الأول (مفتاح الرسم = المرجع الرسمي، حسب قاعدة المالك)، ونضيف من H: (1) البنفسجي 185 والأسود 70 بشرط دليل الموصّل، و(2) ملف تجاوز لكل رسم بالـ sha، و(3) سلسلة الأولوية. ولو المفتاح مش موجود: الأحمر MV والباقي LV، ومعاه تنبيه (قاعدة المالك). |
| ملفات MI PRO | `tools/drawing_reader/data/cable_palette.json` (جديد، نسخة من H)، و`tools/drawing_reader/data/drawing_symbol_rules.json` (جديد، فاضي `{}`)، و`tools/drawing_reader/xc/drawing_colors.py` (يقرا legend() الأول). |

### 2.3 رموز المعدات ونهايات الكابلات (RN-047)
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه، وهو أقوى جزء.** <br>• رمز معدة متصلّب X (مربع فيه قطرين): `equipment_symbols.py:6-30`. <br>• **كابينة أو لوحة خدمة** (إطار صغير فيه شرطة مايلة عند طرف كابل): `equipment_inventory.py:28-50` (أسطر الملف). من غير اسم بتبقى `cabinet_or_service_panel` و`type_confirmed=false`. <br>• محطة `S-NEW` و`S/123` بإطار مقفول وتلامس طرف: `terminal_frames.py:12-36`. <br>• PMT (مثلث مصمت + اسم + تلامس): `pmt_symbols.py:16-36`. <br>• الأسماء `S/PMT/RMU/PANEL/CAB`: `equipment_inventory.py:16`. |
| النهايات | `accessory_reader.py:65-91`: أي طرف كابل درجته 1 وقريب من اسم معدة يبقى «نهاية مرشحة». و`accessory_reader.py:92-108`: نهاية مستقلة لكل رمز معدة متصل. |
| الدخل والخرج | الدخل `page` و`sha` و`zones`. الخرج `[{id:'inventory-…', type: station|rmu|cabinet|service_panel|cabinet_or_service_panel|pole_mounted_transformer|equipment_unclassified, name, bbox, symbol_boxes, symbol_count, type_confirmed, action:'unknown', installed_quantity:null}]`. |
| الدقة | `H:tests/Feature/SourceEquipmentInventoryTest.php:11,26` (مطابقة الهندسة للمصدر، parity مش accuracy). **مفيش golden دقة للكبائن.** |
| MI PRO دلوقتي | `read_drawing.py:116-157` (`_detect_vector_symbols`) بيعتمد على **سُمك خط ثابت** (0.48 للكابينة و0.72 للمحطة). ده هش مع أي رسام تاني. والنهايات اللي مالقتش رمز بتطلع `unknown` (`read_drawing.py:342-361`). |
| صعوبة النقل | **نسخ كما هو** (`equipment_symbols` و`equipment_inventory` و`terminal_frames` و`pmt_symbols` و`route_contacts` و`accessory_reader`)، ونخلّي كاشف MI PRO **احتياطي بس** وما نشيلهوش (لا حذف ميزة). |
| ملفات MI PRO | `tools/drawing_reader/xc/*` و`read_drawing.py` (السطور 510-554: لو الطرف `unknown` يدوّر الأول في `equipment_inventory`). |
| قاعدة المالك | الطرف اللي جنبه مفيش رمز يفضل «غير معروف» ومالوش نهاية. ده **نفس سلوك H** (`accessory_reader.py:89-91` بيوقف لو لقى رمز، وبيعلّم «لم يثبت رمز المعدة»). |

### 2.4 ربط الفيدرات (مين طالع من فين ورايح لفين) (RN-038 / wo_network_nodes)
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه، بس بتأكيد بشري.** <br>• **مسار كابل محفوظ**: `xc_meta` بمفتاح `cable-route:{oid}:{sha}:{page}:{rid}` وقيمته `{id, route_ids[], from_equipment, to_equipment, voltage, size, cable_count, material_code, version, authority:'route_annotation_only'}` (`H:app/Services/SourceCableRoutes.php:33, 150-175`). <br>• **ربط المسار بالمقاطع**: `route-links:{…}` وقيمته `{version, allocations:[{observation_id, count}]}`، ومعاه تحقق bipartite إن العدد ما يتخطاش مزيج الكابلات (`SourceRouteLinks.php:18-38`). <br>• **طول الفيدر من الحصر**: `FeederRoutes.php:61-140` (المقطع المشترك بيتحسب لكل فيدر والحفرية مرة واحدة، واللي مالوش ربط مؤكد يبقى «غير محسوم»). <br>• **أجهزة ومنافذ** (B055-B057): جداول `horus_equipment_devices` و`horus_equipment_ports` و`horus_cable_connections` (`H:database/migrations/2026_11_21_160000_create_horus_equipment_port_tables.php:16-57`)، والخدمة في `EquipmentTopology.php:89-383`. <br>• **تدقيق الشبكة**: طرف من غير معدة، وشبكة متقسمة، وفيدر من غير محطة، واسم مكرر (`DrawingTopologyAudit.php:60,65,76,89,177`). <br>• **مساعدة آلية**: تتبّع المسار المتجه `SourceVectorGraph.php:110` (`trace`) و`xc/cable_routes.py:6-62` (`route_graph`: بيقسّم بس على التداخل الخطي، وعمره ما بيوصّل تقاطع). |
| العارض | زرار «ربط مقاطع»: الضغط على مقطع بيبعت `horus:feeder-segment-click`، وبعدها `PUT …/route-links/{page}/{route}` (`H:resources/js/legacy-workbench/route-workbench.js:50-58`، والراوت في `H:routes/api.php:597-598`). |
| الدقة | **مش متقاسة آلياً.** الـ golden بيسجّل الفيدر (343 قراءة) بس ما بيحسبهوش (`AsbuiltGolden.php:19-20`، والتقرير). |
| MI PRO دلوقتي | `network.py:509` (`network()`) بيدّي مسارات وأطراف from/to مقترحة، لكن **مفيش جدول يحفظ التأكيد** (`wo_network_nodes` مش موجود: `docs/owner_requests_register_2026-12-09.md:151`). |
| صعوبة النقل | **ترجمة** (PHP Laravel إلى PHP عادي + PDO). محتاج polyfill لـ `array_any/array_find/array_all`، لأن MI PRO على PHP 8.3 وHORUS بيستخدم دوال 8.4. |
| ملفات MI PRO | `database/migrations/040_wo_network_nodes.php` (جديد، فيه 3 جداول على نموذج horus_equipment_*، ومعاها `wo_cable_routes` و`wo_route_links` بدل xc_meta)، و`src/FeederLinks.php` (جديد، ترجمة FeederRoutes + SourceRouteLinks::allocationsFitMix)، و`src/NetworkAudit.php` (ترجمة DrawingTopologyAudit). **ملحوظة:** ده جدول جديد، فقبل ما نعمله لازم ندوّر على الموجود (قاعدة «لا تكرار»). |

### 2.5 الوصلات (SP)
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه.** `accessory_reader.py:47-53`: `(\d+)[-X]?SP(-?\d+)?` بيدّي `proposed_quantity` بس لو الوسم على بُعد ≤25 pt من كابل، وغير كده `requires_connectivity`. ووسوم الجدول/المفتاح مستبعدة. وتحديد مكان الوصلة على المسار في `H:app/Services/SourceJointRoutes.php`. والـ «SP 19-500» اللي جوه البرواز بتروح ميتاداتا (`asbuilt.py:186-188`). |
| الخرج | `{kind:'joint', bbox, raw_text, proposal{proposed_quantity, label_quantity, requires_connectivity, basis, warning}}`. |
| الدقة | مفيش golden دقة. فيه parity بس (`SourceAccessoryContextTest`). |
| MI PRO دلوقتي | `network.py:26` (`SPLICE`) و`sp_dots` (للمعلومة بس، `read_drawing.py:153-155`). |
| صعوبة النقل | **نسخ كما هو** (جوه `accessory_reader.py`). `SP-3` = 3 وصلات متغطية في الـ regex. |
| ملفات MI PRO | `tools/drawing_reader/xc/accessory_reader.py` و`src/DrawingCompare.php` (صف «وصلات»). |

### 2.6 المواسير والحفر الأفقي (P5X9 / HDD)
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **جزئياً.** `asbuilt.py:8` (`PIPE`) بيقرا `9X5P`، يعني الطول X العدد P، ويدّي `pipe_total` = الطول × العدد. والوسم المتقسّم بيطلع `pipe_fragment` للمراجعة (`asbuilt_segments.py:110-120`، و`accessory_reader.py:55-60`). وفيه «مواسير» من جدول الملخص (`accessory_reader.py:29-38`). |
| HDD | **مش بيتقري من الرسم.** هو «طريقة تنفيذ» `boring` بيحددها المستخدم في facts، وبيتحسب بطوله ومواسيره من غير توريد مواسير مرتين (`H:app/Services/SourceTakeoffAggregate.php:158-181, 402-405`، B072). |
| فجوة من مفتاح المالك | المفتاح بيكتب `P5X9` = 5 مواسير × 9 م، يعني **الترتيب معكوس والـ P في الأول**. HORUS ما بيقراش الصيغة دي. |
| MI PRO دلوقتي | **مفيش قراءة مواسير ولا HDD خالص** (grep على `pipe` و`HDD` مالقاش حاجة في read_drawing.py وnetwork.py). |
| صعوبة النقل | **نسخ** لـ `PIPE` و`pipe_fragment`، وبعدين **تكييف** (regex تاني `P(\d+)[Xx×](\d+(?:\.\d+)?)` وكلمة `HDD` قريبة من مقطع تبقى `construction='boring'` كاقتراح). |
| ملفات MI PRO | `tools/drawing_reader/xc/asbuilt.py` (نضيف PIPE2 وHDD) و`src/DrawingCompare.php`. |

### 2.7 الأسفلت وفئة الشارع (عرض الكشط لكل مقطع)
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه، على 4 طبقات:** <br>1) `milling_width`: نص أحمر `N M` (`asbuilt.py:148-153`). <br>2) `milling_zone`: نص أحمر `L x W`، وبعدين أسهم سودا، ومسار أحمر، ومقاطع AS اللي **مجموع أطوالها = L بالظبط** تتربط بالعرض. ولو فيه أكتر من توزيع يطابق، ما بيختارش (`asbuilt_segments.py:104-109, 141-172`). <br>3) العرض الكلي: `milling_model.py:4-20` (`derive`)، `extra` = العرض + عرض الحفرية، و`total` = العرض نفسه، ولو أقل من الحفرية يبقى `invalid`. وعرض الحفرية الافتراضي لـ AS = 0.20 × (العدد+1) (`engineering_rules.py:19-28`). <br>4) فئة الشارع (رئيسي/فرعي/مصان/ممشى): **بقرار المستخدم**، بس بيتجمّع في «دفعات» بضغطة واحدة حسب نفس الفيدر أو الاستمرار الهندسي (`H:app/Services/AsphaltRuns.php:8-17`). على 252042997 نزّلها من 33 ضغطة لـ 16. وكمان علامات كشط بيرسمها المستخدم (`SourceMillingMarks.php`). |
| الدقة | `H:tests/Unit/AsphaltRunsTest.php:16,35` (سلوك). مفيش golden دقة للعرض. |
| MI PRO دلوقتي | ملاحظة «فئة أ / مصان بعرض N» العامة بس (`read_drawing.py:41-73`، RN-059). **مفيش عرض لكل مقطع.** |
| صعوبة النقل | الطبقتين 1 و2 **نسخ** (في asbuilt_segments). الطبقة 3 **نسخ** (`milling_model.py` + `engineering_rules.py`). الطبقة 4 **ترجمة** (AsphaltRuns.php إلى PHP عادي). |
| ملفات MI PRO | `tools/drawing_reader/xc/milling_model.py` و`engineering_rules.py`، و`src/AsphaltRuns.php` (جديد)، و`templates/orders/tabs/quantities.php` (زرار «صنّف الدفعة»). ⚠️ قرار «كشط المصان 306010005 ولا 306010006» لسه مستني المالك (خريطة سير العمل §5). **ما نخمّنش.** |

### 2.8 مطابقة جدول الملخص مع العدّ
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه، وهو PHP صافي.** `H:app/Services/DrawingSummaryTableCheck.php:117-201` (`table()` استاتيك): بيقرا صفوف المقاس `500/300LT/185LT/70LT…` (ويستبعد مقاسات المفتاح اللي جنبها SQMM)، و«حفرية ترابي»، و«SP n-size». ولو فيه قيمتين متساويتين في القرب، القيمة تبقى `null` («غير مقروء») **ومن غير تخمين**. و`check()` في السطور 72-107 بيقارن: NG مع الحفرية الترابية، وكل مقاس مع (الطول × مزيج الكابلات المحفوظ لكل مقطع)، وSP مع عدد الوصلات، والكل **برا البرواز** بس. والمقاس اللي مقاطعه مش كلها ليها مزيج بيطلع «تغطية» مش «فرق». و`acknowledge()` في السطور 50-69: المراجع يقر بالفرق بسبب وبصمة، ولو الفرق اتغير يتفتح تاني. |
| البرواز | `drawing_frame_anchor_cluster` (`H:docs/KNOWN_DEVIATIONS.md:18`): كلمات البرواز (PAGE-n، ورقم أمر العمل، وSQMM، و300LT…) بتبقى منطقة مستبعدة. على 262089911 شالت 16 مسار من البرواز و«SP» بتاع الجدول. |
| الدقة | `H:tests/Unit/DrawingFrameMaskTest.php:32,47,57,76` و`H:tests/Feature/TableCheckReviewTest.php:22`. |
| MI PRO دلوقتي | `read_drawing.py:274` (`parse_length_table`، جدول «تمديد/حفرية» بالأعمدة)، و`DrawingCompare.php:232` (`tableRows`) بيقارن مع **المقايسة** مش مع **عدّ الرسم**. **مفيش صف SP، ومفيش قناع برواز** (فيه بس حيلة «خط أزرق 300 من غير وسم» في `read_drawing.py:571-572`). |
| صعوبة النقل | **ترجمة سهلة**: الدالة استاتيك وبتشتغل على `words=[x0,y0,x1,y1,text]` و`frames`. القارئ يطلّع الكلمات ومناطق البرواز في JSON، وPHP يحسب. محتاجة polyfill لـ 8.4 بس. |
| ملفات MI PRO | `src/DrawingSummaryCheck.php` (جديد)، و`xc/drawing_layout.py` (ننسخه علشان يطلّع `excluded_regions`)، و`src/DrawingCompare.php` (قسم «جدول المخطط مقابل العدّ»). |

### 2.9 العارض التفاعلي
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه.** القلب في `H:resources/js/legacy-workbench/drawing-scene.js:3-45`: SVG فيه `<image>` للصفحة (`…/source-vector/{page}` بصيغة SVG، والاحتياطي `…/page/{page}` بصيغة PNG، في `drawing-scene.js:7-9`)، وفوقه `polyline` لكل مسار متجه **بإحداثيات الصفحة نفسها**، ومربع لكل قراءة (segment/pipe/joint/termination/equipment). وفيه تكبير وسحب (`svg-navigation.js`، 12 سطر)، وتدوير 90°، وتحديد منطقة، وطبقات، ووضع «ربط»، و`highlightRoutes` للفيدر. |
| البيانات | `GET …/workbench/{page}` بيرجّع `{revision, routes[], paths[{id,color,points}], observations[], tasks[], counts}` (`H:app/Services/SourceRouteWorkbench.php:58-169`). |
| البرواز الجديد | `GET …/asbuilt-layout` (`H:routes/api.php:507`، و`DocumentInfoController.php:55-60`، و`scripts/render/commands/asbuilt_pdf.py:96-105`) بيرجّع `{frame{width,height,drawing_area,legend_box}, fields, pages[{clip, rotation, old_frame[]}]}`. و`asbuilt-frame.png` (`api.php:508`) هو البرواز الفاضي. والواجهة بتقص الصورة على `clip` وتغطي `old_frame` (`wb-guided.js:71-113`). ⚠️ البرواز ملف **خاص** بالمالك (`config('horus.asbuilt_frame')`)، **ومش موجود في MI PRO**. |
| DXF | `GET …/asbuilt.dxf` (`api.php:509`، و`SourceAsbuiltDxf.php`): المسارات بطبقة لكل جهد، والمعدات. |
| MI PRO دلوقتي | `templates/orders/tabs/quantities.php:308-385`: دواير على شبكة 1000×620 من نقط متطبّعة 0..1، **من غير صورة الرسم، ومن غير خطوط، ومن غير تكبير**. |
| صعوبة النقل | **تكييف**: `drawing-scene.js` من غير المراجعة والحفظ ومن غير React. وأمر render للصفحة في Python (سطرين `get_pixmap`). والقارئ لازم يطلّع `paths` (من `drawing_colors.edges`) بإحداثيات الصفحة. |
| ملفات MI PRO | `public/assets/js/drawing-scene.js` و`public/assets/js/svg-navigation.js` (جداد)، وراوت `GET /orders/{id}/drawing/page/{n}.png` في `public/index.php` (جنب السطر 1848)، و`tools/drawing_reader/horus_extract.py --render`، والسطور 308-385 في `quantities.php` تتستبدل (والدواير تفضل احتياطي لو مفيش PNG). |

### 2.10 المراجعة ونقل التأكيدات بين نسخ الرسم
| البند | التفاصيل |
|---|---|
| موجود في HORUS؟ | **أيوه، ومحكوم كويس:** <br>• **الرسم الأساس**: `DrawingBasis.php:23-71`. المحفوظ، أو الوحيد، أو اللي عليه مسارات. ولو فيه أكتر من رسم من غير اختيار، الاقتراح بالترتيب: اللي فيه جدول، وبعدين اللي عليه اسم الاستشاري، وبعدين الأكتر قراءات، وبعدين الأحدث. **والاختيار للمستخدم.** <br>• **النسخ**: `DrawingVersions.php:9-18`. أرشفة (`asbuilt_superseded`) وحذف ناعم (`asbuilt_deleted`)، **ومفيش حذف فعلي**، والحذف مرفوض لو لسه فيه حاجة مستنية من النسخة القديمة. <br>• **الفرق بين نسختين**: `DrawingRevisions.php:53,80,286`. مضاف ومحذوف ومتغير ومتحرك (نفس المكان ≤2.5 pt، والحركة ≤120 pt)، وبتسجيل اختياري (`drawing_registrations.json`)، والقرارات المربوطة بالنسخة القديمة (السطور 27-29) **بتتعلّم لإعادة المراجعة، ومش بتتنقل**. <br>• **نقل التأكيدات**: `DrawingReviewCarryOver.php:42-104`. نفس النوع والوسم والطول وأقرب مكان بعد التطبيع (`NEAR=0.02`) يبقى **اقتراح** بالقيم القديمة (`cable_count, voltage, surface, milling_extra, tile_type, curb_crossings`)، والتأكيد صف صف (السطر 106) من خلال المراجعة العادية المسجّلة. وطابور المراجعة بيبدأ بالفروق الحقيقية. <br>• **نقل الفيدرات**: `FeederCarryOver.php`، واللي ما يتطابقش يبقى سؤال ومش تعيين. |
| الدقة | `H:tests/Feature/DrawingReviewCarryOverTest.php` (2) و`DrawingRevisionsTest.php` (4) و`FeederCarryOverTest.php`. |
| MI PRO دلوقتي | النتايج بتتحفظ بالوقت ومن غير ما تتكتب فوق بعض (`src/DrawingReader.php:5-9`)، **بس مفيش مقارنة نسخ ولا نقل تأكيدات**. |
| صعوبة النقل | **ترجمة** (PHP). أساسها `source_id` وموجود (2.1). |
| ملفات MI PRO | `src/DrawingRevisions.php` (جديد، `diff()` و`match()`)، و`src/DrawingReviewCarryOver.php` (جديد)، وجدول تأكيدات القراءة (مع migration 040 أو اللي بعدها). |

---

## 3. ملخص الصعوبة
| # | القدرة | في HORUS | النقل | الحجم التقريبي |
|---|---|---|---|---|
| 1 | المقاطع حسب السطح | ✅ golden 99.7% | نسخ وتكييف regex | ساعات |
| 2 | الألوان ← المقاس | ✅ (لوحة ثابتة) | تكييف ودمج مع legend() | نص يوم |
| 3 | رموز المعدات والنهايات | ✅ (parity بس) | نسخ | ساعات (مع حزمة 1) |
| 4 | ربط الفيدرات | ✅ بتأكيد بشري | ترجمة وجداول | 2-3 أيام |
| 5 | الوصلات | ✅ | نسخ | مع حزمة 1 |
| 6 | المواسير وHDD | ⚠️ جزئي (مش P5X9 ولا HDD) | نسخ وتكييف | نص يوم |
| 7 | الأسفلت والكشط | ✅ 4 طبقات | نسخ وترجمة | يوم |
| 8 | جدول الملخص | ✅ PHP | ترجمة سهلة | نص يوم |
| 9 | العارض | ✅ | تكييف JS وrender | يوم |
| 10 | المراجعة والنقل | ✅ | ترجمة | 2 يوم |

## 4. ترتيب النقل المقترح (قطع صغيرة، كل قطعة تتنشر لوحدها)
| الخطوة | المحتوى | يتنشر لوحده لأن | الاختبار |
|---|---|---|---|
| **P1 (ساعات)** | ننسخ `H:scripts/render/xc/` (الـ 15 ملف في §1) إلى `M:tools/drawing_reader/xc/`، ومعاها `cable_palette.json` و`drawing_symbol_rules.json`، و`horus_extract.py` (غلاف `asbuilt_extract`). و`DrawingReader.php` يشغّله تاني ويحفظ `<time>.horus.json`. و`DrawingCompare.php` يعرض عدد المقاطع والمواسير والوصلات والكبائن جنب القارئ الحالي. **عرض بس، ومن غير أي كتابة في المقايسة** (نفس سياسة compare mode). | مفيش ولا جدول ولا بيانات حية | تشغيل على رسم أمر 172 ومقارنة العدّ. وتشغيل blind على `GOLD:test-fixtures/asbuilt-golden/manifest.json` بـ venv MI PRO، والمفروض يطلع نفس 99.7% و83.2% (وده يثبت parity نسخة pymupdf). |
| P2 | regex: الترتيب العكسي `AS25`، و`P5X9`، و`HDD`، وقاعدة `AS3+1` من مفتاح المالك | تعديل في القارئ بس | اختبارات وحدة بوسوم المفتاح |
| P3 | `src/DrawingSummaryCheck.php` (ترجمة `table()` و`check()`) وقسم في DrawingCompare | قراءة بس | نقل حالات `DrawingFrameMaskTest` كـ fixtures |
| P4 | العارض: render PNG، و`drawing-scene.js`، والمسارات بإحداثيات الصفحة في `quantities.php` | واجهة بس | لقطة على أمر 172 |
| P5 | الكبائن والنهايات تدخل حساب RN-038: الطرف `unknown` يدوّر في `equipment_inventory` الأول | بيغيّر **عدّ** القارئ مش المقايسة | مقارنة 62 = 30 كابينة + 2 مفتوح (`docs/reviewer/RN-047_READER_VS_PROTOTYPE.md`) |
| P6 | migration 040: `wo_network_nodes` والمنافذ والتوصيلات والمسارات والروابط، و`FeederLinks.php`، ووضع «ربط مقاطع» في العارض | جداول جديدة من غير لمس الموجود | ترجمة `FeederRoutesTest` و`EquipmentTopologyTest` |
| P7 | الأسفلت: `milling_model` و`AsphaltRuns` وتصنيف الدفعة | محسوم: 306010005 لكشط المصان في 2026 (ADR-058)، و306010006 ما يتولّدش (كشط مقاول الأمانة، والاستشاري صفر) | `AsphaltRunsTest` |
| P8 | نسخ الرسم: `DrawingRevisions` و`DrawingReviewCarryOver` | محتاج P6 علشان التأكيدات | `DrawingReviewCarryOverTest` |

## 5. محاذير وقرارات مستنية
| # | النقطة | التوصية |
|---|---|---|
| 1 | مفتاح المالك (`AS25`، `P5X9`) مختلف في الترتيب عن الرسومات اللي اتقاست (`12.5AS`، `9X5P`) | نقبل الصيغتين، وما نغيّرش الموجود |
| 2 | `AS3+1`: HORUS بيوقفها للمراجعة، والمفتاح بيقول 3 م + 1 م سماح | نطبّق المفتاح، لأنه مرجع رسمي من المالك، ونسجّل المصدر |
| 3 | برواز SEC الجديد (`horus.asbuilt_frame`) ملف خاص مش موجود في MI PRO | العارض يشتغل من غيره. ولو عايزين البرواز، نطلب الملف من المالك |
| 4 | جدول جديد (`wo_network_nodes`) | مسموح، لأنه إضافة ومش حذف. ودوّرنا في المطلوب R06 ومش موجود |
| 5 | HORUS عمره ما بيعتمد كمية من الرسم (`authority:'proposal_only'`) | MI PRO يفضل على نفس المبدأ: compare mode، والإضافة «كمقترح» بس |
