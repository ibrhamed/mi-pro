# Drawing Reader — Vendored Source Provenance (RN-042)

- **المصدر:** مستودع `ibrhamed/horus-maqawelona` (نسخة محلية قراءة فقط في `G:\ملفاتي\HORUS ACOS  MAQAWELONA`)
- **الـ Commit المثبّت:** `b638a6361d3945c980156dc11873fb6a4343c1fc` (`@b638a636`)
- **تاريخ النسخ (Vendoring):** `2026-12-07`
- **قاعدة الحوكمة (RN-042 §2 و§4):** **ممنوع التعديل على الملفات المنسوخة أدناه إلا بتحديث المصدر عبر commit مستقل بعنوان `[ultra] vendor drawing_reader @<sha>`.**

## الملفات المنسوخة وبصمة SHA-256

| الملف في `tools/drawing_reader/` | المسار الأصلي في `@b638a636` | SHA-256 |
|---|---|---|
| `engine/network.py` | `engine/network.py` | `4C8141735F703783BEC1684E5A8534371DB4CF1CC68ED2E0F9943228DA430F9E` |
| `engine/knowledge.py` | `engine/knowledge.py` | `3302FB75164C802135324D1E682F9DA0107DDEBA13F46448F1E534006215845D` |
| `data/drawing_key.json` | `data/drawing_key.json` | `7DEF10C426C023AC93842812A6C549BE07CCCC2A331B27CBA3BD9E12C1142164` |

- دوال تحليل ملصقات الطول (`LABEL`, `SUGGEST`, `SURFACE_OF`, `from_label`, `suggest_label`) في `read_drawing.py` منسوخة حرفياً من `app/asbuilt_rules.py` (الأسطر `1161`, `1218–1233`) عند نفس الـ commit `b638a6361d3945c980156dc11873fb6a4343c1fc` (`SHA256=69492B9797D3C15A02B62498BF2F0FCCC403EC5D891C5610842989EEEF76AF3D`).

## بيئة التشغيل
- Python المعتمد للتشغيل (قراءة وتشغيل فقط، بدون تثبيت حزم): `%USERPROFILE%\.venvs\maqawelona\Scripts\python.exe` (يحتوي على `pymupdf` و`numpy`).
- واجهة التشغيل: `read_drawing.py <pdf> [--pages all] [--wo <wo>] --out json`
- صيغة المخرج: `horus-asbuilt-review/1` (متوافق مع `src/HorusReviewImporter.php`).

---

# HORUS as-built reader (port step P1, 2026-12-09) — show only

- **المصدر:** HORUS المحلي `C:\laragon\www\horus` (قراءة بس). الحزمة `scripts/render/xc/` نسخة «متقلّمة» من غير قاعدة بيانات من `D:\HORUS ACOS\apps\xcutor\app` (المواصفة `docs/horus_asbuilt_port_spec_2026-12-09.md` §0-§1).
- **قاعدة التعديل:** الملفات دي **منسوخة من غير تعديل**؛ الفرق الوحيد 3 سطور تعليق في أول كل ملف `.py`/`.ps1` بتسمّي المصدر. ملفات JSON منسوخة بايت ببايت (JSON ما بيقبلش تعليق). أي تحديث = نسخ تاني من المصدر وتحديث الجدول ده.
- **البصمة:** SHA-256 لملف **المصدر** في HORUS (قبل سطور التعليق).

