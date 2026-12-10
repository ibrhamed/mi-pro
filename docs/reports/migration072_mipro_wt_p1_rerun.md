# Migration 072 — إعادة التشغيل على `mipro_wt_p1` (المخرجات الفعلية)

- 2026-12-10 08:29 (p1 عند dc98f66، الدفعة 17): استرجاع `mipro_wt_p1` من `p1_base.sql` ← dry-run ← تطبيق ← CHECKSUM ← إعادة تشغيل ← CHECKSUM.
- التطبيق الأول: `APPLIED MIGRATION 072 on DB=mipro_wt_p1: changed=49` (التفاصيل: `migration072_mipro_wt_p1_apply.md`).
- سطر إعادة التشغيل كما طلع من الكونسول:

```
APPLIED MIGRATION 072 on DB=mipro_wt_p1: changed=0 orders=none
report: D:\mi-pro\_workspace\wt_p1/docs/reports/migration072_mipro_wt_p1_apply.md
```

## CHECKSUM TABLE قبل إعادة التشغيل وبعدها (42 جدول)

| الجدول | قبل | بعد | |
|---|---:|---:|---|
| `mipro_wt_p1.audit_events` | 1651928003 | 1651928003 | متطابق |
| `mipro_wt_p1.backup_runs` | 3998770347 | 3998770347 | متطابق |
| `mipro_wt_p1.contract_items` | 727912962 | 727912962 | متطابق |
| `mipro_wt_p1.login_throttle` | 2945320613 | 2945320613 | متطابق |
| `mipro_wt_p1.material_item_links` | 3221134847 | 3221134847 | متطابق |
| `mipro_wt_p1.olap_wo_types` | 3124042672 | 3124042672 | متطابق |
| `mipro_wt_p1.olap_work_orders` | 3403330205 | 3403330205 | متطابق |
| `mipro_wt_p1.rule_versions` | 4050334044 | 4050334044 | متطابق |
| `mipro_wt_p1.rules` | 3273845503 | 3273845503 | متطابق |
| `mipro_wt_p1.sap_movements` | 0 | 0 | متطابق |
| `mipro_wt_p1.sec_contracts` | 3570948058 | 3570948058 | متطابق |
| `mipro_wt_p1.sec_materials_catalog` | 4275123410 | 4275123410 | متطابق |
| `mipro_wt_p1.site_questions` | 597863857 | 597863857 | متطابق |
| `mipro_wt_p1.type_stats` | 2746460265 | 2746460265 | متطابق |
| `mipro_wt_p1.users` | 3104075370 | 3104075370 | متطابق |
| `mipro_wt_p1.wo_boq_items` | 228924627 | 228924627 | متطابق |
| `mipro_wt_p1.wo_boq_items_archive` | 3078439752 | 3078439752 | متطابق |
| `mipro_wt_p1.wo_cable_connections` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_cable_routes` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_decisions` | 342101872 | 342101872 | متطابق |
| `mipro_wt_p1.wo_documents` | 2214336513 | 2214336513 | متطابق |
| `mipro_wt_p1.wo_drawing_counts` | 264035855 | 264035855 | متطابق |
| `mipro_wt_p1.wo_financial_lifecycle` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_materials` | 153068454 | 153068454 | متطابق |
| `mipro_wt_p1.wo_materials_archive` | 1868604897 | 1868604897 | متطابق |
| `mipro_wt_p1.wo_network_nodes` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_network_ports` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_ocr_results` | 69598715 | 69598715 | متطابق |
| `mipro_wt_p1.wo_qty_calc_rows` | 2504616901 | 2504616901 | متطابق |
| `mipro_wt_p1.wo_qty_calc_rows_archive` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_route_links` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_rule_recalc_proposals` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_site_answers` | 4263149039 | 4263149039 | متطابق |
| `mipro_wt_p1.wo_site_answers_archive` | 4286223808 | 4286223808 | متطابق |
| `mipro_wt_p1.wo_status_log` | 975936500 | 975936500 | متطابق |
| `mipro_wt_p1.wo_suggestion_feedback` | 727247712 | 727247712 | متطابق |
| `mipro_wt_p1.wo_trench_rows` | 1750726094 | 1750726094 | متطابق |
| `mipro_wt_p1.wo_trench_rows_archive` | 2902909594 | 2902909594 | متطابق |
| `mipro_wt_p1.wo_version_items` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_versions` | 0 | 0 | متطابق |
| `mipro_wt_p1.wo_warnings` | 2849250084 | 2849250084 | متطابق |
| `mipro_wt_p1.work_orders` | 818309587 | 818309587 | متطابق |

**النتيجة:** changed=0، والـ 42 جدول متطابقين (مفيش كتابة ولا updated_at).
