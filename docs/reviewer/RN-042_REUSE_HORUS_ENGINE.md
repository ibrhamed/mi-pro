# RN-042 — إعادة استخدام محرك قراءة المخطط من HORUS MAQAWELONA (بإذن المالك 03:44)
التاريخ: 2026-12-07 03:55 (+03:00) — المراجع (C)
إذن المالك: «المشاريع والأكواد اللي على الجهاز وعلى كل المصادر وعلى GitHub تقدر تستفاد منها وتستخدمها ... لو صح وتمام». **ده بيرفع منع «لا نسخ كود من المشاريع القديمة»، بشرط التحقق والاختبار.**

## 1) اللي لقيته (قراءة من `ibrhamed/horus-maqawelona` @ `b638a636`)
| الملف | بيعمل إيه | الفايدة لينا |
|---|---|---|
| `engine/network.py` (525 سطر، Python + pymupdf + numpy) | بيقرأ مخطط As-Built **متجه** (AutoCAD PDF): أسطورة ألوان الكابلات (500/300/185/70)، وعدد الكابلات المتوازية عند كل ملصق طول، والمسارات المتصلة، و**أطراف كل مسار** (S-xxxx محطة، SP، RMU، MP ميني بلير، أو «منتهٍ بلا معدة»)، وأطقم النهايات لكل محطة، والوصلات. وفيه مسار احتياطي للصفحات الممسوحة (OCR) | **ده بالظبط الناقص عندنا:** شبكة الأطراف (RN-038) + عدد الكابلات لكل مقطع (سبب MV=1 الافتراضي في 172). الدقة المقاسة 160/174 = 92% على أوامر مؤكدة، والملصق المشكوك فيه بيتعلّم `doubt` |
| `app/calc_asbuilt.py::segments()` | PDF ← صف لكل ملصق طول: الطول، والسطح، والكابلات، والجهد، والشك، والدليل. وأي حاجة مش مقروءة بتروح `needs` **من غير تخمين** | نفس فلسفتنا (A/B/C) |
| `app/asbuilt_rules.py::from_label` و`suggest_label` | قراءة «42.5AS» واقتراح تصحيح لخطأ OCR كسؤال ✓/✗ | بديل للـ regex الضعيف في `OcrService.php:225` (سبب ضوضاء الأسفلت والبلاط في 172) |
| `data/drawing_key.json`، و`material_item_map.json`، و`material_links.json` (قاعدة 80%)، و`equipment_rules.json`، و`item_rules_2021.json` | بيانات ربط معتمدة ليها ADR ومصدر | مراجعة مقابل `MATERIAL_TO_BOQ_MAP` بتاعنا (F-2 في تشخيص 172) |
| `tests/golden/*.json` (23 أمر) + `MANIFEST.json` (فصل held-out 30%) + `BASELINE.json` | مجموعة اختبار ذهبية بأوامر حقيقية | توسيع الامتحان (B3) |

