# Migration 037 — سعر الاستشاري نسبة من سعر المقاول (2021 = 12 %، 2026 بدون سطر = 8 %) + أسعار 2021 المزاحة

- القاعدة: `mipro_catfix_live_copy` — الوضع: **dry-run (اتطبق واتقاس واترجع بالكامل)** — 2026-12-09 05:13
- المرجع: `docs/audit_102000003_prices_2026-12-09.md` + قرارات المالك 2026-12-09 («سعر الاستشاري نسبة بتتحسب على سعر المقاول»؛ 2026 بدون سطر = 8 %).
- القاعدة لكل سنة: 2021 = Cnslt21 = 12 % بالظبط من PriceList212 على الـ 788 بند (عمود H = F/G في الشيت)، والبند اللي مش فيها = 12 % × سعر المقاول 2021. 2026 = «عقد الأستشاري» قائمة لكل بند (0.4-8 %، من غير نسبة منصوص عليها)، والبند اللي ملوش سطر = 8 % × سعر المقاول 2026 (قرار المالك)، وبنود النسبة (%) استشاريها = سعر المقاول زي القائمة.
- حالة القاعدة قبل التشغيل: قبل 037

## أوامر العمل (قبل ← بعد)

| الأمر | الرقم | السنة | الحالة | سطور اتسعّرت | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد | الفرق |
|---:|---|---|---|---:|---:|---:|---:|---:|---:|
| 16 | 252113059 | 2021 | review | 0 | 302,521.90 | 302,521.90 | 35,828.98 | 35,828.98 | +0.00 / +0.00 |
| 74 | 252065378 | 2021 | review | 0 | 2,576,651.26 | 2,576,651.26 | 307,523.85 | 307,523.85 | +0.00 / +0.00 |
| 172 | 262089911 | 2026 | review | 1 | 1,158,151.74 | 1,158,151.74 | 78,690.86 | 77,080.86 | +0.00 / -1610.00 |
| 173 | 252107706 | 2021 | review | 0 | 2,146,587.40 | 2,146,587.40 | 256,502.05 | 256,502.05 | +0.00 / +0.00 |

| الأمر | السطر | البند | المقاول قبل ← بعد | الاستشاري قبل ← بعد |
|---:|---:|---|---|---|
| 172 | 3226 | 102000002 | 35.00 ← 35.00 | 35.00 ← 2.80 |

- أوامر ما اتلمستش (معتمدة / بنسخة / بشهادة / سنة مش معروفة): مفيش.
- كل الأوامر التانية: الإجماليات زي ما هي (اتقاست قبل وبعد).

## الخانات اللي اتغيرت (118)

