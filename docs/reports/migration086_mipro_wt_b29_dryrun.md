# Migration 086 — الدفعة 29 b-5: قرارات 4 قواعد (K-06، G-03، V-22، V-42)

- القاعدة: `mipro_wt_b29` — الوضع: **dry-run (اتقاس واترجع، من غير ALTER)** — 2026-12-10 19:31 — 0.1 ث — state=before changed=4.
- عمود decided_by: ناقص 'engineering' (بيتضاف بـ --apply بس).

| القاعدة | النسخة | الشدة | decided_by | الحقول |
|---|---|---|---|---|
| K-06 | 1 → 2 | block_approve → block_approve | ai → official | decided_by |
| G-03 | 1 → 2 | block_approve → block_approve | ai → engineering (planned) |  |
| V-22 | 1 → 2 | block_approve → warning | ai → ai | formula، severity، decided_by |
| V-42 | 1 → 2 | block_approve → block_approve | ai → owner | decided_by |

- أوامر / سطور بيان / قواعد تانية: ما اتغيرتش (بصمة واحدة قبل وبعد). V-23 ما اتلمستش (migration 084 على wip-b27).
