# مهام Antigravity: المسار B (مستقل عن Ultra، ومن غير تعارض)
> **اقرا الأول:** `D:\mi-pro\CLAUDE.md` و`D:\mi-pro\REVIEWER_INBOX.md` (RN-019 → RN-036) و`docs\reviewer\REFERENCES_CENSUS.md`.
> **المكان:** worktree `D:\mi-pro-b` على فرع `track-b` (`git -C D:\mi-pro worktree add D:\mi-pro-b -b track-b wip-phase1-010-olap-headers`)، وقاعدة الاختبار `mipro_test_b` (restore من `mipro_test`).
> **ممنوع:** `D:\mi-pro` (شغل Ultra)، و`mi_pro`، وlive، وأي ملف في `src\` موجود على الفرع الأساسي، وpush، وreset --hard، وclean، والحذف، وتعديل أي مرجع. **المراجع كلها قراءة بس، والنسخ بيبقى Copy-Item فعلي، ومن غير hardlinks.**
> **الـ commits:** `[antigravity] …` على `track-b` بس. وبعد كل مهمة: سطر في `docs\reviewer\TRACK_B_LOG.md` (الـ sha + الناتج + اللي Ultra يدمجه).

## B1: بيانات مرجعية جاهزة (ساعة)
1. `data\wo_type_codes.csv` من `C:\Users\ibrha\OneDrive\Alsahly\GROKBOT_REPORTS\HORUS_CONTRACTOR_TYPE_CODES_20261006.csv`: الرمز، والوصف، و`needs_excavation` (من الوصف «بدون/بحفرية» + `WOTypes`)، والحقبة.
2. `data\contracts_periods.csv`: العقد، وأول/آخر تسليم، و`price_list` (4400014765 و4400008652 ← PriceList212، و4400023690 ← 2026، والقديم ← out_of_scope) حسب RN-033/034/035.
3. `data\checklist_155.json` من القالب الأصلي `C:\Users\ibrha\OneDrive\Alsahly\_ALSAHLY_PLATFORM\data\certificate_template\pre155_checklist.pdf`: الـ 33 بند بمجموعاتهم وأكواد SEC. ولكل بند `applies_when` (نوع الأمر / بنود / مستند) حسب RN-025/RN-028.
4. تقرير `docs\reviewer\pricelist_21_vs_212.md`: مقارنة `PriceList21.csv` و`PriceList212.csv` (Google Drive، أو الشيت جوه `contract-sources\2026_حساب كميات عقد 2026 النهائي.xlsx`).

## B2: فهرس الـ As-Built (88 كروكي) + أداة القراءة (ساعتين)
1. `scripts\import_asbuilt_pdf.php --dry-run <pdf>`: بيقرا جدول الكروكي (حفرية حسب السطح، وتمديد 70/185/300/500، ومواسير 4/6 بوصة، والمحطة، والموقع، والتاريخ) + تسميات المقاطع (`47.5AS`، `6.5NG`، `5.5CP`، `6X1P`…) بـ pdftotext. **ومن غير كتابة في أي قاعدة، الناتج JSON.**
2. شغّلها على `C:\Users\ibrha\OneDrive\Alsahly\AS-BUILT\*.pdf` ← `docs\reviewer\asbuilt_index.csv` (سطر لكل أمر) + `docs\reviewer\asbuilt\<WO>.json`.
3. اختبار: L.T-262088399 (حفر 115 أسفلت، كابل حوالي 118/123، كبينة C/40473/3) وL.T-262069331 (274.5 أسفلت…) مطابقين لـ RN-032.

## B3: مجموعة الاختبار وقياس الدقة (ساعة)
1. `docs\exam\held_out.csv` من `docs\exam\INTAKE_MANIFEST.csv` + `D:\Deskt\mq-cert-verify\tests\golden\*.json`: ثلث الأوامر المنتهية على الأقل، ومتوزعة على الأنواع.
2. `scripts\exam_accuracy.php`: لكل أمر، إجمالي النظام مقابل مبلغ الشهادة (% خطأ). **والبنود اللي بتخالف الدليل في الشهادة نفسها** (مثلاً تأريض 252031455، RN-019) تتعلّم «انحراف في الشهادة»، وما تتحسبش على النظام.

## B4: فهرس الواتساب (لما يخلص سكربت Ultra، أو بشكل مستقل لو اتأخر)
- من `D:\mi-pro\_workspace\inbox\whatsapp\sahly-teams\_chat.txt` (نسخة فعلية): `docs\reviewer\wa_orders_timeline.csv` (الأمر، والتاريخ، والحالة: بدون تيار/إطلاق تيار/حوكمة/عائق، والملف المرفق، والمرسل بالاسم بس). **من غير أرقام تليفونات أو بطاقات.**

## B5 (بعد B1–B3، لو فيه وقت): نموذج واجهة صفحة الأمر الجديدة (للعرض بس)
- على فرع `track-ui` (worktree `D:\mi-pro\_workspace\ui`، وسيرفر **8087** للعرض، **ومش 8085**): صفحة أمر بـ **4 تبويبات (الاستثناءات / المعاملة / المصادر / الحزمة)** + **زرار أساسي واحد** + الأدوات المتقدمة مطوية، حسب `docs\UI_UX_AUDIT.md` وRN-022/023/024 (جدول الأعداد، وجدول الاختلافات، والثقة لكل حقل). **وكل ده في `templates\` بس.**
- **الهدف:** المالك يشوف الشكل الجديد على 8087 ويوافق، قبل ما Ultra يدمجه.
