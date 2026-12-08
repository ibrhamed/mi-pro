# Migration 015 — أعمدة مصدر صف الحفر (RN-023 / RN-031)

- القاعدة: `mipro_preapply` — الوضع: **dry-run (مخطط بس، ما اتنفذش — الـ DDL بيعمل commit لوحده)** — 2026-12-08 15:30 — 0 ث.
- مخطط بس: صفوف `wo_trench_rows` الموجودة (68 صف) فضلت زي ما هي (الأعمدة الجديدة NULL / 0). الأرشيف بيحفظ الصف كله في row_json، وكمان عمود ext_key + فهرس (الأمر، ext_key) عشان المستورد يعرف المقطع اللي المستخدم أرشفه.

| البند | العدد |
|---|---|
| أوامر DDL مخططة | 13 |

- `ALTER TABLE wo_trench_rows ADD COLUMN source_ref VARCHAR(190) NULL DEFAULT NULL COMMENT 'where the row came from, e.g. horus:rev2455:<entity id> (migration 015)' AFTER notes`
- `ALTER TABLE wo_trench_rows ADD COLUMN confidence_tier CHAR(1) NULL DEFAULT NULL COMMENT 'A = ready (counted) / B = one click (counted after the user includes it)' AFTER source_ref`
- `ALTER TABLE wo_trench_rows ADD COLUMN ext_key VARCHAR(64) NULL DEFAULT NULL COMMENT 'stable source key of the row on the order (migration 015)' AFTER confidence_tier`
- `ALTER TABLE wo_trench_rows ADD COLUMN mv_size VARCHAR(20) NULL DEFAULT NULL COMMENT 'MV cable size of the segment' AFTER ext_key`
- `ALTER TABLE wo_trench_rows ADD COLUMN lv_size VARCHAR(20) NULL DEFAULT NULL COMMENT 'LV cable size of the segment' AFTER mv_size`
- `ALTER TABLE wo_trench_rows ADD COLUMN calc_excluded TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = counted in no quantity until the user includes it (migration 015)' AFTER lv_size`
- `ALTER TABLE wo_trench_rows ADD COLUMN from_ref VARCHAR(64) NULL DEFAULT NULL COMMENT 'segment start as the source file names it, verbatim (RN-038)' AFTER calc_excluded`
- `ALTER TABLE wo_trench_rows ADD COLUMN to_ref VARCHAR(64) NULL DEFAULT NULL COMMENT 'segment end as the source file names it, verbatim (RN-038)' AFTER from_ref`
- `ALTER TABLE wo_trench_rows ADD COLUMN from_kind VARCHAR(20) NULL DEFAULT NULL COMMENT 'type of the segment start (RN-038 / RN-041): cabinet, substation, rmu, joint, subscriber_connected, subscriber_unconnected, source, unknown' AFTER to_ref`
- `ALTER TABLE wo_trench_rows ADD COLUMN to_kind VARCHAR(20) NULL DEFAULT NULL COMMENT 'type of the segment end (RN-038 / RN-041), same values as from_kind' AFTER from_kind`
- `ALTER TABLE wo_trench_rows ADD UNIQUE KEY uq_wo_trench_ext (work_order_id, ext_key)`
- `ALTER TABLE wo_trench_rows_archive ADD COLUMN ext_key VARCHAR(64) NULL DEFAULT NULL COMMENT 'ext_key of the archived trench row (migration 015, review 6530b48 M1)' AFTER length_m`
- `ALTER TABLE wo_trench_rows_archive ADD KEY idx_wo_trench_rows_archive_ext (work_order_id, ext_key)`

