# RN-051 — حصاد قرارات وسجلات المشاريع التانية (Antigravity، قراءة بس، بالتوازي)
التاريخ: 2026-12-07 04:30 (+03:00) — المراجع (C)
طلب المالك 04:25: «لو نفذتو طلباتي وملاحظاتي وسجلات المشاريع التانية وجلساتها والمحفوظة على الجهاز هتنجز».

## المصادر (قراءة بس)
- `horus-maqawelona`: `docs/` (سجل قرارات ADR-001..229)، و`EXECUTION_PLAN.md`، و`HANDOFF_STATE.md`، و`data/*.json`، و`.claude/skills/maqawelona-rules/SKILL.md`.
- DECISION_LOG.md في Drive وOneDrive (آخر واحد 12-01)، وCONVERSATION_MASTER.md، وHORUS_OWNER_ANSWERS_DATA_ANALYSIS_20261006.md.
- `docs/reviewer/ANTIGRAVITY_OLD_SESSION_HARVEST.md`.
- `D:\mi-pro\docs\REVIEW_NOTES.md` (RN-001..036) + `docs/reviewer/RN-037..`.

## المخرج
`docs/reviewer/OWNER_RULES_REGISTER.md` (في worktree الـ track بتاعك، وUltra يدمجه): جدول واحد فيه:
- القاعدة أو القرار بنص المالك.
- التاريخ.
- المصدر.
- منفّذة في MI PRO؟ نعم/لا/جزئي + المكان (ملف/دالة أو رقم V/D/K).
- التعارضات بين المصادر.

**الأولوية:** القرارات الهندسية والتسعيرية (اللي بتأثر على الأرقام) قبل البنية التحتية. كل قرار «لا» أو «جزئي» يتكتب كمهمة مقترحة بترتيب الأثر على الإجمالي.

## ممنوع
كتابة في أي مجلد أو مستودع غير worktree بتاعك، ولمس قواعد V/G في الكود.
