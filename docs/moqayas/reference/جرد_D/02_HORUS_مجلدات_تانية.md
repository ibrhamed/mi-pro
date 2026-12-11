# جرد D: — مجلدات HORUS التانية (قراءة بس)

> تاريخ الجرد: 2026-12-12. **قراءة بس**: ما اتعدّل ولا اتنقل ولا اتحذف أي ملف، ولا commit، ولا كتابة في `D:\mi-pro`. ما اتفتحش أي ملف أسرار.
> المصدر: فحص مباشر للمجلدات + `D:\mi-pro\docs\` (`FEATURE_INVENTORY.md`، `REFERENCE_MAP.md`، `horus_transfer_inventory_2026-12-10.md`). مقارنة HORUS ACOS سريعة بس (جلسة تانية بتجرده).

## ملخص (10 سطور)

1. **`D:\HORUS-COPILOT-DEV` و`D:\HORUS-COPILOT-DEV-DATA` مش مجلدات حقيقية: الاتنين junctions** لمجلدين جوه `D:\نسخ تطوير البوت\02_HORUS_COPILOT\` (`02_Development\Workspace` و`03_Data\LocalData`). التنضيف بالنقل للأرشيف لازم يراعي ده: لو اتشال الـ junction المحتوى الحقيقي يفضل مكانه.
2. `HORUS-COPILOT-DEV` = نسخة شغل (clone) من مستودع `HORUS-Operations-Center`: بوت تيليجرام Python (`sec_bot.py`) + منصة ويب Node/React (`platform/HORUS_ACOS_WEB`) + منصة Electron/Local Sync. 644MB، 10114 ملف، git، آخر commit `be097be` يوم 2026-11-20 على فرع `fix/5190-screen-errors-20261120`.
3. نفس المستودع موجود في `D:\نسخ تطوير البوت\HORUS-Operations-Center` على `main` (`f975cfb`، 2026-11-16) وهو **أحدث** من `main` بتاع DEV (`3a3138d`، 2026-11-11، وده سلف له). DEV عنده commit واحد مش في الأصل (`be097be`: إصلاح صفحة معايير بترجع 500، 3 ملفات).
4. نسخة من نفس الكود محفوظة كمان في `D:\HORUS ACOS\مقاولينا\source-archive\originals\horus-operations-center` (1663 ملف). `sec_bot.py` فيها مطابق للـ hash مع DEV، و`main.py` مطابق للأصل، يعني الكود متكرر في 3 أماكن.
5. `HORUS-COPILOT-DEV-DATA` = 3 مجلدات فاضية (`data` و`fixtures` و`home`)، صفر ملفات.
6. `D:\HORS-Final` = مجلد فاضي (قراءة بس)، آخر تعديل 2026-12-09. صفر ملفات.
7. `D:\HORUS_v10.3.1_STATUS_COLUMN_L` = 15 سكربت scratch صغير (openpyxl) من 2026-09-14 لتظبيط شيت إكسل «هيكلة قسم العمليات». **مش إصدار من البوت** رغم الاسم، ومفيش نسخة منه في DEV. `outputs\` فاضي.
8. **mi-pro (PHP) ما فيهوش** البوت ولا منصة الويب ولا Electron ولا Local Sync. اللي موجود من HORUS هو بس الأفكار اللي اتحصدت في `horus_transfer_inventory_2026-12-10.md` (من Laravel `horus.test`، مش من COPILOT-DEV).
9. اللي في DEV بيتصنّف مرجع للقراءة بس: كود مكتمل لنظام تاني (Python/Node) ما ينفعش ينتقل جوه mi-pro (PHP)، لكن فيه وثائق قواعد ومنطق ممكن يتحصد (`HORUS_FUNCTION_MAP.txt`، `MASTER_BACKLOG.md`، `PRODUCT_REVERSE_ENGINEERING/`).
10. توصية مختصرة: DEV يفضل مرجع (بعد التأكد إن `be097be` مرفوع على GitHub أو متنسخ)، DEV-DATA وHORS-Final يتأرشفوا (فاضيين)، STATUS_COLUMN_L يتأرشف.

## الجدول

| المجلد | الحجم | الوصف | آخر تعديل | موجود في mi-pro؟ | التصنيف | التوصية | الدليل |
|---|---|---|---|---|---|---|---|
| `D:\HORUS-COPILOT-DEV` (junction ← `D:\نسخ تطوير البوت\02_HORUS_COPILOT\02_Development\Workspace`) | 644MB، 10114 ملف (منها `node_modules` للويب، و`platform` لوحده 167MB و2262 ملف) | كود: بوت تيليجرام Python (`sec_bot.py`، `workflow_engine.py`، `main.py`) + `platform/HORUS_ACOS_WEB` (Vite/React + server) + `platform/_ALSAHLY_PLATFORM` (Electron وlocal_sync) + `PRODUCT_REVERSE_ENGINEERING`. Python 1137 ملف، JS 4625 (أغلبها node_modules)، md 621 | الملفات 2026-11-11، آخر commit 2026-11-20 (`be097be`)؛ المجلد نفسه 2026-11-15 | **لأ.** اللغة مختلفة (mi-pro = PHP)، ومفيش تذكرة للبوت ولا الويب ولا local_sync في `docs/` بتاعته. فكرتين بس مشتركتين على مستوى الميزات (حزم الاستشاري، تتبع الأوامر) ومتحصدين من مصدر تاني | **مرجع للقراءة بس** (أساسه صح، مش مكتمل: `PROJECT_STATUS.md` فيه 27 مهمة: 10 DONE و8 PENDING و2 BLOCKED و6 NEEDS_REVIEW، والتشغيل متوقف بطلب المالك) | **يفضل مرجع.** قبل أي أرشفة: تأكد إن commit `be097be` اتنسخ أو اتدفع (مش موجود في `HORUS-Operations-Center` المحلي) | `platform/README.md`، `PROJECT_STATUS.md`، `git log`، مقارنة hash `sec_bot.py` |
| `D:\HORUS-COPILOT-DEV-DATA` (junction ← `D:\نسخ تطوير البوت\02_HORUS_COPILOT\03_Data\LocalData`) | 0 | 3 مجلدات فاضية: `data` و`fixtures` و`home` | 2026-11-15 (المجلدات 2026-11-23) | لأ (مفيش فيه حاجة) | **متكرر/فاضي** | **يتأرشف** (أو يتشال الـ junction بس بعد موافقة المالك؛ الهدف فاضي كمان) | عدّ الملفات = 0 على الـ junction وعلى الهدف |
| `D:\HORS-Final` | 0 | مجلد فاضي، عليه خاصية ReadOnly. الاسم «HORS» مش «HORUS» (غالبًا خطأ إملائي) | 2026-12-09 | لأ | **قديم/فاضي** | **يتأرشف** (أو يتحذف بموافقة المالك، ما فيهوش بيانات) | `Get-ChildItem` رجّع صفر |
| `D:\HORUS_v10.3.1_STATUS_COLUMN_L` | أقل من 1MB، 15 ملف (13 `.py` و`.ps1` و`.mjs`) | سكربتات scratch في `tmp_spread\` (`apply_rules.py`، `build_clean.py`، `dynamic_final.py`، `repair_row_fill.ps1`…) لتلوين وقواعد شيت «ملف هيكلة قسم العمليات والطوارء.xlsx» (`D:\السهلي\`). المدخل والمخرج مش موجودين (`outputs\` فاضي) | 2026-09-14 | لأ | **قديم/غلط** (اسمه بيوحي بإصدار بوت v10.3.1 لكنه سكربتات إكسل لمرة واحدة) | **يتأرشف.** لو المالك لسه محتاج منطق قواعد الـ PO يتقرا من `apply_rules.py` الأول | محتوى `apply_rules.py`، وصفر تطابق hash مع أي ملف في DEV، والإصدار الحقيقي v10.3.1 هو `V10_3_1_STATUS_COLUMN_L_AR.md` جوه DEV |

## العلاقة بين المجلدات

- `DEV` ⟷ `D:\نسخ تطوير البوت\HORUS-Operations-Center`: **نفس المستودع** (`origin` بتاع DEV بيشاور على الأخير). `main` بتاع DEV (`3a3138d`) سلف لـ `main` بتاع الأصل (`f975cfb`، 748 commit، مقابل 745 على `main` عند DEV). عشان كده الأصل أحدث في `main`، وDEV أحدث بـ commit واحد على فرع `fix/5190…`.
- عيّنة hash (DEV / الأصل / نسخة ACOS): `sec_bot.py` ‏C6DA/2B06/C6DA، `main.py` ‏A79F/ACC4/ACC4، `build_multicontract_catalog.py` ‏92E0/43E5/43E5، `workflow_engine.py` و`HORUS_FUNCTION_MAP.txt` متطابقين في التلاتة. يعني نسخة ACOS بين DEV والأصل في التاريخ، ومفيش واحدة منهم نسخة طبق الأصل من التانية.
- `DEV-DATA` تابع لـ DEV (نفس شجرة `02_HORUS_COPILOT`) لكنه فاضي. `HORS-Final` و`STATUS_COLUMN_L` ما لهمش علاقة بـ DEV من ناحية الملفات.
- `D:\HORUS ACOS` (جلسة تانية): فيه copy من الكود ده في `مقاولينا\source-archive\originals`، وفيه كمان مسارات `recovery\…\platform\HORUS_ACOS_WEB` (نسخ قبل/بعد). ما فتحتش الباقي.

## اللي ما اتأكدش منه

- **`be097be` مش في الأصل المحلي.** ما أعرفش لو اتدفع لـ GitHub (`ibrhamed/HORUS-Operations-Center`)، ولا أعرف لو الفرق ده اتعمله merge في مكان تاني. محتاج `git ls-remote` أو سؤال المالك قبل أرشفة DEV.
- ما قارنتش كل 10114 ملف بالـ hash، عيّنة 7 ملفات رئيسية بس. ما قارنتش `platform/HORUS_ACOS_WEB` ببتاع HORUS ACOS ولا بأي مكان تاني.
- حالة `D:\نسخ تطوير البوت` نفسه (فيه `01_HORUS_ACOS` و`DOWNLOADS_AUDIT_…` وغيرهم) خارج نطاق المهمة، لكن لازم يتجرد قبل أرشفة أي junction ناحيته.
- ما فتحتش `.env` ولا أي ملف أسرار. `SECRETS_REMOVED.md` بيقول إن المستودع اتنضف من الأسرار يوم 2026-10-07، لكن مفحوصتش بنفسي. `ls-files` ما طلّعش `.env` أو `.key` أو `.pem` متتبعة.
- هل mi-pro محتاج حاجة من منطق البوت (workflow_engine وcatalog scripts)؟ قرار تقني للمالك، مش قرار جرد.
- عدد المهام وحالتها (27 مهمة) مأخوذ من نص `PROJECT_STATUS.md` ومش متراجع عليه.
