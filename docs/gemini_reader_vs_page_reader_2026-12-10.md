# توحيد قارئ الصفحات: `wip-gemini-reader` مقابل `wip-page-reader` (ultra، جلسة gemini، 2026-12-10)

ملف قراءة وتحليل بس، للمنفّذ عشان يوحّد القارئين قبل ما يدمج أي حاجة (CLAUDE.md: لا تكرار).

- `wip-gemini-reader` = `7b16efa` (متجمّد). الهندسية 42/42، والقبول 17/17، وSuite BS، والمراجعة موافق بعد جولتين.
- `wip-page-reader` = `e013bfd` (migration 068، والدفعة 16).

## 1. التعارض المباشر: نفس اسم الجدول بتصميمين مختلفين
| | `068` (page-reader) | `071` (gemini) |
|---|---|---|
| `wo_document_pages` | صف واحد لكل صفحة: `UNIQUE (document_id, page_no)`، والقديم بيتنقل لـ `wo_document_pages_archive` | append-only: `is_current` + `superseded_at`، ومن غير UNIQUE |
| مصدر الصفوف | القراءة المحلية (`processDocument`) لكل صفحة، وبتتملى من النص المحفوظ | قراءة الذكاء الاصطناعي بس |
| FK | `document_id` و`work_order_id` CASCADE | `document_id` CASCADE |

**الاتنين ما ينفعش يتطبقوا مع بعض.** التوصية: **068 يفضل هو الأساس** لأنه بيغطي كل صفحة من القراءة المحلية. قراءة Gemini تتحط جوه نفس الصف (`reading_json` فيه مكان لـ «AI reading, cross-check» أصلاً)، والقديم يتأرشف في `wo_document_pages_archive` بتاع 068. و`wo_document_pages` تتشال من 071.

## 2. مزود الذكاء الاصطناعي
| | page-reader | gemini |
|---|---|---|
| النموذج | Claude `claude-opus-5-5` (حزمة `anthropic`) | Gemini `gemini-4-hydrogen`، REST من غير SDK |
| الصلاحية على الجهاز | مفيش `ANTHROPIC_API_KEY` ولا `ant` ← دايماً `ai_unavailable` | `GEMINI_API_KEY` موجود في HKCU، والسكريبت بيقراه من الريجستري لو العملية ما ورثتهوش |
| قرار المالك | — | **2026-12-10: Gemini بدل Claude، والطبقة المجانية** («احنا عايزين المجاني»). موثّق في `docs/ai_page_reader_design_2026-12-10.md` §8-ب |
| تجربة حية | لأ | 172، مرفق 65، ص 2 و11: مطابقة للمتوقع في §6 |

التوصية: جسم `scripts/ai_page_reader.py` يبقى نسخة gemini، ومعاه عقد المخرجات بتاع page-reader (`status ok / ai_unavailable / error`) عشان `AiPageReader.php` وSuite PR ما يتكسروش. ولو مفيش مفتاح: `ai_unavailable`، والقراءة المحلية تفضل زي ما هي (نفس سلوك page-reader).

## 3. الموجود في gemini بس، ويستاهل يتنقل
| الميزة | ليه مهمة |
|---|---|
| **طابور + عامل في الخلفية**: `wo_document_ai_jobs` و`scripts/ai_read_worker.php --watch` | الصفحة بتاخد حوالي 15 ث على Gemini، والمرفق اللي فيه 11 صفحة حوالي 3 دقايق. لو الـ AI اتنادى جوه `processDocument` في نفس طلب الرفع، الرفع بيستنى. عندنا الرفع بيضيف الشغلانة للطابور بس، والعامل بيقرا. |
| **العامل بيتشغّل من `Start-Live.ps1` بـ `Win32_Process.Create`** | المراجعة أثبتت إن `popen`/`proc_open` من جوه `php -S` بيورّث البورت للعملية الابنة: بعد إعادة التشغيل، 8085 كان بيفضل محجوز والطلبات بتعلّق. الويب عندنا ما بيشغّلش أي عملية. |
| **حدود الطبقة المجانية** | الـ 429 والـ 5xx وأخطاء الشبكة بتطلّع الصفحة `unread` بالسبب، ومن غير ما تلغي قراءة سليمة قبلها. وفيه إعادة تلقائية بعد 10 دقايق، بحد أقصى 6 مرات في اليوم للمستند. |
| **كاش** `storage/ai_cache` بمفتاح الصورة + النموذج + نسخة الـ prompt | الصفحة اللي اتقرت قبل كده ما بتتبعتش تاني، فما بتصرفش من الحد. |
| حد أقصى للوقت على بايثون (60 د، و`MIPRO_AI_READER_TIMEOUT`) + `worker.pid` + إيقاف بايثون مع العامل | عشان شغلانة معلّقة ما توقفش الطابور. |
| `MIPRO_AI_READER=off` في `run_tests.ps1` (8086) وفي `Refresh-Tryout.ps1` (8087) | الاختبارات والتجارب ما بتصرفش من الحد المجاني. |
| زرار «اقرا بالذكاء الاصطناعي / أعد القراءة» (POST + CSRF + `orders.edit`، وفيه حماية من IDOR) وحالة الشغلانة بالعربي | المستخدم يعيد القراءة من غير ما يرفع الملف تاني. |
| Suite BS | الأجزاء دي كلها متغطية من غير شبكة (runner محقون). |

## 4. الموجود في page-reader بس، ويفضل زي ما هو
- `DocumentPages::classify` وتغطية القراءة المحلية لكل صفحة.
- قرار التصاريح (S-07 = P1، وD-11/D-13/V-33).
- 068 بتملى الموجود من النص المحفوظ.
- `DocumentPages::coverage` في تبويب المرفقات: تفضل هي العرض الوحيد، ويتضاف عليها سطر حالة شغلانة الـ AI بس. تغطية gemini (`AiPageReaderService::coverage`) تتشال.

## 5. ترتيب توحيد مقترح (للمنفّذ)
1. الأساس `wip-page-reader` (068 + DocumentPages + قرار التصاريح).
2. من gemini يتنقل: `scripts/ai_page_reader.py` (جسم Gemini + عقد المخرجات بتاع page-reader)، والطابور `wo_document_ai_jobs` في migration جديدة أو تتضاف لـ 068 قبل ما تتطبق، و`ai_read_worker.php --watch`، وتعديلات `Start-Live.ps1` و`Refresh-Tryout.ps1`، والزرار، واختبارات Suite BS بعد ما تتعدّل على جدول 068.
3. **ما يتنقلش:** `wo_document_pages` بتاع 071، و`AiPageReaderService::coverage`.
4. قاعدة التخزين: نتيجة Gemini تتكتب في `reading_json` بتاع صف 068 (`ai` جنب `local`)، والقديم يتأرشف في `wo_document_pages_archive`. والقراءة الفاشلة مؤقتاً ما تلغيش قراءة سليمة (MED 3 في مراجعة gemini).
5. الذكاء الاصطناعي اقتراح فئة B بس، وما بيكتبش في `wo_boq_items` (§2 في التصميم).

المراجع: `git -C D:\mi-pro show 7b16efa`، وملفات `src/AiPageReaderService.php` و`scripts/ai_read_worker.php` و`database/migrations/071_ai_document_pages.php` في `_workspace/gemini`.
