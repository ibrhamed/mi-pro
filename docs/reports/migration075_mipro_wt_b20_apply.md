# Migration 075 — الدفعة 20: الستة تصليحات (الجزء الخاص بالبيانات)

- القاعدة: `mipro_wt_b20` — الوضع: **تطبيق** — 2026-12-10 10:44 — 0.8 ث — state=before changed=1065.
- المصدر الرسمي: `D:/Deskt/HORUS_LARAVEL_DATA/contract-sources/2026_حساب كميات عقد 2026 النهائي.xlsx` (SHA-256 ea083baae6dd279860fed8b9a952d65647f1b7b6a0d884aa9789eaf05db02d73 = SHA256SUMS.txt)، و`C:/Users/ibrha/OneDrive/horus-maqawelona-fresh/csv_export/Cnslt26.csv` (SHA-256 3aeaf9b71c2144c94368ccb3ebbbf5102bf92c716442da84e5564658f055e0c1).
- الأعمدة: اتضافت contract_items.source_2026، contract_items.consultant_source_2026، contract_items.source_2021، contract_items.consultant_source_2021، rules.decided_by، rules.decided_ref.

| البند | القيمة |
|---|---|
| 1. أمر 92030727 (#22678، عقد 0020841012) | price_year [null,""] ← [2021,"العقد الموحد 2021"]؛ سطور المقايسة 0؛ الإجمالي 0.00 / 0.00 ← 0.00 / 0.00 |
| 2. القواعد V-11 / S-07 | V-11 v1 → 2 (block_155 → info)؛ S-07 v1 → 2 (info → info) |
| 2. سطر 308010515 في #172 | ما اتلمسش (يدوي، Q-01، 11 × 50) |
| 4. صفوف contract_items اتكتب مصدرها | 990 من 1005 |
| 4. source_2026 (مطابق للملف) | 920 من 1005؛ الباقي NULL |
| 4. consultant_source_2026 (مطابق للملف) | 916 من 1005؛ الباقي NULL |
| 4. source_2021 (مطابق للملف) | 874 من 1005؛ الباقي NULL |
| 4. consultant_source_2021 (مطابق للملف) | 793 من 1005؛ الباقي NULL |
| 5. decided_by | 72 صف اتكتب؛ الخريطة: owner 23، official 28، ai 23 |
| #4 (252042997) | 4,573,114.02 / 548,773.69 (ما اتغيرش) |
| #16 (252113059) | 700,208.40 / 84,025.00 (ما اتغيرش) |
| #74 (252065378) | 2,505,189.26 / 298,943.31 (ما اتغيرش) |
| #172 (262089911) | 1,151,528.74 / 77,084.86 (ما اتغيرش) |
| #173 (252107706) | 3,347,334.05 / 401,680.08 (ما اتغيرش) |
| أوامر اتغير إجماليها | 0 (كل الأوامر 22336 زي ما هي) |
| أسعار contract_items | ما اتغيرتش (بصمة واحدة قبل وبعد) |