| صف | كود 2026 | كود 2021 | الحقل | قبل | بعد | المصدر |
|---:|---|---|---|---:|---:|---|
| 795 | 603000024 | 603000021 | price_2021 | 122.00 | 1,069.00 | PriceList212.csv record 744 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 1069 · 2021_عقد الكهرباء.xlsx Sheet1!K743 = 1069 |
| 640 | 401000020 | 401000017 | price_2021 | 467.00 | 968.00 | PriceList212.csv record 612 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 968 · 2021_عقد الكهرباء.xlsx Sheet1!K611 = 968 |
| 640 | 401000020 | 401000017 | consultant_price_2021 | NULL | 116.1600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 968 |
| 640 | 401000020 | 401000017 | consultant_price | 1,079.00 | 86.32 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 1079 |
| 641 | 401000021 | 401000018 | price_2021 | 479.00 | 1,757.00 | PriceList212.csv record 613 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 1757 · 2021_عقد الكهرباء.xlsx Sheet1!K612 = 1757 |
| 641 | 401000021 | 401000018 | consultant_price_2021 | NULL | 210.8400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 1757 |
| 641 | 401000021 | 401000018 | consultant_price | 1,959.00 | 156.72 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 1959 |
| 642 | 401000022 | 401000019 | price_2021 | 120.00 | 731.00 | PriceList212.csv record 614 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 731 · 2021_عقد الكهرباء.xlsx Sheet1!K613 = 731 |
| 642 | 401000022 | 401000019 | consultant_price_2021 | 14.4000 | 87.7200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 731 — القديم كان 12 % من السعر المزاح 120 |
| 642 | 401000022 | 401000019 | consultant_price | 815.00 | 65.20 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 815 |
| 643 | 401000023 | 401000020 | price_2021 | 474.00 | 467.00 | PriceList212.csv record 615 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 467 · 2021_عقد الكهرباء.xlsx Sheet1!K614 = 467 |
| 643 | 401000023 | 401000020 | consultant_price_2021 | NULL | 56.0400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 467 |
| 643 | 401000023 | 401000020 | consultant_price | 521.00 | 41.68 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 521 |
| 644 | 401000024 | 401000021 | price_2021 | 1,021.00 | 479.00 | PriceList212.csv record 616 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 479 · 2021_عقد الكهرباء.xlsx Sheet1!K615 = 479 |
| 644 | 401000024 | 401000021 | consultant_price_2021 | NULL | 57.4800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 479 |
| 644 | 401000024 | 401000021 | consultant_price | 534.00 | 42.72 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 534 |
| 423 | 306010005 | 306010004 | price_2021 | 112.00 | 86.00 | PriceList212.csv record 413 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 86 · 2021_عقد الكهرباء.xlsx Sheet1!K412 = 86 |
| 628 | 401000008 | 401000023 | price_2021 | 66.00 | 474.00 | PriceList212.csv record 618 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 474 · 2021_عقد الكهرباء.xlsx Sheet1!K617 = 474 |
| 628 | 401000008 | 401000023 | consultant_price_2021 | 7.9200 | 56.8800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 474 — القديم كان 12 % من السعر المزاح 66 |
| 629 | 401000009 | 401000024 | price_2021 | 42.00 | 1,021.00 | PriceList212.csv record 619 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 1021 · 2021_عقد الكهرباء.xlsx Sheet1!K618 = 1021 |
| 629 | 401000009 | 401000024 | consultant_price_2021 | 5.0400 | 122.5200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 1021 — القديم كان 12 % من السعر المزاح 42 |
| 630 | 401000010 | 401000007 | price_2021 | 40.00 | 162.00 | PriceList212.csv record 602 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 162 · 2021_عقد الكهرباء.xlsx Sheet1!K601 = 162 |
| 630 | 401000010 | 401000007 | consultant_price_2021 | 4.8000 | 19.4400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 162 — القديم كان 12 % من السعر المزاح 40 |
| 634 | 401000014 | 401000011 | price_2021 | 627.00 | 24.00 | PriceList212.csv record 606 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 24 · 2021_عقد الكهرباء.xlsx Sheet1!K605 = 24 |
| 634 | 401000014 | 401000011 | consultant_price_2021 | 75.2400 | 2.8800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 24 — القديم كان 12 % من السعر المزاح 627 |
| 635 | 401000015 | 401000012 | price_2021 | 297.00 | 44.00 | PriceList212.csv record 607 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 44 · 2021_عقد الكهرباء.xlsx Sheet1!K606 = 44 |
| 635 | 401000015 | 401000012 | consultant_price_2021 | 35.6400 | 5.2800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 44 — القديم كان 12 % من السعر المزاح 297 |
| 639 | 401000019 | 401000016 | price_2021 | 731.00 | 59.00 | PriceList212.csv record 611 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 59 · 2021_عقد الكهرباء.xlsx Sheet1!K610 = 59 |
| 779 | 603000008 | 603000005 | price_2021 | 114.00 | 334.00 | PriceList212.csv record 728 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 334 · 2021_عقد الكهرباء.xlsx Sheet1!K727 = 334 |
| 779 | 603000008 | 603000005 | consultant_price_2021 | 13.6800 | 40.0800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 334 — القديم كان 12 % من السعر المزاح 114 |
| 784 | 603000013 | 603000010 | price_2021 | 203.00 | 1,214.00 | PriceList212.csv record 733 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 1214 · 2021_عقد الكهرباء.xlsx Sheet1!K732 = 1214 |
| 801 | 603000030 | 603000027 | price_2021 | 237.00 | 31.00 | PriceList212.csv record 750 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 31 · 2021_عقد الكهرباء.xlsx Sheet1!K749 = 31 |
| 802 | 603000031 | 603000028 | price_2021 | 58.00 | 45.00 | PriceList212.csv record 751 (fgetcsv count, header = 1), «إدارة كهرباء جدة» = 45 · 2021_عقد الكهرباء.xlsx Sheet1!K750 = 45 |
| 16 | 101000001 | 101000001 | consultant_price_2021 | NULL | 183.2400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 1527 |
| 16 | 101000001 | 101000001 | consultant_price | 1,690.00 | 135.20 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 1690 |
| 17 | 101000002 | 101000002 | consultant_price_2021 | NULL | 75.4800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 629 |
| 17 | 101000002 | 101000002 | consultant_price | 700.00 | 56.00 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 700 |
| 18 | 102000001 | 102000001 | consultant_price_2021 | NULL | 14.4000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 120 |
| 18 | 102000001 | 102000001 | consultant_price | 137.00 | 10.96 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 137 |
| 19 | 102000002 | 102000002 | consultant_price_2021 | NULL | 3.6000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 30 |
| 19 | 102000002 | 102000002 | consultant_price | 35.00 | 2.80 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 35 |
| 20 | 102000003 | 102000003 | consultant_price_2021 | NULL | 4.8000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 40 |
| 20 | 102000003 | 102000003 | consultant_price | 46.00 | 3.68 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 46 |
| 21 | 102000004 | 102000004 | consultant_price_2021 | NULL | 60.0000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 500 |
| 21 | 102000004 | 102000004 | consultant_price | 556.00 | 44.48 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 556 |
| 22 | 102000005 | 102000005 | consultant_price_2021 | NULL | 6.0000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 50 |
| 22 | 102000005 | 102000005 | consultant_price | 59.00 | 4.72 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 59 |
| 23 | 102000006 | 102000006 | consultant_price_2021 | NULL | 3.6000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 30 |
| 23 | 102000006 | 102000006 | consultant_price | 35.00 | 2.80 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 35 |
| 183 | 205020207 | 205020207 | consultant_price_2021 | NULL | 142.5600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 1188 |
| 234 | 206000020 | 206000020 | consultant_price_2021 | NULL | 54.4800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 454 |
| 235 | 206000021 | 206000021 | consultant_price_2021 | NULL | 45.6000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 380 |
| 236 | 206000022 | 206000022 | consultant_price_2021 | NULL | 1.9200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 16 |
| 237 | 206000023 | 206000023 | consultant_price_2021 | NULL | 2.5200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 21 |
| 365 | 304040103 | 304040103 | consultant_price_2021 | NULL | 1.6800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 14 |
| 366 | 304040104 | 304040104 | consultant_price_2021 | NULL | 2.1600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 18 |
| 438 | 306020014 | 306020014 | consultant_price_2021 | NULL | 10.2000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 85 |
| 486 | 308010512 | 309010512 | consultant_price_2021 | NULL | 9.3600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 78 |
| 538 | 308020902 | 309020902 | consultant_price_2021 | NULL | 16.0800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 134 |
| 539 | 308020903 | 309020902 | consultant_price_2021 | NULL | 16.0800 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 134 |
| 541 | 308020905 | 309020903 | consultant_price_2021 | NULL | 24.6000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 205 |
| 543 | 308020907 | 309020905 | consultant_price_2021 | NULL | 28.3200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 236 |
| 544 | 308020908 | 309020906 | consultant_price_2021 | NULL | 14.0400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 117 |
| 591 | 310000013 | 311000013 | consultant_price_2021 | NULL | 30.9600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 258 |
| 594 | 310000016 | 311000015 | consultant_price_2021 | NULL | 48.9600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 408 |
| 595 | 310000017 | 311000015 | consultant_price_2021 | NULL | 48.9600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 408 |
| 596 | 310000018 | 311000029 | consultant_price_2021 | NULL | 14.6400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 122 |
| 597 | 310000019 | 311000029 | consultant_price_2021 | NULL | 14.6400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 122 |
| 608 | 310000030 | 311000020 | consultant_price_2021 | NULL | 476.0400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 3967 |
| 609 | 310000031 | 311000021 | consultant_price_2021 | NULL | 216.2400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 1802 |
| 622 | 401000002 | 401000001 | consultant_price_2021 | NULL | 44.0400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 367 |
| 622 | 401000002 | 401000001 | consultant_price | 409.00 | 32.72 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 409 |
| 623 | 401000003 | 401000002 | consultant_price_2021 | NULL | 107.5200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 896 |
| 623 | 401000003 | 401000002 | consultant_price | 999.00 | 79.92 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 999 |
| 624 | 401000004 | 401000003 | consultant_price_2021 | NULL | 0.8400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 7 |
| 624 | 401000004 | 401000003 | consultant_price | 9.00 | 0.72 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 9 |
| 625 | 401000005 | 401000004 | consultant_price_2021 | NULL | 24.1200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 201 |
| 625 | 401000005 | 401000004 | consultant_price | 224.00 | 17.92 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 224 |
| 626 | 401000006 | 401000005 | consultant_price_2021 | NULL | 30.0000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 250 |
| 627 | 401000007 | 401000006 | consultant_price_2021 | NULL | 25.3200 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 211 |
| 716 | 505010004 | 505010004 | consultant_price_2021 | NULL | 15.8400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 132 |
| 718 | 505020001 | 505020001 | consultant_price_2021 | NULL | 3.8400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 32 |
| 719 | 505020002 | 505020002 | consultant_price_2021 | NULL | 3.3600 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 28 |
| 725 | 506000006 | 506000006 | consultant_price_2021 | NULL | 2.4000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 20 |
| 726 | 506000007 | 506000007 | consultant_price_2021 | NULL | 11.6400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 97 |
| 728 | 506000009 | 506000009 | consultant_price_2021 | NULL | 10.8000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 90 |
| 729 | 506000010 | 506000010 | consultant_price_2021 | NULL | 6.0000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 50 |
| 730 | 506000011 | 506000011 | consultant_price_2021 | NULL | 15.2400 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 127 |
| 768 | 602000008 | 602000008 | consultant_price_2021 | NULL | 96.0000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 800 |
| 769 | 602000009 | 602000009 | consultant_price_2021 | NULL | 48.0000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 400 |
| 928 | 801000001 | 801000001 | consultant_price_2021 | NULL | 0.0240 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 0.2 |
| 929 | 801000002 | 801000002 | consultant_price_2021 | NULL | 0.0300 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 0.25 |
| 930 | 801000003 | 801000003 | consultant_price_2021 | NULL | 0.0360 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 0.3 |
| 931 | 801000004 | 801000004 | consultant_price_2021 | NULL | 0.0300 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 0.25 |
| 935 | 900000001 | 900000001 | consultant_price_2021 | NULL | 1,081.8000 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 9015 |
| 935 | 900000001 | 900000001 | consultant_price | 9,988.00 | 799.04 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 9988 |
| 1856 | 307010005 | 307010005 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1857 | 307010001 | 307010001 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1858 | 307010002 | 307010002 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1859 | 307010003 | 307010003 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1860 | 307010004 | 307010004 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1861 | 307020001 | 307020001 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1862 | 307020002 | 307020002 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1863 | 307020003 | 307020003 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1864 | 307020004 | 307020004 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1865 | 307040001 | 307040001 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1866 | 307040002 | 307040002 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1867 | 307040003 | 307040003 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1868 | 307050001 | 307050001 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1869 | 307050002 | 307050002 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1870 | 307050003 | 307050003 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1871 | 307030001 | 307030001 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1872 | 307030002 | 307030002 | consultant_price_2021 | NULL | 0.0000 | owner rule 2026-12-09: no supervision % on lab items; official form #N/A = 0 |
| 1923 | 21/901210000 | 901210000 | consultant_price_2021 | NULL | 2.5500 | derived: 12% × contractor 2021 (owner rule; Cnslt21 = 12% on all 788 rows) × 21.25 |
| 645 | 401000025 |  | consultant_price | 521.00 | 41.68 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 521 |
| 665 | 404000001 |  | consultant_price | 5,281.00 | 422.48 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 5281 |
| 666 | 404000002 |  | consultant_price | 4,150.00 | 332.00 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 4150 |
| 667 | 404000003 |  | consultant_price | 3,083.00 | 246.64 | derived: 8% × contractor 2026 (owner decision 2026-12-09: the dominant rate in the 2026 consultant list) × 3083 |