| الملف في `tools/drawing_reader/` | المصدر | SHA-256 (المصدر) |
|---|---|---|
| `xc/__init__.py` | `scripts\render\xc\__init__.py` | `6A219BC371701A5791554338E5AD36F1E90284C906F771B52CC5B4D67611AAAC` |
| `xc/asbuilt.py` | `scripts\render\xc\asbuilt.py` | `6F95EEA1F09CB1652CD2FECB5C8689D4B593E176995D4FC85D3F02393F88C662` |
| `xc/asbuilt_segments.py` | `scripts\render\xc\asbuilt_segments.py` | `53DB38C15DEC4EB76E19983F06472BBABC88480F878E78D364555D9DB4B9623E` |
| `xc/horus_marks.py` | `scripts\render\xc\horus_marks.py` | `D9199D5244CE917BE515EC1E25298681ABDFE25A15CB4F44E1D6B3A609589BBB` |
| `xc/drawing_layout.py` | `scripts\render\xc\drawing_layout.py` | `D58FE39A50C21C95C11CDA5992D569E8643E12D9B5F997B656E9C7298BE4F023` |
| `xc/confirmed_lengths.py` | `scripts\render\xc\confirmed_lengths.py` | `0BC0E94C01977F154EAB416B9A7FB581FD7F86C633976044BD4B8CF75555DFFE` |
| `xc/scan_reader.py` | `scripts\render\xc\scan_reader.py` | `284E7EFFF94D0A4B54341956A927A623665EF81E531272EB6F5CF4E7148A53F2` |
| `xc/drawing_colors.py` | `scripts\render\xc\drawing_colors.py` | `FE669090777485FDA217C704146A22269DF1E99BDD6655283AD6931325493D35` |
| `xc/black_conductors.py` | `scripts\render\xc\black_conductors.py` | `7D75CB94AF8F9AB214288718CC02AADEE0BB177B66A8A4E511DDAFED9DA5582A` |
| `xc/accessory_reader.py` | `scripts\render\xc\accessory_reader.py` | `B3B95051456ED4B1995382B6D266E111DC234ECC1E062A7E31C2E507D8CFA8FB` |
| `xc/equipment_symbols.py` | `scripts\render\xc\equipment_symbols.py` | `164E6DDC85E123E0CB9309E9398FA209FF7EF92D460D97E9C4F523E5BE08060F` |
| `xc/equipment_inventory.py` | `scripts\render\xc\equipment_inventory.py` | `7ADA72AA723EE975126F302015351F0B67A70F294DBE52CB2E07508D30CD6C5D` |
| `xc/terminal_frames.py` | `scripts\render\xc\terminal_frames.py` | `11C1166F48DE3DDE12D39ABBB42DF26921B668D8B5A896B2BA1CEF81ECF42C57` |
| `xc/pmt_symbols.py` | `scripts\render\xc\pmt_symbols.py` | `B8D770520ACA11FD0A95627C62ACE6FF36B47F9AE3E7AC14D87582FC0157D749` |
| `xc/route_contacts.py` | `scripts\render\xc\route_contacts.py` | `9D09FCC6D2FB5A5FD8A7B7FB101D5C64F1F42CA3CB11439550BB521EFB6503F8` |
| `xc/cable_routes.py` | `scripts\render\xc\cable_routes.py` | `F6EDBAA56CFDBBC2FDE2087A3782E94E686452500A2B41A59AA0139B9C610D85` |
| `windows_ocr.ps1` | `scripts\render\windows_ocr.ps1` | `638CA40B86DF2718D66081A8C45D372BB3F8D4ABBFC91A26EA559769A4737D8B` |
| `data/cable_palette.json` | `database\source-cable-palette.json` | `D8B48F87FF3A90DF1BD768C7C60BD9A4710212167545572877E3905C92B611DB` |
| `data/drawing_symbol_rules.json` | `database\source-drawing-symbol-rules.json` | `7A45948867472173186AE3EF8ABB08E768691B37DA6F5F46F417953D89D058EB` |

