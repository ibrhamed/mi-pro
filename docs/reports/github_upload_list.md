# قايمة الرفع المقترحة على GitHub (ريبو Private)

الطريقة المقترحة: **نسخة نضيفة بـ commit واحد، من غير تاريخ git** — عشان أي ملف قديم اتشال ما يتسربش من التاريخ.
هيترفع: **327** ملف. مستبعد: **55** ملف. لسه **ما اترفعش أي حاجة**.

`_workspace/` (نسخة live والـ worktrees والباك أب والـ inbox والجسر) **مستبعد دايماً**: متجاهل في `.gitignore`، ولازم يفضل برا أي قايمة رفع جاية.

## ملخص اللي هيترفع

| المجلد | عدد |
|---|---|
| `docs` | 147 |
| `src` | 39 |
| `templates` | 33 |
| `database` | 23 |
| `scripts` | 23 |
| `public` | 18 |
| `tests` | 12 |
| `.claude` | 11 |
| `(الجذر)` | 8 |
| `tools` | 7 |
| `storage` | 4 |
| `config` | 1 |
| `references` | 1 |

## محتاج تعرفه قبل ما توافق

- ما فيش في النصوص: مفاتيح/توكنات، ولا أرقام تليفونات 05/966، ولا IBAN، ولا إيميلات، ولا أسطر من شات واتساب، ولا صور مضمّنة. ولا صورة واحدة في قايمة الرفع.
- أرقام من 10 خانات تبدأ بـ1 أو 2: كلها أكواد مجموعات مواد أو أرقام أوامر اختبار (2026…) أو أجزاء من معرّفات hex. ولا رقم هوية.
- ملف `.env.example` الوحيد من نوعه، وخانة باسورد القاعدة فيه فاضية.
- **بيانات شغل حقيقية هتترفع:** أسعار العقود والكتالوج (`database/migrations/data`، `references/materials_catalog.csv`، `docs/audits`)، وتحويلات الأوامر (`storage/*.json`)، وعينة أمر 262089911 في `tests/fixtures`.
- `database/schema.sql` هيترفع (هيكل + حساب البداية الافتراضي). `README.md` و`Start-MI-PRO.bat` والاختبارات فيها الباسورد الافتراضي: **غيّر باسورد live الأول**.
- ملفات فيها كلمة «واتساب» (وصف الميزة أو ملاحظات، مش ملفات الشات نفسها): 12 ملف.
  - `docs/REVIEW_NOTES.md` (15)
  - `HANDOFF.md` (9)
  - `docs/reviewer/RN-043_HANDOFF_DECISIONS.md` (3)
  - `docs/reviewer/REFERENCES_CENSUS.md` (3)
  - `docs/reviewer/TRACK_B_QUEUE.md` (2)
  - `docs/reviewer/ANTIGRAVITY_TRACK_B.md` (2)
  - `docs/AGENT_LOCK.md` (2)
  - `src/RulesEngine.php` (1)
  - `public/index.php` (1)
  - `docs/reviewer/RN-058_REGISTER_CONFLICTS.md` (1)
  - `docs/reviewer/RN-041_APPROVALS_015_016.md` (1)
  - `.gitignore` (1)

## المستبعد

### ملفات قديمة مكررة وzip (26)

- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1).zip`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/agents/contracts-auditor.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/agents/implementer.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/agents/reviewer.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/agents/tester.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/commands/audit-items.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/commands/autopilot.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/commands/end.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/commands/fix.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/commands/next.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/commands/start.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/.claude/settings.json`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/CLAUDE.md`
- `archive/stray-2026-12-06/MI-PRO-Claude-Kit (1)/FIX_PLAN.md`
- `archive/stray-2026-12-06/docs/CLAUDE .md`
- `archive/stray-2026-12-06/docs/MASTER_PROMPT .md`
- `archive/stray-2026-12-06/docs/docs/.claude/commands/end.md`
- `archive/stray-2026-12-06/docs/docs/.claude/commands/start.md`
- `archive/stray-2026-12-06/docs/docs/AGENTS.md`
- `archive/stray-2026-12-06/docs/docs/CLAUDE.md`
- `archive/stray-2026-12-06/docs/docs/docs/AGENT_LOCK.md`
- `archive/stray-2026-12-06/docs/docs/docs/MASTER_PROMPT.md`
- `archive/stray-2026-12-06/replaced/.claude/commands/end.md`
- `archive/stray-2026-12-06/replaced/.claude/commands/start.md`
- `archive/stray-2026-12-06/replaced/CLAUDE.md`
- `archive/stray-2026-12-06/replaced/docs/MASTER_PROMPT.md`

### لقطات شاشة (الصور ما تتفحصش آلياً، وممكن فيها ختم بتليفون) (14)

- `docs/reviewer/evidence/rn061/252042997_1_works.png`
- `docs/reviewer/evidence/rn061/252042997_2_materials.png`
- `docs/reviewer/evidence/rn061/252042997_3_excavation.png`
- `docs/reviewer/evidence/rn061/252042997_4_certificate.png`
- `docs/reviewer/evidence/rn061/252042997_5_form155.png`
- `docs/reviewer/evidence/rn061/262089911_1_works.png`
- `docs/reviewer/evidence/rn061/262089911_2_materials.png`
- `docs/reviewer/evidence/rn061/262089911_3_excavation.png`
- `docs/reviewer/evidence/rn061/262089911_4_certificate.png`
- `docs/reviewer/evidence/rn061/262089911_5_form155.png`
- `docs/ui_ref/rn061_owner_1140/README.md`
- `docs/ui_ref/rn061_owner_1140/owner_excavation_editable.png`
- `docs/ui_ref/rn061_owner_1140/owner_excavation_full_screen.png`
- `docs/ui_ref/rn061_owner_1140/owner_materials_editable.png`

### بيانات مأخوذة من نظام خارجي (معيار) وصور المالك (1)

- `docs/reviewer/ref/maayar/maayar_dump.json`

### فهارس شات الواتساب (3)

- `docs/reviewer/whatsapp_index_2026-11-29_12-07.md`
- `docs/reviewer/whatsapp_index_quality_fras.md`
- `docs/reviewer/whatsapp_index_sakhra_2026-11-16_11-25.md`

### تقارير أولاب (xlsx) وصور واتساب (8)

- `references/olap/OLAP_FINDINGS.md`
- `references/olap/screens/252017451/README.md`
- `references/olap/screens/252017451/WhatsApp Image 2026-12-06 at 2.13.22 PM.jpeg`
- `references/olap/screens/252017451/WhatsApp Image 2026-12-06 at 2.13.32 PM.jpeg`
- `references/olap/screens/252017451/WhatsApp Image 2026-12-06 at 2.13.59 PM.jpeg`
- `references/olap/screens/252017451/WhatsApp Image 2026-12-06 at 2.14.16 PM.jpeg`
- `references/olap/مراجعة_مقايسات_التوزيع.xlsx`
- `references/olap/موقف_أوامر_عمل_مقاول.xlsx`

### كاش قراءة رسومات أمر حقيقي (1)

- `storage/reader_cache/262089911.json`

### صور / ملفات مكتبية (2)

- `tools/network_extract/prototype_172/m185.png`
- `tools/network_extract/prototype_172/m70ov.png`

## كل الملفات اللي هتترفع

- `.claude/agents/contracts-auditor.md`
- `.claude/agents/implementer.md`
- `.claude/agents/reviewer.md`
- `.claude/agents/tester.md`
- `.claude/commands/audit-items.md`
- `.claude/commands/autopilot.md`
- `.claude/commands/end.md`
- `.claude/commands/fix.md`
- `.claude/commands/next.md`
- `.claude/commands/start.md`
- `.claude/settings.json`
- `.env.example`
- `.gitignore`
- `AGENTS.md`
- `CLAUDE.md`
- `HANDOFF.md`
- `README.md`
- `ROADMAP.md`
- `Start-MI-PRO.bat`
- `config/config.example.php`
- `database/migrations/001_v2_unified_schema.php`
- `database/migrations/002_v3_safety_and_tracking.php`
- `database/migrations/003_v3_data_integrity.php`
- `database/migrations/004_materials_cost_nullable.php`
- `database/migrations/005_p02_question_codes_and_catalog.php`
- `database/migrations/006_catalog_2021_prices.php`
- `database/migrations/007_olap_staging.php`
- `database/migrations/008_catalog_2021_completion.php`
- `database/migrations/009_work_order_composite_key.php`
- `database/migrations/010_olap_work_order_headers.php`
- `database/migrations/011_site_answer_rows.php`
- `database/migrations/012_site_question_split.php`
- `database/migrations/013_trench_review_inheritance.php`
- `database/migrations/014_site_answer_trench_overlap_rule.php`
- `database/migrations/015_trench_row_source.php`
- `database/migrations/016_rn037_link_external_rows.php`
- `database/migrations/017_batch2_archive_tables_order172.php`
- `database/migrations/018_archive_test_rows_order4.php`
- `database/migrations/019_account_lock_login_throttle.php`
- `database/migrations/data/006_price_2021_corrections.csv`
- `database/migrations/data/007_olap_wo_types_mapping.csv`
- `database/migrations/data/008_catalog_2021_completion.csv`
- `database/schema.sql`
- `docs/AGENT_LOCK.md`
- `docs/FEATURE_INVENTORY.md`
- `docs/KNOWLEDGE_HARVEST.md`
- `docs/MASTER_PROMPT.md`
- `docs/MI-PRO-Rules-Spec.md`
- `docs/Maayar-Inventory.md`
- `docs/OWNER_REQUIREMENTS.md`
- `docs/PHASE0_DECISIONS.md`
- `docs/PRODUCT_VISION.md`
- `docs/PROJECT_BOARD.md`
- `docs/REFERENCE_MAP.md`
- `docs/REVIEW_NOTES.md`
- `docs/SMART_LINKS_REQUEST.md`
- `docs/UI_UX_AUDIT.md`
- `docs/USER_INPUT_AUDIT.md`
- `docs/archive/FIX_PLAN_2026-12-06.md`
- `docs/audits/2021_catalog_exceptions.csv`
- `docs/audits/2021_price_review_67.csv`
- `docs/audits/P0-2_site_question_codes.md`
- `docs/audits/owner_material_links.csv`
- `docs/exam/INTAKE_MANIFEST.csv`
- `docs/reports/batch1_mi_pro_apply.md`
- `docs/reports/batch1_mi_pro_apply_after_snapshot.md`
- `docs/reports/batch1_mi_pro_apply_before_snapshot.md`
- `docs/reports/batch1_mipro_preapply_dryrun.md`
- `docs/reports/batch1_mipro_preapply_dryrun_after_snapshot.md`
- `docs/reports/batch1_mipro_preapply_dryrun_before_snapshot.md`
- `docs/reports/batch2_mipro_preapply_dryrun.md`
- `docs/reports/batch2_mipro_preapply_dryrun_after_snapshot.md`
- `docs/reports/batch2_mipro_preapply_dryrun_before_snapshot.md`
- `docs/reports/import_horus_mi_pro_262089911_apply.md`
- `docs/reports/import_horus_mipro_preapply_262089911_apply.md`
- `docs/reports/migration010_mi_pro_apply.md`
- `docs/reports/migration010_mi_pro_apply_1-13_noop.md`
- `docs/reports/migration010_mipro_preapply_apply.md`
- `docs/reports/migration010_mipro_rehearsal_apply.md`
- `docs/reports/migration010_mipro_test_apply.md`
- `docs/reports/migration010_mipro_test_dryrun.md`
- `docs/reports/migration011_mi_pro_apply.md`
- `docs/reports/migration011_mi_pro_apply_1-13_noop.md`
- `docs/reports/migration011_mipro_preapply_apply.md`
- `docs/reports/migration011_mipro_preapply_dryrun.md`
- `docs/reports/migration011_mipro_rehearsal_apply.md`
- `docs/reports/migration011_mipro_test_apply.md`
- `docs/reports/migration011_mipro_test_dryrun.md`
- `docs/reports/migration012_mi_pro_apply.md`
- `docs/reports/migration012_mi_pro_apply_1-13_noop.md`
- `docs/reports/migration012_mipro_preapply_apply.md`
- `docs/reports/migration012_mipro_preapply_dryrun.md`
- `docs/reports/migration012_mipro_rehearsal_apply.md`
- `docs/reports/migration012_mipro_test_apply.md`
- `docs/reports/migration012_mipro_test_dryrun.md`
- `docs/reports/migration013_mi_pro_apply.md`
- `docs/reports/migration013_mipro_preapply_apply.md`
- `docs/reports/migration013_mipro_preapply_dryrun.md`
- `docs/reports/migration013_mipro_rehearsal_apply.md`
- `docs/reports/migration013_mipro_test_apply.md`
- `docs/reports/migration013_mipro_test_dryrun.md`
- `docs/reports/migration014_mi_pro_apply.md`
- `docs/reports/migration014_mipro_preapply_apply.md`
- `docs/reports/migration014_mipro_preapply_dryrun.md`
- `docs/reports/migration014_mipro_rehearsal_apply.md`
- `docs/reports/migration014_mipro_test_apply.md`
- `docs/reports/migration014_mipro_test_dryrun.md`
- `docs/reports/migration015_mi_pro_apply.md`
- `docs/reports/migration015_mipro_preapply_apply.md`
- `docs/reports/migration015_mipro_preapply_dryrun.md`
- `docs/reports/migration015_mipro_test_apply.md`
- `docs/reports/migration015_mipro_test_dryrun.md`
- `docs/reports/migration016_mi_pro_apply.md`
- `docs/reports/migration016_mipro_preapply_apply.md`
- `docs/reports/migration016_mipro_preapply_dryrun.md`
- `docs/reports/migration016_mipro_test_apply.md`
- `docs/reports/migration016_mipro_test_dryrun.md`
- `docs/reports/migration017_mipro_preapply_apply.md`
- `docs/reports/migration017_mipro_test_apply.md`
- `docs/reports/migration017_mipro_test_b2_apply.md`
- `docs/reports/migration017_mipro_test_b2_dryrun.md`
- `docs/reports/migration017_mipro_test_dryrun.md`
- `docs/reports/missing_price2021.md`
- `docs/reports/olap_diff.md`
- `docs/reports/order172_live_edits_0317.md`
- `docs/reports/order172_owner_decisions_batch2_spec.md`
- `docs/reports/order172_rn023_diagnosis.md`
- `docs/reports/order172_sap_before_after.md`
- `docs/reports/order172_trench_review.md`
- `docs/reports/order_252113059_diagnosis.md`
- `docs/reports/phase1_after_step9_1830_snapshot.md`
- `docs/reports/phase1_batch1_after_deploy_snapshot.md`
- `docs/reports/phase1_handoff_ultra_1602_snapshot.md`
- `docs/reports/phase1_intake_ultra_0350_snapshot.md`
- `docs/reports/phase1_intake_ultra_1506_snapshot.md`
- `docs/reports/phase1_intake_ultra_1628_snapshot.md`
- `docs/reports/phase1_intake_ultra_1638_snapshot.md`
- `docs/reports/phase1_intake_ultra_2123_snapshot.md`
- `docs/reports/phase1_report.md`
- `docs/reports/phase1_start_snapshot.md`
- `docs/reports/phase1_step13_apply.md`
- `docs/reports/phase1_step13_apply_after_snapshot.md`
- `docs/reports/phase1_step13_apply_before_snapshot.md`
- `docs/reports/phase1_step9_apply.md`
- `docs/reports/phase1_step9_apply_after_snapshot.md`
- `docs/reports/phase1_step9_apply_before_snapshot.md`
- `docs/reports/phase1_step9_rehearsal.md`
- `docs/reports/phase1_step9_rehearsal_after_snapshot.md`
- `docs/reports/phase1_step9_rehearsal_before_snapshot.md`
- `docs/reports/phase3_0B_mapping.md`
- `docs/reports/recalc_batch1_audit.md`
- `docs/reports/recalc_batch1_mi_pro_apply.md`
- `docs/reports/recalc_batch1_mipro_preapply_dryrun.md`
- `docs/reports/recalc_batch1_reasons.json`
- `docs/reports/recalc_batch2_mipro_preapply_dryrun.md`
- `docs/reports/rn037_section2_select.md`
- `docs/reports/rn061_trackui_review_ultra.md`
- `docs/reviewer/3A_certificates_evidence.md`
- `docs/reviewer/ANTIGRAVITY_OLD_SESSION_HARVEST.md`
- `docs/reviewer/ANTIGRAVITY_TRACK_B.md`
- `docs/reviewer/MAAYAR_ENGINE_TEARDOWN.md`
- `docs/reviewer/REFERENCES_CENSUS.md`
- `docs/reviewer/REVIEWER_RESUME.md`
- `docs/reviewer/RN-037_HARVEST_OLD_SESSION.md`
- `docs/reviewer/RN-038_LV_ENDS_RULE.md`
- `docs/reviewer/RN-039_ORDER172_DECISIONS.md`
- `docs/reviewer/RN-040_ORDER_PAGE_SIMPLIFY.md`
- `docs/reviewer/RN-041_APPROVALS_015_016.md`
- `docs/reviewer/RN-042_REUSE_HORUS_ENGINE.md`
- `docs/reviewer/RN-043_HANDOFF_DECISIONS.md`
- `docs/reviewer/RN-044_SELF_CORRECTING_ENGINE.md`
- `docs/reviewer/RN-045_ORDER172_WARNINGS_MAP.md`
- `docs/reviewer/RN-046_DRAWING_READER_REVIEW.md`
- `docs/reviewer/RN-047_READER_VS_PROTOTYPE.md`
- `docs/reviewer/RN-048_FASTTRACK_UI_DEPLOY.md`
- `docs/reviewer/RN-049_READER_ACCEPTANCE.md`
- `docs/reviewer/RN-050_SYSTEMWIDE_RECALC_POLICY.md`
- `docs/reviewer/RN-051_HARVEST_OTHER_PROJECTS.md`
- `docs/reviewer/RN-052_CONTINUITY_PROTOCOL.md`
- `docs/reviewer/RN-053_SITE_QUESTIONS_BY_TYPE.md`
- `docs/reviewer/RN-054_LIVE_TOUR_QUICK_WINS.md`
- `docs/reviewer/RN-055_AUTO_REVIEWER_DESIGN.md`
- `docs/reviewer/RN-056_BUILD_DESIGN_ON_SITE.md`
- `docs/reviewer/RN-057_HORUS_VS_MIPRO_COMPARISON.md`
- `docs/reviewer/RN-058_REGISTER_CONFLICTS.md`
- `docs/reviewer/RN-059_BATCH1_GATE_AND_252113059.md`
- `docs/reviewer/RN-060_ARCHITECTURE_DECISION.md`
- `docs/reviewer/RN-061_OUTPUT_FRAMES_AS_REVIEW_SCREENS.md`
- `docs/reviewer/TRACK_B_LOG.md`
- `docs/reviewer/TRACK_B_QUEUE.md`
- `public/.htaccess`
- `public/assets/css/app.css`
- `public/assets/svg/app-icon.svg`
- `public/assets/svg/icons/approve.svg`
- `public/assets/svg/icons/audit.svg`
- `public/assets/svg/icons/block.svg`
- `public/assets/svg/icons/boq.svg`
- `public/assets/svg/icons/compare.svg`
- `public/assets/svg/icons/dash.svg`
- `public/assets/svg/icons/export.svg`
- `public/assets/svg/icons/gauge.svg`
- `public/assets/svg/icons/intake.svg`
- `public/assets/svg/icons/reel.svg`
- `public/assets/svg/icons/rules.svg`
- `public/assets/svg/icons/scan.svg`
- `public/assets/svg/logo-lockup.svg`
- `public/assets/svg/logo-mark.svg`
- `public/index.php`
- `references/materials_catalog.csv`
- `scripts/Deploy-Live.ps1`
- `scripts/Install-DailyBackupTask.ps1`
- `scripts/Setup-LaragonApache.ps1`
- `scripts/Start-Live.ps1`
- `scripts/apply_batch.ps1`
- `scripts/apply_phase1.ps1`
- `scripts/extract_pdf.py`
- `scripts/import_2021_prices.php`
- `scripts/import_contract_crosswalk.php`
- `scripts/import_horus_review.php`
- `scripts/import_olap.php`
- `scripts/import_real_sources.php`
- `scripts/import_wo_folder.php`
- `scripts/lib/apply_common.ps1`
- `scripts/olap_diff_report.php`
- `scripts/phase_compare.php`
- `scripts/phase_snapshot.php`
- `scripts/recalc_all.php`
- `scripts/report_missing_price2021.php`
- `scripts/scheduled_backup.php`
- `scripts/split_pdf.py`
- `scripts/watch_and_brief.php`
- `scripts/winrt_ocr.ps1`
- `src/ApplyGuard.php`
- `src/AuditLogger.php`
- `src/Auth.php`
- `src/BackupService.php`
- `src/BoqPreparationService.php`
- `src/BoqRepository.php`
- `src/CalculationEngine.php`
- `src/CatalogRepository.php`
- `src/DashboardRepository.php`
- `src/Database.php`
- `src/DocumentRepository.php`
- `src/Env.php`
- `src/ErrorHandling.php`
- `src/ExcelParserService.php`
- `src/ExportService.php`
- `src/Helpers.php`
- `src/HorusReviewImporter.php`
- `src/Http/DashboardController.php`
- `src/Http/OrderExportController.php`
- `src/IntakeService.php`
- `src/LearningService.php`
- `src/LifecycleRepository.php`
- `src/MaterialCatalog.php`
- `src/OcrService.php`
- `src/OlapReportImporter.php`
- `src/OrderFrameChecks.php`
- `src/PricingService.php`
- `src/RowArchive.php`
- `src/RuleRegistry.php`
- `src/RulesEngine.php`
- `src/SapRepository.php`
- `src/Security.php`
- `src/SimpleXlsx.php`
- `src/SiteQuestionService.php`
- `src/SmartSuggestionEngine.php`
- `src/SubmissionPackDataBuilder.php`
- `src/TrenchCalcEngine.php`
- `src/WorkOrderRepository.php`
- `src/bootstrap.php`
- `storage/.htaccess`
- `storage/contract_crosswalk.json`
- `storage/historical_wo_rules.json`
- `storage/horus_crosswalk.json`
- `templates/account/password.php`
- `templates/admin/backup.php`
- `templates/admin/rules.php`
- `templates/admin/users.php`
- `templates/catalog/index.php`
- `templates/dashboard/index.php`
- `templates/errors/403.php`
- `templates/errors/404.php`
- `templates/help/index.php`
- `templates/layout.php`
- `templates/login.php`
- `templates/orders/create.php`
- `templates/orders/export_certificate.php`
- `templates/orders/export_form155.php`
- `templates/orders/export_full_pack.php`
- `templates/orders/export_print.php`
- `templates/orders/index.php`
- `templates/orders/partials/frame_checks.php`
- `templates/orders/partials/frame_footer.php`
- `templates/orders/partials/frame_header.php`
- `templates/orders/show.php`
- `templates/orders/tabs/boq.php`
- `templates/orders/tabs/certificate.php`
- `templates/orders/tabs/documents.php`
- `templates/orders/tabs/form155.php`
- `templates/orders/tabs/log.php`
- `templates/orders/tabs/materials.php`
- `templates/orders/tabs/quantities.php`
- `templates/orders/tabs/review.php`
- `templates/partials/empty_state.php`
- `templates/reports/daily_brief.php`
- `templates/sap/index.php`
- `templates/today/index.php`
- `tests/AcceptanceTestSuite.php`
- `tests/EngineeringTestSuite.php`
- `tests/Migration011DryRunCheck.php`
- `tests/RefreshClockRules.php`
- `tests/SetTestAdminPassword.php`
- `tests/TableChecksums.php`
- `tests/TestEnv.php`
- `tests/fixtures/horus/262089911_rev2455.json`
- `tests/fixtures/sap/materials_review_262089911.csv`
- `tests/fixtures/sap/no_header.csv`
- `tests/fixtures/sap/sap_issue_arabic.csv`
- `tests/run_tests.ps1`
- `tools/network_extract/prototype_172/README.md`
- `tools/network_extract/prototype_172/legs.py`
- `tools/network_extract/prototype_172/net172.py`
- `tools/network_extract/prototype_172/net172_result.json`
- `tools/network_extract/prototype_172/runs.py`
- `tools/network_extract/prototype_172/seglib.py`
- `tools/network_extract/prototype_172/trace.py`
