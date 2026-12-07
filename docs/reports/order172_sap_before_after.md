# أمر 262089911 (id=172) — مواد SAP قبل وبعد المستورد الجديد (P0-4)

المصدر: `materials-review-262089911-430 (1).csv` (المستند 67). الجدول اتولّد بتجربة جافة يوم 2026-12-06 09:50، والاستيراد الفعلي اتعمل بعدها، وتفاصيله تحت.

| | قبل | بعد (اللي اتخزّن) |
|---|---|---|
| عدد الصفوف | 31 | 30 |
| صف عناوين متسجل كمادة | 1 | 0 |
| الوصف فيه كود المجموعة (أعمدة مزاحة) | 21 | 0 |
| المرتجع أكبر من المصروف (تنبيه D-06 غلط) | 21 | 0 |
| التكلفة | 0.00 لكل الصفوف | NULL وبتظهر «ناقصة» (الملف مفيهوش عمود تكلفة) |

## اللي اتنفذ فعلاً (2026-12-06 12:58، بموافقة المستخدم)
- نسخة احتياطية قبل الاستيراد: `mi_pro_20261206_125828.sql`، واتجربت استعادتها بنجاح.
- الاستيراد اتعمل بالمستورد الجديد جوه transaction، وبعده اتعاد تقييم القواعد للأمر.
- **قبل:** 31 صف، منهم 21 صافيهم سالب، وتحذير D-06 واحد شغال (لـ 21 مادة)، والتكلفة 0.00.
- **بعد:** 30 صف، ومفيش ولا صافي سالب، ومفيش تحذير D-06، والتكلفة NULL في الـ 30 صف وبتظهر «ناقصة».
- المستند 67 حالته `parsed`، والملخص: «تم استخراج 30 مادة من صرفية SAP. لا يوجد عمود تكلفة في الملف.»
- اتسجل حدث في الـ audit باسم `data.sap_reimported`.

## التفاصيل (قبل = الحالة قبل الاستيراد، بعد = اللي اتخزّن فعلاً)