- الـ 16 ملف `xc/` = كل اللي `asbuilt.extract` بيستورده (المواصفة §1 بتقول «15 ملف» + `__init__.py`). `windows_ocr.ps1` في نفس المكان النسبي اللي `xc/__init__.py` بيدوّر فيه (`<xc>/../windows_ocr.ps1`)، وبيتستخدم بس لو Tesseract مش موجود.
- **مش منسوخ (عمداً):** ملفات المالك الخاصة (`verified_cable_counts.json`، `confirmed_lengths.json`، …): القراءة «عمياء» زي golden بتاع HORUS (`AsbuiltGolden.php` BLIND_DATA). من غيرها `confirmed_lengths.apply` ما بيعملش حاجة.
- **`horus_extract.py`** (مش نسخة حرفية): غلاف متكيّف من `scripts\render\commands\asbuilt_extract.py` (SHA-256 `88318F55E45D199594E67DB6960AFB341DB691A4D6559FCE2B2E0E69766C0281`): نفس `extraction` و`accessory_insert` و`reader`، وزيادة `equipment_inventory` (`xc.equipment_inventory.detect` لكل صفحة) و`cable_ends` (أطراف `xc.route_contacts.terminals` حسب رمز المعدة اللي بتلمسه). واجهة: `horus_extract.py <pdf> [--pages 1,2] [--out file]`، والصيغة `horus-xc-extract/1`.
- **`horus_golden.py`**: ترجمة Python لـ `score()`/`totals()` من `app\Console\Commands\AsbuiltGolden.php` (القياس بس، من غير `--capture`). التشغيل: `horus_golden.py D:\Deskt\HORUS_LARAVEL_DATA\test-fixtures\asbuilt-golden --out <report.json>`.
- **parity (2026-12-09، venv MI PRO: Python 3.12.10 + pymupdf 2.1 / MuPDF 1.28.6):** golden أعمى 8 رسومات / 691 قراءة: التطابق 690/691 (99.9%)، الطول 689/691 (99.7%)، السطح 689/691 (99.7%)، عدد الكابلات 575/691 (83.2%) — **نفس أرقام HORUS بالظبط** (`D:\Deskt\HORUS_LARAVEL_DATA\inventory\ASBUILT_GOLDEN_20261126.md`)، ولكل أمر كمان.
- **عرض بس:** `src/DrawingReader.php` بيشغّله في الخلفية بعد القراءة الحالية ويحفظ `<time>.horus.json` جنب النتيجة، و`DrawingCompare::readersSideBySide` بيعرض العدّ جنب القارئ الحالي في تبويب الكميات. **مفيش كتابة في المقايسة ولا قاعدة البيانات.**
- **P2 — `key_marks.py`** (MI PRO، مش من HORUS): رموز مفتاح المالك «مفاتيح ورموز المخطط» (2026-12-09) فوق قراءة `xc` من غير ما يغيّرها: الترتيب العكسي `AS25` / `AS 12` / `I6` (بشرط يكون الوسم على خط كابل: `count_proposal`، فـ`T1` اسم معدة بعيد ما يتقراش)، و`P5X9` = 5 مواسير × 9 م، و`HDD` = اقتراح `construction='boring'` لأقرب مقطع أو ماسورة (≤ 80 pt)، و`AS3+1` = الطول 3 + سماح وصلة 1. وصيغة الرسومات `3+1AS` / `1+3NG` تفضل للمراجعة (الطول null زي HORUS) ومعاها ملاحظة المفتاح، لأن الرسم نفسه ما بيحددش أنهي رقم الطول. الكل `authority: proposal_only`. الملخص في `owner_key`، والاختبار `test_key_marks.py`.
- **P3 — `frames`** في ناتج `horus_extract.py`: لكل صفحة مناطق البرواز (`drawing_frame_anchor_cluster` من `xc.drawing_layout.regions`) والكلمات اللي جواها بس. `src/DrawingSummaryCheck.php` ترجمة `app\Services\DrawingSummaryTableCheck.php` (`table()` بنفس المنطق، و`check()` على النتيجة المحفوظة): الحفرية الترابية (NG برا البرواز)، ووصلات SP (واحدة لكل مكان)، ومقاسات الكابل تغطية بس لأن MI PRO ما عندوش مزيج كابلات متأكد لكل مقطع.
- **القياس بعد P2:** `horus_golden.py` بيشغّل `run(raw, owner_key=False)`، يعني بيقيس قارئ HORUS المنسوخ لوحده من غير طبقة المفتاح. واتقاس كمان والطبقة شغالة (2026-12-09 20:58): 690/691 · 689/691 · 689/691 · 575/691، نفس الأرقام. وحماية الترتيب العكسي: الوسم لازم يكون على خط كابل، ومش على بُعد ≤ 15 pt من طرف كابل (اسم معدة زي «T2»)، ومش جوه البرواز (`key_order_in_frame`)، وبحروف كبيرة زي xc.
- **P4 — `render_page.py`**: صفحة واحدة PNG ومعاها خطوط الكابلات الملونة (`xc.drawing_colors.edges`) بنفس إحداثيات العرض (`page_document`). `DrawingReader::pageView` بيرسمها مرة واحدة جنب النتيجة، و`public/assets/js/drawing-scene.js` (مقتبس من `resources\js\legacy-workbench\drawing-scene.js` و`svg-navigation.js`، من غير مراجعة ولا حفظ ولا ربط) بيعرضها في تبويب الكميات.
- **P7 (2026-12-09):** `xc/milling_model.py` و`xc/engineering_rules.py` اتنسخوا زي ما هم من `C:\laragon\www\horus\scripts\render\xc\`، ومعاهم 3 سطور هيدر بس. SHA-256 للأصل: milling_model `A28954A367063B9F1D363AE7D6098F7BCE296E0725E43364F71DD43B21161C00`، وengineering_rules `C9D3CC9149716F4A435F816FC31C2739909B0D6A8EDD500AE21ED5C2D53002BA`. `horus_extract.py` بيطلّع `cable_paths` (حواف الكابل لكل صفحة) و`milling`: عرض الكشط لكل مقطع AS، من منطقة كشط مربوطة بالأسهم ومجموع الأطوال، بالقراءتين «إضافي» و«كامل» من غير ما يختار واحدة. `src/AsphaltRuns.php` ترجمة `runs()`. على 252042997: 38 مقطع أسفلت اتجمعوا في 4 دفعات (3، 13، 4، 3)، يعني 19 تصنيف بدل 38. وHORUS: 4 دفعات (3، 11، 4، 3) على 33 مقطع. الاختبار: `test_milling.py` وSuite P7.
- **P8 (2026-12-09، عرض بس):** `src/DrawingRevisions.php` ترجمة `diff()` و`diffText()` و`fitAnchors()` على نتايج القارئ الجديد المحفوظة لمستندين مختلفين (`DrawingReader::previousHorus`). على نسخ 262089911 التلاتة: 74459b←92d6a8 اتطابقوا (270 زي ما هي، و3 أطوال اتغيرت، و1 اتنقل، و1 اتشال)، و92d6a8←e8856f (267 زي ما هي، و7 أطوال اتغيرت). نقل المراجعات (`DrawingReviewCarryOver`) مستني P6.
