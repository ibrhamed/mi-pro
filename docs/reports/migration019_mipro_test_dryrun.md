# Migration 019 — قفل حسابات التجربة + حد محاولات الدخول

- القاعدة: `mipro_test` — الوضع: **dry-run (ولا كتابة)** — 2026-12-07 14:56
- الجداول/الأعمدة: users.disabled_at، login_throttle
- الحسابات المقفولة (تعطيل مش حذف): engineer1، reviewer1، approver1، finance1
