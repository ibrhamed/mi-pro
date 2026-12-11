# فهرس الملفات اللي برا git وقت التسليم لـ pro (2026-12-11 20:50، المنسّق ultra)

> كل الملفات دي موجودة على الجهاز ومش ضايعة، بس مش committed. pro يعمل commit للجزء المسموح بيه في commit الاستلام بتاعه، **docs بس**.
> ممنوع تتمسح، والـ git clean ممنوع.

## 1) مستندات مهمة يتعمل لها commit (docs بس، من غير بيانات شخصية)
| الملف | محتواه |
|---|---|
| `docs/owner_requests_register_2026-12-09.md` | سجل طلبات المالك الموحّد. **أهم ملف**: كل طلب من المالك وحالته |
| `docs/official_docs_queue_2026-12-10.md` | طابور الأوامر اللي هتتقفل على المستندات الرسمية |
| `docs/ledger_open_items_evidence_2026-12-11.md` و`..._cli_2026-12-11.md` | أدلة قفل بنود سجل التعارضات المفتوحة |
| `docs/COMPLETION_GAP_MATRIX_2026-12-09.md` | جرد الميزات ومصفوفة الفجوات |
| `docs/order_page_redesign_spec_2026-12-10.md` | مواصفة ملزمة لإعادة تصميم صفحة الأمر |
| `docs/design/owner_horus_acos_design_2026-12-10.html` | **تصميم المالك نفسه، وهو المرجع الملزم للواجهة.** اتنسخ من `_workspace/wt_redesign` (الأصل لسه هناك) |
| `docs/new_employee_guide_outline_2026-12-10.md` | مخطط دليل الموظف الجديد |
| `docs/design_A2_C_D_exit_test_2026-12-11.md` | مذكرة تصميم الدفعة 31 بعد اختبار الخروج |
| `docs/d18_street_class_sources_2026-12-10.md` | مصادر نوع الشارع (D-18) |
| `docs/order173_signed_target_2026-12-10.md` | أمر 173: جدول الهدف من البيان الموقّع |
| `docs/orders_51_63_olap_diagnosis_2026-12-10.md` | تشخيص الأمرين 51 و63 قصاد أولاب |
| `docs/catalog_2021_2026_html_check_2026-12-10.md` و`catalog_schedule_csv_check_…` و`catalog_v3_and_trench_calc_check_…` | فحص ملفات الكتالوج اللي بعتها المالك |
| `docs/os_zips_command_center_check_cli_2026-12-11.md` | فحص حزم MI PRO OS |
| `docs/horus_asbuilt_port_spec_2026-12-09.md` و`horus_transfer_inventory_2026-12-10.md` | مواصفة النقل من HORUS وجرد اللي اتنقل منه |
| `docs/knowledge_harvest_*_2026-12-09.md` (ملفين) | حصاد المعرفة من HORUS ومشاريع المالك التانية |
| `docs/gemini_reader_vs_page_reader_2026-12-10.md` | قرار توحيد قارئ الصفحات |
| `docs/RESUME_ultra_2026-12-09*.md` و`docs/PROJECT_BOARD_archive_2026-12-07.md` | استئنافات وأرشيف قديم، للتاريخ بس |
| ملفين في `docs/` بأسامي عربي (git بيعرضهم بأرقام) | مستندات عربي، **افتحهم الأول** قبل الـ commit |
| `docs/CONFLICTS_LEDGER (1).md` | نسخة مكررة من السجل. **ما تتعملهاش commit**، والسجل الرسمي هو `docs/CONFLICTS_LEDGER.md` |
| `docs/exam/*` | أدوات تجربة الامتحان + patch من WIP |
| `docs/owner_view_74/*.png` | صفحات أمر 74 اللي اتعرضت على المالك (صور) |
| `docs/handover/masked/*` | نسخ PRD/SRS/HISTORY **من غير البيانات الشخصية**. دي اللي ينفع تتعمل لها commit |

## 2) ما يتعملوش commit أبداً (فيهم بيانات شخصية أو حجمهم كبير)
- `docs/handover/01_PRD.md` و`02_SRS.md` و`03_HISTORY.md`: النسخ الكاملة، وفيها أرقام ممكن تكون شخصية. استخدم نسخ `masked/`.
- `mi-pro-backups/*.sql` و`mi-pro-backups/mi-pro-live_pre_db1_*`: نسخ احتياطية.
- `storage/exports_owner/`، و`storage/logs/`، و`.codex/`، و`docs/reviewer/`، و`REVIEWER_INBOX.md`، و`docs/conversation_log*`.
- `docs/reports/migration0*_….md` المعدّلة (31 ملف): دي ناتج تشغيل الاختبارات (وقت بس)، مش شغل.

## 3) حاجات برا المشروع اتأمّنت
- **مفتاح اختبار الخروج (سري، ما يطّلعش عليه المنفّذ قبل الامتحان):** اتنسخ من المؤقت لـ `_workspace/handover_private_2026-12-11/exit3121/golden_key.json`. `_workspace` متجاهل في git، يعني مش هيتعمله commit.
- الـ worktrees اللي تحت `_workspace` شغلها كله committed على فروعها. المتساب فيها مش committed هو ناتج تشغيل بس: تقارير migration/recalc، و`__pycache__`، و`order4_submitted_statement.md`. الاستثناء الوحيد `wt_redesign_run`، وفيه تعديل مؤقت على `tests/run_tests.ps1` و`tests/TestEnv.php` (HEAD منفصل): ده كان harness للتشغيل، **ما يتدمجش**.

## 4) تنبيه
- `BRIDGE.md` (اللي الـ hook بيحقنه) قديم من 12-08 وأرقامه قديمة. المرجع الحالي `HANDOFF.md` و`docs/PROJECT_BOARD.md` و`docs/RESUME_ultra_coordinator_2026-12-11.md`.
