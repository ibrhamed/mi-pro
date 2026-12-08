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