| الكود | الوصف قبل | الوحدة قبل | مستودع قبل | مرتجع قبل | صافي قبل | D-06 قبل | الوصف بعد | المجموعة بعد | مستودع بعد | مرتجع بعد | صافي بعد | D-06 بعد |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| code | group | description | 0 | 0 | 0 |  | — (يترفض/مش مادة) |  |  |  |  |  |
| 8321012 | 1010701001 | RMU,SF6,13.8KV,400A,CB,3WAY,NON-EXT,OTDR | 0 | 5 | -5 | ⚠ | RMU,SF6,13.8KV,400A,CB,3WAY,NON-EXT,OTDR | 1010701001 | 5 | 0 | 5 |  |
| 8321135 | 3010701001 | SWGR,SMRT RMU OD,2LBS+1CB,13.8KV,400A | 0 | 4 | -4 | ⚠ | SWGR,SMRT RMU OD,2LBS+1CB,13.8KV,400A | 3010701001 | 4 | 0 | 4 |  |
| 8569114 | 1010602001 | TFMR,U/S,1MVA,AL,13.8KV,400/230V,6CB | 0 | 9 | -9 | ⚠ | TFMR,U/S,1MVA,AL,13.8KV,400/230V,6CB | 1010602001 | 9 | 0 | 9 |  |
| 8020201 | 1050401003 | LOCK,PAD,OPERATION,6MM,40MM,17.2MM,BRS | 0 | 32 | -32 | ⚠ | LOCK,PAD,OPERATION,6MM,40MM,17.2MM,BRS | 1050401003 | 32 | 0 | 32 |  |
| 8111005 | 1010101005 | CABLE,PWR,600V/1KV,AL,4C,70MM2,XLPE | 0 | 160 | -160 | ⚠ | CABLE,PWR,600V/1KV,AL,4C,70MM2,XLPE | 1010101005 | 160 | 0 | 160 |  |
| 8111006 | 1010101006 | CABLE,PWR,600V/1KV,AL,4C,185MM2,XLPE,UN | 0 | 380 | -380 | ⚠ | CABLE,PWR,600V/1KV,AL,4C,185MM2,XLPE,UN | 1010101006 | 380 | 0 | 380 |  |
| 8111007 | 1010101007 | CABLE,PWR,600V/1KV,AL,4C,300MM2,XLPE | 0 | 7737 | -7737 | ⚠ | CABLE,PWR,600V/1KV,AL,4C,300MM2,XLPE | 1010101007 | 7737 | 0 | 7737 |  |
| 8111011 | 8111011 | CABLE,CNTRL,750V,CU,2CORE,2.5SQMM,PVC | 0 | 0 | 0 |  | CABLE,CNTRL,750V,CU,2CORE,2.5SQMM,PVC |  | 0 | 0 | 0 |  |
| 8111101 | 8111101 | COND,BR,CU,35SQMM,7STR,SOFT DRWN | 0 | 0 | 0 |  | COND,BR,CU,35SQMM,7STR,SOFT DRWN |  | 0 | 0 | 0 |  |
| 8111102 | 1040101002 | COND,BR,CU,70SQMM,19STR,SOFT DRWN | 0 | 279 | -279 | ⚠ | COND,BR,CU,70SQMM,19STR,SOFT DRWN | 1040101002 | 279 | 0 | 279 |  |
| 8113004 | 1010102002 | CABLE,ELEC,AL,XLPE,70SQMM,3C | 0 | 81 | -81 | ⚠ | CABLE,ELEC,AL,XLPE,70SQMM,3C | 1010102002 | 81 | 0 | 81 |  |
| 8113005 | 8113005 | CABLE,PWR,15KV,CU,1C,50/16MM2,XLPLE,UARM | 0 | 0 | 0 |  | CABLE,PWR,15KV,CU,1C,50/16MM2,XLPLE,UARM |  | 0 | 0 | 0 |  |
| 8114004 | 1010102003 | CABLE,PWR,15KV,AL,3X500/35MM2,XLPE/LLDPE | 0 | 6779 | -6779 | ⚠ | CABLE,PWR,15KV,AL,3X500/35MM2,XLPE/LLDPE | 1010102003 | 6779 | 0 | 6779 |  |
| 8121008 | 1010301001 | TERMINATION KIT:CABLE,HEAT/COLD SHRINK,I | 0 | 22 | -22 | ⚠ | TERMINATION KIT:CABLE,HEAT/COLD SHRINK,I | 1010301001 | 22 | 0 | 22 |  |
| 8121009 | 1010301002 | TERM KIT,STR,1KV,4X185MM2,AL | 0 | 38 | -38 | ⚠ | TERM KIT,STR,1KV,4X185MM2,AL | 1010301002 | 38 | 0 | 38 |  |
| 8121010 | 1010301003 | TERM KIT,STR,1KV,4X300MM2,AL | 0 | 64 | -64 | ⚠ | TERM KIT,STR,1KV,4X300MM2,AL | 1010301003 | 64 | 0 | 64 |  |
| 8121037 | 8121037 | TERM KIT,RT,15KV,1X50/16MM2,CU | 0 | 0 | 0 |  | TERM KIT,RT,15KV,1X50/16MM2,CU |  | 0 | 0 | 0 |  |
| 8121040 | 1010302006 | TERM KIT,RT,15KV,3X70/16MM2,AL | 0 | 18 | -18 | ⚠ | TERM KIT,RT,15KV,3X70/16MM2,AL | 1010302006 | 18 | 0 | 18 |  |
| 8121144 | 1010302007 | TERM KIT,PM,RT,15KV,3X500/35MM2,AL,I/D | 0 | 18 | -18 | ⚠ | TERM KIT,PM,RT,15KV,3X500/35MM2,AL,I/D | 1010302007 | 18 | 0 | 18 |  |
| 8121150 | 1010202002 | SPLICE KIT:CABLE,HEAT/COLD SHRINK,STRAIG | 0 | 26 | -26 | ⚠ | SPLICE KIT:CABLE,HEAT/COLD SHRINK,STRAIG | 1010202002 | 26 | 0 | 26 |  |
| 8122008 | 8122008 | CONNECTOR,LUG,300MM2 AL,(1)M12 BLT HL | 0 | 0 | 0 |  | CONNECTOR,LUG,300MM2 AL,(1)M12 BLT HL |  | 0 | 0 | 0 |  |
| 8122012 | 8122012 | CONNECTOR,LUG,300MM2 AL/CU,(1)M10 BLT HL | 0 | 0 | 0 |  | CONNECTOR,LUG,300MM2 AL/CU,(1)M10 BLT HL |  | 0 | 0 | 0 |  |
| 8122034 | 1050301005 | CONN,ELEC,TERM,CU,70SQMM CNDCTR | 0 | 36 | -36 | ⚠ | CONN,ELEC,TERM,CU,70SQMM CNDCTR | 1050301005 | 36 | 0 | 36 |  |
| 8202030 | 8202030 | CONN,ELEC,TERM,CU STR,35SQMM CNDCTR | 0 | 0 | 0 |  | CONN,ELEC,TERM,CU STR,35SQMM CNDCTR |  | 0 | 0 | 0 |  |
| 8202053 | 1040202001 | ROD,GROUND,16 MM DIA X 1200 MM LG,COPPER | 0 | 108 | -108 | ⚠ | ROD,GROUND,16 MM DIA X 1200 MM LG,COPPER | 1040202001 | 108 | 0 | 108 |  |
| 8202054 | 8202054 | ROD,GROUND,16 MM DIA X 2400 MM LG,COPPER | 0 | 0 | 0 |  | ROD,GROUND,16 MM DIA X 2400 MM LG,COPPER |  | 0 | 0 | 0 |  |
| 8202098 | 8202098 | CLAMP,GRD,BRZ,35-70SQMM CU,16MM DIA CWLD | 0 | 0 | 0 |  | CLAMP,GRD,BRZ,35-70SQMM CU,16MM DIA CWLD |  | 0 | 0 | 0 |  |
| 8202189 | 1049902001 | CONNECTOR,GRNDG,C,CU,100-125SQMMCU | 0 | 108 | -108 | ⚠ | CONNECTOR,GRNDG,C,CU,100-125SQMMCU | 1049902001 | 108 | 0 | 108 |  |
| 8312027 | 1010401001 | PILLAR,STL,400A,5WAY,W/O BASE,BEIGE | 0 | 32 | -32 | ⚠ | PILLAR,STL,400A,5WAY,W/O BASE,BEIGE | 1010401001 | 32 | 0 | 32 |  |
| 7110090 | 3019907001 | 13.8 KV,CPT SET FOR SRMU AS APS 220VAC | 0 | 4 | -4 | ⚠ | 13.8 KV,CPT SET FOR SRMU AS APS 220VAC | 3019907001 | 4 | 0 | 4 |  |