## 2) القرار: «قارئ مخطط جانبي» (sidecar)، مش إعادة كتابة بـ PHP
- **المكان:** `D:\mi-pro\tools\drawing_reader\` فيه نسخة مثبّتة (vendored) من `engine/network.py` + الأجزاء اللازمة من `knowledge.read("drawing_key")` و`from_label` + `data/drawing_key.json`، مع ملف `SOURCE.md` (المستودع، والـ commit `b638a636`، والـ SHA-256 لكل ملف، و«ممنوع التعديل إلا بتحديث المصدر»).
- **الواجهة:** `read_drawing.py <pdf> --pages all --out json`، والمخرج بنفس شكل `horus-asbuilt-review/1` (entities kind=segment، وpayload: length، وsurface، وcables، وvoltage، وfrom، وto، وdoubt، وevidence). يعني `import_horus_review.php` (RN-031) هو نفسه المستورد، **ما فيش كود استيراد تاني**.
- **التشغيل:** Python من venv موجود على الجهاز (`%USERPROFILE%\.venvs\maqawelona\Scripts\python.exe`، فيه pymupdf وnumpy) **قراءة وتشغيل بس**. ولو مش موجود: venv خاص `D:\mi-pro\tools\drawing_reader\.venv`. المسار في `.env` (`MIPRO_PYTHON`).
- **PHP:** `DrawingReaderService` يستدعي القارئ بـ `proc_open` مع مهلة 60 ث. لو فشل يرجع للـ OCR الحالي مع V «تعذر قراءة الشبكة — B». **ممنوع** أي إعادة تنفيذ لمنطق الشبكة جوه PHP.
- **أنواع الأطراف** (`from_kind`/`to_kind` في 015): من الملصق S-…=substation، وRMU=rmu، وMP=cabinet، وSP=joint، و«منتهٍ بلا معدة» = `unknown`. **طرف مشترك غير موصّل** = طرف LV بلا معدة وبيوصل صندوق/مشترك في الكروكي، أو `unknown` على كابل LV نهايته مش محطة ولا كبينة، ويعامل كغير موصّل (RN-038) مع B لو `doubt`.
- **حدود HORUS** (لازم تتعرف): المقاس مش مكتوب لكل مسار، بيتاخد من مواد الأمر (`order_defaults`). والصفحات الممسوحة بتطلع عدد بس، من غير مسارات ولا أطراف. يعني As-Built المتجه = A، والممسوح = B.

## 3) القبول (قبل أي دمج)
1. 172: القارئ على المستند 66 لازم يطلع ≈ 7,954 م ومجموع البنود زي جدول G في التشخيص (±1%)، وكابلات 70 = 11 طرف مشترك غير موصّل ← 11 نهاية.
2. امتحان على أوامر الـ golden اللي عندنا ليها As-Built في `OneDrive\Alsahly\AS-BUILT` (held-out بس): دقة عدد الكابلات ≥ 90%، وصفر صف بلا دليل.
3. `tests/run_tests.ps1` يضيف اختبار القارئ (يتخطى بـ SKIP واضح لو Python مش متاح، ما يفشلش بصمت).

## 4) حوكمة
- **قراءة بس** من مجلد HORUS وGitHub. ممنوع أي تعديل أو push على `horus-maqawelona`، وممنوع لمس 8040 أو قاعدة PostgreSQL بتاعته (CLAUDE.md بتاعه بيمنع ده).
- النسخ لـ MI PRO = vendored بمرجع commit. تحديثه = commit مستقل بعنوان `[ultra] vendor drawing_reader @<sha>`.
- البيانات (`data/*.json`) تتستخدم **مقارنة** مع جداولنا (تقرير فروق)، ومش استبدال تلقائي.

## 5) الترتيب لـ Ultra (الجلسة الجديدة بعد التسليم)
015 (مع from_kind/to_kind) ← **drawing_reader + DrawingReaderService** ← import_horus_review (نفس المستورد للمصدرين) ← F-2..F-9 + V-42 ← golden 172 ← امتحان held-out.

## 6) تعديل التوزيع (03:50، قرار المالك «Antigravity سريع، يلا ننجز»)
- **Antigravity** يبني `tools/drawing_reader/` (Python بس) في worktree منفصل `D:\mi-pro\_workspace\reader`، فرع `track-reader`، ومعاه اختباراته: 172 (المستند 66) + أوامر AS-BUILT held-out. ممنوع لمس `src/` و`templates/` والـ migrations والقواعد.
- **Ultra** يبني `DrawingReaderService.php` + 015 + الاستيراد، ويدمج `track-reader` بعد مراجعتي.
- عقد الواجهة بين الاتنين = مخرج JSON بشكل `horus-asbuilt-review/1` (القسم 2). أي تغيير فيه لازم يتكتب في TRACK_B_LOG.