- متصحح من قبل: 795 consultant_price_2021، 423 consultant_price_2021، 639 consultant_price_2021، 784 consultant_price_2021، 801 consultant_price_2021، 802 consultant_price_2021.

- `docs/audits/2021_catalog_exceptions.csv` (ما اتعدلش): صفوف `price_2021_unclear` للكتالوج 795، 640، 641، 642، 643، 644، 423، 628، 629، 630، 634، 635، 639، 779، 784، 801، 802 اتحسمت هنا (PriceList212.csv + ملف عقد 2021، الاتنين متطابقين مع القيمة). صف 423 (306010005 «بعرض أكبر من 1 متر») = كود 2021 306010004 زي صف 422 — نفس سعر 2021 (86) للصفين.
- بنود المختبر (التعريف: تصنيف الكتالوج «اختبارات التربة والإسفلت (المختبر)»، مش بادئة 307 — 307 في 2026 فيها قواعد أكشاك/RMU): استشاري 2021 = 0 واستشاري 2026 = 0 (قرار المالك: مفيش نسبة إشراف على المختبر). 17 بند: 307010001 (2026 = 0.00)، 307010002 (2026 = 0.00)، 307010003 (2026 = 0.00)، 307010004 (2026 = 0.00)، 307010005 (2026 = 0.00)، 307020001 (2026 = 0.00)، 307020002 (2026 = 0.00)، 307020003 (2026 = 0.00)، 307020004 (2026 = 0.00)، 307030001 (2026 = 0.00)، 307030002 (2026 = 0.00)، 307040001 (2026 = 0.00)، 307040002 (2026 = 0.00)، 307040003 (2026 = 0.00)، 307050001 (2026 = 0.00)، 307050002 (2026 = 0.00)، 307050003 (2026 = 0.00).
- عقود قبل العقد الموحد 2021 (رقم العقد أقل من 4400014762، منها 4400008652 / 4400001618 / 0020841015): مفيش استشاري خالص (قرار المالك «مكنش في استشاري قبل 2021») = 0 على كل سطر وقت التسعير وفي إعادة الحساب، ومن غير D-04. أوامرها اللي عليها سطور BOQ دلوقتي: 0.
- 928-930 (801000001-3، بنود نسبة): استشاري 2026 = سعر المقاول زي بنود النسبة في القائمة الرسمية (802000001 / 301010307 / 301010308) — ما اتغيرتش.
