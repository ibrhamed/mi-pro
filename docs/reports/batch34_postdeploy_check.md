# الدفعة 34 — فحص ما بعد النشر (2026-12-12)

الحي: `e2618b8d` على 8085 (`/login` = 200؛ كان `eb38c91f`). الاختبارات: m68b على `e2618b8d` = RUN EXIT 0 (FAIL 0). الفحص: `_workspace/postdeploy_ws.ps1` على نسخة من mi_pro.

```
Test admin password set on mipro_test_postdeploy (1 row)
login on the copy -> 302
pages checked=34 bad=0
order 172 boq page shows 1,151,528.74 : True
order 4 boq page shows 6,173,404.77 : True
order 172 review no longer shows the V-42 blocker (batch 8 added 304010201): True
```

بعد النشر (deleted_at IS NULL): #4 6,173,404.77 · #16 719,749.40 (جاهزية 56) · #46 5,603.45 · #74 2,505,189.26 · #172 1,151,528.74 · #173 3,347,334.05 · #21772 2,586.00 · الإجمالي 22,335 / 14,151,684.99 / 1,619,143.83. صفوف «سحب» = 0.
التطبيق: changed_orders=0، موانع 243 → 243. الباك أب `storage/backups/mi_pro_batch34_apply_20261212_135909.sql` (اتجرّب استرجاعه).

- m68 (run_m68_e2618b8d) اتقطع بريستارت الجهاز 13:16 من غير RUN EXIT؛ البديل m68b على نفس الـ commit = RUN EXIT 0.
