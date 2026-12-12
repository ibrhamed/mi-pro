# MI PRO - apply one batch of data steps (RN-048 / RN-050). Generalised from scripts\apply_phase1.ps1; the shared
# helpers (log, dump check, clone load, BackupService backup) live in scripts\lib\apply_common.ps1 (one definition).
#
# Batch 1, in order:
#   1. backup + restore test of the target DB (BackupService createBackup + verifyRestore, scripts\phase_compare.php backup)
#   2. snapshot BEFORE (scripts\phase_snapshot.php)
#   3. migration 015 (trench-row source columns + archive ext_key)
#   4. migration 016 (RN-037 link external rows, 2021 price 901210000, rules V-44 / V-45)
#   5. scripts\import_horus_review.php for order 262089911 from the reader's review file (read only, never moved;
#      its SHA-256 must be the reviewed one)
#   6. scripts\recalc_all.php --apply (orders with trench rows older than git are not recalculated - RN-059 §1; its
#      gates decide: approved / delivered orders unchanged, every change above +-30 % (contractor or consultant), above
#      50,000 SAR, or priced from a code with conflicting catalog rows has a reason from -Reasons; a failed gate rolls
#      the recalculation back - the rules re-evaluation is committed on its own - and the batch exits with its code 3 / 4)
#   7. snapshot AFTER
#   8. report docs\reports\batch1_<db>_<mode>.md (before / after, orders 172 and 74, each step, recalc gates, the stored
#      findings of 172 and 74 after the run)
#
# Batch 2 (RN-061 + the owner's decisions on order 172 only - owner scope 2026-12-07), same frame (1, 2, 7, 8 and every
# guard below: -Confirm, -BatchCommit = HEAD with clean code folders, live stopped, pre-flight dry run, PROCESSLIST /
# :8087, exit 7, the full rollback); its steps:
#   3. migration 011 re-run (site-answer rows, RN-007 / RN-008): the one answer stored on live without its BOQ row sync
#      (order 252042997 #4, Q-05, 2026-12-07 12:11 - «accept all suggested» stores the answer only; kept as is by review
#      H-2, now audited) gets its row adopted (source calc_excel -> manual, a copy archived; the 011 report lists the
#      row before / after). Money-neutral: GATE - order #4 contractor total must be 4,573,617.02 before the steps and
#      after every step (else exit 1: nothing applied before the steps / FAILED after one - full rollback on live).
#   4. migration 017 (wo_materials_archive / wo_qty_calc_rows_archive for review M12 + order 262089911 per
#      docs\reports\order172_owner_decisions_batch2_spec.md §1 - every step checks the «before» value, else nothing is
#      written; 172 must end at 1,099,961.74 / 74,293.66)
#   4b. migration 018 (owner 2026-12-07: the four test lines added to #4 on live at 12:09 are archived - «إضافة
#      اختبارية على live»; #4 goes 4,573,617.02 -> 4,573,114.02 and the money gate of #4 guards that figure from there)
#   4c. migration 019 (owner: users.disabled_at + login_throttle, the trial accounts engineer1 / reviewer1 / approver1 /
#      finance1 disabled - never deleted)
#   5. scripts\recalc_all.php --apply (same gates; a gate on 172 needs -Reasons with expected_before / expected_after)
#   -HorusFile is a batch-1 parameter only (batches 2 and 3 read no review file).
#
# Batch 8 (owner 2026-12-08), same frame, four steps, in order:
#   migration 029 (DB audit §8 steps 1-4, schema only: wo_version_items, unique wo_versions(work_order_id, version_no),
#     wo_materials.planned_qty - no order data);
#   migration 030 (archive line 307020002 that came back on 252065378 / #74 by applying the suggestion again,
#     2026-12-08 19:07:55);
#   migration 031 (owner «Not intended - archive»: the sketch push of 2026-12-08 19:22:38 on 262089911 / #172 - trench
#     rows 649 / 650 / 651 archived, the trench calculation of 172 run again);
#   migration 032 (owner «Apply all three», docs\RECON_172_2026-12-08.md: 304010201 x81, 304010203 x48, 305020407 x12
#     on #172, priced from the order's contract catalog).
#   GATE money: #74 2,576,703.26 / 307,523.85 -> 2,576,651.26 / 307,523.85 (030); #172 1,678,529.80 / 111,792.62 ->
#   1,150,702.74 / 78,135.56 (031) -> 1,157,761.74 / 78,666.86 (032: + 7,059.00 / 531.30, the sum of the three lines at
#   the catalog prices 11.00 / 0.90, 8.00 / 0.60, 482.00 / 35.80 - 032 computes and checks it itself); GATE scope: no
#   other order changes totals or status (#172 is outside the scope gate, #74 follows its money gate). The batch code
#   needs 029: apply first, then Deploy-Live (live stays stopped).
#
# Batch 9 (owner 2026-12-08 23:30 «رجّعه + صلّح القاعدة», docs\RECON_172_2026-12-08.md end), same frame, one step:
#   migration 033 (the drawing-counts save of 2026-12-08 22:04:53 on 262089911 / #172, every count 0, archived the
#   reviewed line 1157 = 305020102 x19: it comes back from wo_boq_items_archive exactly as archived; wo_drawing_counts
#   of 172 is left as is - no older counts were ever recorded). GATE money: #172 1,136,044.74 / 77,220.96 ->
#   1,157,761.74 / 78,666.86 (033: + 19 x 1,143.00 / 19 x 76.10); GATE scope: no other order changes totals or status.
#   The batch code (033 + the rule in TrenchCalcEngine::saveAndApplyDrawingCounts) must be deployed: apply first, then
#   Deploy-Live (live stays stopped).
#
# Batch 10 (owner 2026-12-09 «ليه مش بتكتب اسم الاستشاري في كل البيانات»), same frame, one step:
#   migration 034 (work_orders.consultant_name VARCHAR(120) NULL + the consultant of every order from the owner's sheet
#   «HORUS MASTER - أوامر السهلي» › «سجل الإنشاءات», committed as database\data\consultants_horus_sheet_2026-12-09.csv;
#   wo_number + type, written only into empty cells, conflicts left empty; 034 checks the sum of every contractor_total /
#   consultant_total itself). GATE money: NO totals change - #172 must end at the totals read right before the steps
#   ('before'; live 172 moves with the owner's clicks, so no fixed figure); GATE scope: no other order changes totals or
#   status. The batch code (034 + the display) must be deployed: apply first, then Deploy-Live (live stays stopped).
#
# Batch 14 (team prices, docs\team_prices_2021_decision_2026-12-09.md), same frame: migration 061 (the 2021 items cancelled
#   in 2026 marked on the catalog, no money), 062 (rules V-58 / V-59; refuses an ID taken with another title), 063 (the
#   2021 lab lines of 2026-contract orders archived with audit - refused if an order is approved / locked), 064 (the 2021 EA
#   price of 204010201 / 311000030 on their own «21/...» rows, row 141 price_2021 -> NULL, no money), recalc_all.
#   GATE money #172 1,159,951.74 / 77,084.86 -> 1,151,528.74 / 77,084.86 (063, -8,423.00); GATE scope: no other order moves.
#   Owner 2026-12-10: live #172 moved at 00:51-00:57 by clicks on the site (S-05 307020003 x1 58.00, auto-prepare S-11
#   305020201 x1 884.00 / 66.30, a drawing proposal 305020102 x19 duplicating line 1157) -> 1,182,610.74 / 78,597.06; the
#   owner: «archive the lab line and the duplicate». 063 archives 307020003 with the three named lab lines (-8,481.00 ->
#   1,174,129.74 / 78,597.06) and migration 070 (after 063) archives the duplicate drawing-proposal line 3426 (ق-ط (2),
#   -21,717.00 / -1,445.90) and the S-11 line 3422 (305020201 x1 from «two MV cable sizes», no transition-joint kit on the
#   order = no source, -884.00 / -66.30) -> 1,151,528.74 / 77,084.86 (the figure before the clicks minus 063's three lines).
# Batch 15 (after batch 14; RN-038 / 3.0B / type-A decisions from the references), same frame: migration 042 (rule V-43 in
#   the registry, no order data), 043 (the owner's certificate formulas as the source of the 78 material -> item links, no
#   new link, no money), 065 (ق-هـ: the OLAP job of #49 / #51 / #58 / #61 by scope; their consultant from the sheet on the
#   new type; the header-only rows of the other OLAP jobs (801) of those 4 numbers; in-transaction money check, no money),
#   066 (ق-ط: the tile / curb lines R-11 the trench soil does not count archived on the 8 orders #44-#63, RN-059), recalc_all.
#   GATE money per order (066): #44 -233.68, #47 -203.20, #54 -203.20, #56 -203.20, #57 -690.88, #58 -101.60, #59 -50.80,
#   #63 -386.08 (total -2,072.64 / -150.54; docs\reports\migration066_*); #172 unchanged; GATE scope: no other order moves
#   (the new header-only rows of the 4 numbers of 065, total 0, are the only rows allowed to appear).
# Batch 17 (Phase 1 engine, owner decisions D1-D5 2026-12-10 + audit 3a), same frame: migration 072 (the orders built from
#   the fixed readers / inferences derived again by the fixed engine: the sketch rows read again - no default MV cable, L.T
#   = LV, #16 = 2 MV by the owner BOQ, the drawing table governs the asphalt, «15.5M» is no protected width; the trench
#   lines follow, CP rows out of the calculation; D-16: 306010004 on #16 = owner BOQ 4,984.2; S-01 of #16 from the material
#   cards; the 7 lab / VLF lines of #16 with no certificate out of the totals (new column wo_boq_items.excluded_from_total);
#   the auto-prepare lines of a suggestion-only path archived), recalc_all. Never #74 / #172 / #173 (#173 -> batch 17b,
#   one step to the signed statement pp 5-6). GATE money: #172, #4 and #173 unchanged; every order of the set to its
#   measured figure after 072 (docs\reports\migration072_mipro_wt_p1_apply.md: #16 302,521.90 -> 700,208.40, the 19 LV
#   orders #44-#63 by the current R-04 / R-06 / R-09 / R-11 - no R-07 milling where the street class has no source (M-C,
#   blocker D-18) - e.g. #58 18,627.00 -> 19,086.00); #22696 (5540260, sketch doc 170) is in the set too: its re-read
#   row 648 loses the default MV cable (D2: 1 -> 0, the voltage is a site question), no money (553.28 / 56.16 kept);
#   GATE scope: no other order moves. Archives (measured on mipro_wt_p1): 1 D-16, 2 D3, 43 R-04..R-11 = 46.
#   Deferred to batch 17b (third review of p1, MEDIUM 3): the 5 m protected width of #173 comes from «15.5M», a road
#   width (drawing_width) - not changed in 17; 17b checks it against the signed statement pp 5-6.
# Batch 18 (order #74 = the owner's final submitted file, owner 2026-12-10 «دي اخر تعديل وهي اللي اتقدمت»; after batch 17),
#   same frame: migration 073 (#74 ONLY: its 21 trench rows = p1 of the final file with source_ref «owner_doc:<file> p1 row N»
#   - rows 8 / 10 / 19 lengths 1,985 / 802.5 / 13 -> 1,875.5 / 915 / 10, curbs 0 as p1; the engine derives R-07 306010004
#   10,629.75 -> 10,857.75 from the owner_doc classes; 306020012 x1 archived (p3 = 0); 311000016 / 311000018 32 -> 17 (p3,
#   old lines archived); a source_ref on every non-engine line (p3 S/N; 302010002 = 801 from the drawing pp 8-11, owner
#   decision «شوف الصح وطبعا المخطط», p3's 993 has no source); refuses if any other line differs from p3), recalc_all.
#   GATE money: #74 2,576,651.26 / 307,518.75 -> 2,505,189.26 / 298,943.31 (p3 2,515,365.26 - 192 x 53; the consultant is
#   p3 300,164.43 - 192 x 6.36: the lab lines carry no consultant price); #4 4,573,114.02, #172 1,151,528.74, #173
#   2,146,587.40, #16 700,208.40 unchanged; GATE scope: no other order moves (changed_orders = 1). Measured on mipro_wt_74
#   (copy of mipro_wt_p1 = live after batch 17): 073 changed=50, re-run changed=0 (CHECKSUM equal), recalc_all
#   changed_orders=0 (docs\reports\migration073_mipro_wt_74_apply.md, docs\reports\order74_vs_final_submitted_p3.md).
# Batch 19 (order #173 = the signed «بيان الأعمال المنفذة», owner / coordinator 2026-12-10: the signed statement governs 173;
#   after batch 18 = batch 17b), same frame: migration 074 (#173 ONLY: new table wo_trench_boxes (joint boxes «مربع اللحام»,
#   the official 2021 model Sheet1 rows 33-37, TrenchCalcEngine::accumulateBoxes); the 4 sketch trench rows 233-236 archived
#   (3,639 m one cable, the 5 m width read from «15.5M»), the 10 segments of p5 + its joint box added with source_ref
#   «owner_doc:<file> p5 row N / box 1»; the engine derives 301010213 912, 301010216 1,718, 301010201 19, 301010204 164.5,
#   301010301 63.36, 301010304 10.2, 306010001 2,439.15, 306010004 21,773.35, 306010003 343.6, 301010308 3,013, 306020003 35.2;
#   archived: line 3400 (306010004 x 16,739.4, the unsourced 5 m width), 3404 / 3405 (306020012 / 306020002, p6 = 0) and the 7
#   lab lines (M-1: no lab certificate in the package, 9,101.00); p3: 302010002 57 -> 129, 304010202 13,050 -> 13,262 (M-2),
#   305020102 4 -> 27, 305020402 32 -> 7, 311000016 / 311000018 16 -> 6 (M-3), 302020003 235 added; a source_ref on every
#   line), recalc_all. GATE money: #173 2,146,587.40 / 256,498.37 -> 3,347,334.05 / 401,680.08 (= p3, Σ qty x rate per line);
#   #74 2,505,189.26 / 298,943.31, #4 4,573,114.02, #16 700,208.40, #172 1,151,528.74 unchanged; GATE scope: no other order
#   moves (changed_orders = 1). Measured on mipro_wt_173 (copy of mipro_wt_74 = live after batches 17 + 18): 074 changed=44,
#   re-run changed=0 (CHECKSUM equal, 43 tables), recalc_all changed_orders=0 (docs\reports\migration074_mipro_wt_173_apply.md,
#   docs\reports\order173_vs_signed_statement.md).
# Batch 21 (two follow-ups of the order-173 review; code: the 073 / 074 citation «[المرجع: …]» kept by every resync, the
#   joint box «مربع اللحام» added / edited / archived from the excavation frame and shown in the print), same frame:
#   migration 076 (schema only: table wo_trench_boxes_archive - a box removed from the frame is archived, never deleted; no
#   order, no line, no money), recalc_all. GATE money: #173 3,347,334.05 / 401,680.08, #74 2,505,189.26 / 298,943.31, #4
#   4,573,114.02, #16 700,208.40, #172 1,151,528.74 unchanged; GATE scope: no other order moves (changed_orders = 0).
#   Measured on mipro_wt_b21 (copy of mi_pro after batch 19): 076 changed=1, re-run changed=0; recalc_all changed_orders=0.
# Batch 20 (six confirmed fixes, each on a dated owner decision; docs\reports\batch20_six_fixes.md), same frame: migration
#   075 (contract 0020841012 = PriceList212 (L-24): WO 92030727 header price_year 2021 / «العقد الموحد 2021», no BOQ line,
#   0.00 / 0.00; rules V-11 -> info (Balady permits silenced, L-10) and S-07 (P2 removed, P1 a guidance; L-09), a new version each;
#   contract_items source_2026 / consultant_source_2026 / source_2021 / consultant_source_2021 = «file > sheet > row» where
#   the stored price equals the official row, NULL elsewhere (no price changes); rules.decided_by / decided_ref from
#   RuleRegistry::DECIDED_BY; Q-01 source_hint = the isolation / energising operations (RN-030), no answer touched; #172's
#   manual 308010515 line noted «خليها 11» (owner 2026-12-10, L-09), quantity / rates / totals unchanged), recalc_all. The
#   code: CONTRACT_PRICE_YEARS, PERMIT_CHECKS_SILENCED, P2 (the Balady permit count) removed, P1 by surface kept as a
#   guidance suggestion (a manual 308010515 line is never touched), the pack order (quantities first).
#   GATE money: WO 92030727 0.00 / 0.00 -> 0.00 / 0.00 (the only declared order: no line to price); #172 1,151,528.74 /
#   77,084.86 EXACTLY; #4 4,573,114.02, #16 700,208.40, #74 2,505,189.26 / 298,943.31, #173 3,347,334.05 / 401,680.08
#   unchanged; GATE scope: no other order moves (changed_orders = 0). Measured on mipro_wt_b20 (copy of mi_pro = live after
#   batch 19): 075 changed=1065, re-run changed=0 (CHECKSUM equal), recalc_all changed_orders=0
#   (docs\reports\migration075_mipro_wt_b20_apply.md).
# Batch 22 (owner / coordinator decisions 2026-12-10, docs\CONFLICTS_LEDGER.md L-10 / L-37; docs\reports\batch22_permits_lab_decided.md;
#   after batch 20 - 075 adds rules.decided_by, without it 077 skips that part and says so), same frame: migration 077
#   (rules V-33 / V-13 / V-08B take the registry text - the Balady-permit parts silenced, V-08B warning -> info - and S-07
#   its source_ref «P1 by type / surface», a new version each; the 17 lab rows 307010001-307050003 (already
#   cancelled_in_2026 = 1 by 061) get the Contracts.xlsx confirmation on cancelled_2026_ref, read from the file (SHA-256
#   checked; refuses when the file is missing or disagrees); decided_by: V-12D / V-38 / T-04 / V-47 / S-07 -> ai «محتاج
#   تأكيد المالك», K-02 / S-13 ledger citations -> the current line; no price, no total changes), recalc_all (the code:
#   RulesEngine::PERMIT_CHECKS_SILENCED now also silences V-33's «تصاريح الحفر (بلدي)», D-13's duplicate permits and
#   D-08B). GATE money: #4 4,573,114.02 / 548,773.69, #16 700,208.40 / 84,025.00, #74 2,505,189.26 / 298,943.31, #172
#   1,151,528.74 / 77,084.86 EXACTLY, #173 3,347,334.05 / 401,680.08 unchanged; GATE scope: no other order moves
#   (changed_orders = 0). Measured on mipro_wt_b22 (copy of mi_pro after batch 21 + 075): 077 changed=27, re-run
#   changed=0; recalc_all changed_orders=0, rules_changed=19 (V-33 «بلدي» 19 -> 0)
#   (docs\reports\migration077_mipro_wt_b22_apply.md, docs\reports\recalc_batch22_mipro_wt_b22_dryrun.md).
# Batch 24 (coordinator decision 2026-12-10; docs\reports\batch24_ocr_python.md): the OCR of document #173 on #172 ran with
#   the first python on PATH (3.15, no PyMuPDF) and fell back to pdftotext (row #179, pages 2-7 empty). The code: OcrService
#   resolves Python through DrawingReader::pythonPath (a Python without PyMuPDF is skipped; none = «القارئ ناقص PyMuPDF»).
#   Same frame: migration 079 (wo_ocr_results #179 archived in full into wo_ocr_results_archive - created by 079 - then
#   document #173 read again by OcrService::readDocument into row #179 in place; only that row; the deleted documents
#   59-67 never read; its own gates: engine 'pymupdf', every order's totals unchanged, #172 exactly, V-48 on #172 the same
#   after a rules re-evaluation; needs storage\uploads\wo_172 and a Python with PyMuPDF, else refused before any write),
#   recalc_all. GATE money: #172 1,151,528.74 / 77,084.86 EXACTLY; GATE scope: no other order moves (changed_orders = 0).
#   Measured on mipro_wt_b24b (copy of mi_pro after batch 22): 079 dry-run / apply changed=1, re-run changed=0 (CHECKSUM
#   equal); recalc_all changed_orders=0, rules_changed=0 (docs\reports\migration079_mipro_wt_b24b_apply.md,
#   docs\reports\recalc_batch24_mipro_wt_b24b_dryrun.md; batch 25 L8: the reference named a report that never existed).
# Batch 26 (owner 2026-12-10 «أيوه، يمشي عليه», relayed by the coordinator; docs\order4_exam_vs_submitted_p3_2026-12-10.md,
#   docs\reports\order4_submitted_statement.md): order #4 (252042997) = the submitted statement «252042997 اخر تعديل لمخطط
#   الرياض.pdf» p3 WITHOUT the 7 D lines (no document: 53,720.00 / 6,446.40), the joints 23 straight on 305020102 + 1
#   transition on 305020201, the lengths of p1. Migration 081 (#4 only; idempotent; refuses a locked #4 / any line, trench
#   row or box it does not expect): the 10 p1 segments + the 2 p1 joint boxes with owner_doc source_ref -> the engine
#   derives every excavation / reinstatement / milling line (306010004 = 57,336, 301010213 = 7,670.5, ...); the calc_excel
#   lines and the Q-05 row (306010004 x 44,155.8) archived, 301010101 x1 / 301010204 x1 archived (not on p3), the Q-05
#   answer 44,155.8 -> 57,336 (old value archived); 304010202 8,919 / 305020102 23 (old lines archived, review inherited),
#   lab from the certificate (package p28: 70 / 10 / 10 / 10 / 10 / 3), 302010002 90, 302020002 77, 305020201 1,
#   305020402 14, 308020101 / 309020101 / 310020001 2 added with source_ref; its own gates: #4 = 6,173,404.77 / 739,076.25
#   EXACTLY, the line sum = the header, every line = p3 minus D, every other order unchanged), recalc_all. GATE money: #4
#   4,573,114.02 / 548,773.69 -> 6,173,404.77 / 739,076.25 by migration 081 (reason «قرار المالك 2026-12-10: البيان المقدَّم
#   ص3 من غير D»); #74 / #172 / #173 / #16 unchanged; GATE scope: no other order moves. Measured on mipro_wt_o4c (copy of
#   mi_pro after batch 24, the code with batch 25 f1b4a1d2 merged): 081 dry-run (45 tables unchanged) / apply changed=50,
#   re-run changed=0 (CHECKSUM equal); recalc_all changed_orders=0 before and after 081 (docs\reports\migration081_mipro_wt_o4c_apply.md,
#   docs\reports\recalc_batch26_mipro_wt_o4c_apply.md; before the merge: the same on mipro_wt_o4b).
# Batch 27 (the owner's guide v2, docs\drawing_symbols_guide_v2_2026-12-10.md, report docs\reports\batch27_guide_v2.md):
#   migration 082 = order #46 (262027502) ONLY re-derived by the engine with the guide p3 check 1 (surface split): the
#   drawing table of doc #6 (read by the drawing reader; PDF SHA-256 checked) أسفلت 32 + صبة 3 = 35 = the marks
#   3.5AS + 31.0AS + 0.5AS -> the asphalt row 32 m (updated in place) + a CONC row 3 m (earth excavation + 301010308 +
#   306020009, no milling, no asphalt reinstatement); the engine re-syncs #46 (changed lines archived, never deleted);
#   rules V-60 (CP >= 100 m warning), V-61 (more than 3 joint boxes) and S-14 (S.L.D box item, suggestion only)
#   registered. Refuses a locked #46, another PDF, a table that is not 32 / 3 / 1, or a trench row it does not expect;
#   its own gates: #46 exactly, the line sum = the header, every other order unchanged. Then recalc_all. GATE money: #46
#   5,292.80 / 338.56 -> 5,603.45 / 371.29 by migration 082 (reason «دليل المالك v2 ص3 ضابط 1»); #4 / #74 / #172 / #173
#   / #16 unchanged; GATE scope: no other order moves. Measured on mipro_wt_b27 (copy of mi_pro 2026-12-10, batch 26 not
#   applied there): 082 dry-run / apply changed=5, re-run changed=0; recalc_all after 082 changed_orders=0, rules_changed=1
#   (#173: V-60 CP 822 m).
# Batch 27b (after batch 27; review of 22795da4, report docs\reports\batch27_guide_v2.md section 27b): migration 084 =
#   rule V-23 version 2 (the drawing table «تمديد» source, docs\drawing_symbols_guide_v2:55; blocks only from the saved
#   reading of the order's ONE active drawing, a V-23 decision older than v2 does not silence it), rules / rule_versions /
#   decided_by only. Then recalc_all. (The «move a drawing onto an order with trench rows» rule - the user chooses
#   «استبدال» / «إضافة مسار جديد» - is code only, no migration; the former migration 087 is superseded and archived under
#   database\migrations\_archive.) No money: every order unchanged (#46 stays 5,603.45 / 371.29, #16 700,208.40 /
#   84,025.00; GATE scope = all).
# @@BATCH-28-BEGIN (header)
# Batch 28 (coordinator 2026-12-10, docs\catalog_v3_and_trench_calc_check_2026-12-10.md; branch wip-order-redesign): the
#   owner's catalog v3 «mi_pro_2021_2026_3.html» 20-region prices as a READ-ONLY reference. Migration 083 (new table
#   ref_region_prices + 34,160 rows from database\migrations\data\083_region_prices_v3.csv, file hash checked, source
#   «ملف المالك v3»; the 2026 contractor price per region by item_code (920 items) and the 2021 consultant price per region
#   by the 2021 code (788 codes); region 1 جدة = the catalog price 920/920 and 788/788, listed in its report, never written
#   to contract_items; idempotent: re-run changed=0), recalc_all (changed_orders = 0 expected: nothing reads the table for
#   pricing - only the /catalog comparison column and the 20-region table). GATE money: #4 / #74 / #172 / #173 unchanged;
#   GATE scope: no other order moves. Measured on mipro_wt_redesign (copy of mi_pro 2026-12-10 17:52, after batch 26):
#   083 dry-run (no table, nothing written) / apply changed=34160 / re-run changed=0.
# @@BATCH-28-END
# @@BATCH-29-BEGIN (header)
# Batch 29 (foundation closeout, docs\foundation_closeout_2026-12-10.md; branch wip-b29-closeout; coordinator 2026-12-10 on
#   the owner's delegation for b-1..b-10): migration 085 (archive #22696 = wo 5540260, the digits of a UUID-like file name,
#   soft delete + audit, refused if approved / locked or another number; orders stored «ready» with 0 counted BOQ lines
#   -> «review» with a status log + audit row each: #6 / #8 / #9 / #17), migration 086 (b-5: K-06 official = guide v2 p3
#   control 1, G-03 decided_by engineering (stays a block; rules.decided_by ENUM + 'engineering'), V-22 block ->
#   warning, V-42 decided_by owner B-007 2026-12-08 (stays a block), a new rule version each; V-23 untouched), recalc_all (changed_orders = 0 expected: the engine fixes of the batch
#   move no money - V-25 decision, D-09 counted once, verify-all with a source only, the intake guard, «ready» refused on an
#   empty statement, «مستني المستندات», D-18 per-segment request, auto-source confirm, 2021 earthing suggestion, 155 order).
#   GATE money: #4 / #16 / #46 / #74 / #172 / #173 unchanged; GATE scope: no other order's totals move, and the status of
#   #6 / #8 / #9 / #17 is followed by 085's own gate (ready -> review). Measured on mipro_wt_b29 (copy of mi_pro 2026-12-10).
#   Review of 87a615f7: 085 checks #22696 inside its transaction (FOR UPDATE) and refuses with no admin user; recalc_all
#   reports the lines the engine confirmed from their source (auto_confirmed=0 on mipro_wt_b29; rules_changed=57 = the
#   plain D-03 / D-18 texts).
# @@BATCH-29-END
# @@BATCH-30-BEGIN (header)
# Batch 30 (coordinator 2026-12-11; branch wip-b30-bundle-split): a bundle PDF is split into typed sections. Migration 087 =
#   SCHEMA ONLY (wo_documents.doc_type + warehouse / lab_cert / permit / photos / form155 / checklist appended,
#   parse_status + 'split', columns parent_doc_id (+ index) / page_from / page_to / kind_confidence / kind_why, all NULL);
#   no document is split by the batch (only a NEW upload or the employee's «أعد التقسيم»), every existing document keeps
#   parent_doc_id NULL so OcrService::listByOrder reads what it read before. Its own gates: the wo_documents rows and every
#   order's totals / status unchanged. Then recalc_all (changed_orders = 0 expected; the «ليه مفيش بنود» card is display
#   only). GATE money: #4 / #16 / #46 / #74 / #172 / #173 unchanged; GATE scope: no other order moves.
# @@BATCH-30-END
# @@BATCH-31-BEGIN
# Batch 31 (coordinator 2026-12-11, docs\design_A2_C_D_exit_test_2026-12-11.md; branch wip-b31-a2-d-c; measurement
#   docs\reports\batch31_measure_mi_pro.md): NO migration - the engine only (A2 the package material list per row, D the
#   table printed under a scanned sketch is the base with V-62 / V-63, C the cable count of a segment from its mark only;
#   D / C act on a NEW reading only: a new upload / resplit / the employee's re-read - no stored trench row is rewritten).
#   recalc_all only. Measured on mipro_b31_measure (a read-only mysqldump of live, 22,335 orders / 14,129,557.99):
#   base 3a974766 and branch both changed_orders = 0; the branch re-evaluates the rules of ONE order, #21772 262003121
#   (0.00 / 0.00, notes only: its material list now read per row gives 8111006 = 52 m / 8111007 = 186 m as-built, so
#   V-42 asks for 304010101 / 304010102 on its empty statement). GATE money: #4 / #16 / #46 / #74 / #172 / #173 unchanged,
#   and #21772 stays 0.00 / 0.00 (the one measured order, notes only); GATE scope: no other order moves.
# @@BATCH-31-END
# @@BATCH-37-BEGIN
# Batch 37 (coordinator 2026-12-12, docs\reports\exit_test_gaps_analysis_2026-12-12.md): suggestions only.
#   migration 091 (one proposed link row 8372001 -> 309010503, price year 2021) and 092 (the S-04 suggestions "items by
#   work type" switched off: rules row S-04 is_active = 0, a new rule version; on again from /admin/rules), then recalc_all.
#   The engine changes of the batch (MV evidence for the SP joint card, no lab item from history, the cabinet install
#   card, "read the certificate again") only change suggestion cards. No order is expected to move: there is no
#   docs\reports\batch37_expected_moves.json, so the snapshot gate fails on any move (scripts\lib\gates.ps1).
#   GATE money: #4 / #16 / #46 / #74 / #172 / #173 / #21772 = the figures read before the steps; GATE scope: no other
#   order's totals / status move (#172's status included); GATE readiness: no order's readiness moves.
# @@BATCH-37-END
# @@BATCH-34-BEGIN
# Batch 34 (coordinator 2026-12-11, docs\design_G5_G6_cable_count_2026-12-11_ultra-side.md + its decisions 7-a; branch
#   wip-b34): NO migration - the engine only: the scanned table reader gives the three extension cells (one computed from
#   the other two, "calc-"), R-G5 (Sum inside-the-trench = Sum dug + pull +-0.5 m => one LV cable, else one question per row,
#   answered in the trench table = source user; V-64 warning, registered in RuleRegistry), G6 (table vs marks per surface,
#   column 2 from the marks, two copies of a drawing: the copy that agrees with its marks), sketch tile rows without a tile
#   width of their own (= the trench width, the official model). All of it acts on a NEW sketch reading only: no stored
#   trench row is rewritten, V-64 fires only on rows that carry its question / answer / rule note (none on live today).
#   recalc_all only. Measured on a golden clone (docs\reports\batch34_measure_golden.md): base fb8ecf31 vs branch.
#   GATE money: #4 / #16 / #46 / #74 / #172 / #173 / #21772 at the live values (no order's money moves); GATE scope: no
#   other order's totals / status move (#172's status included, as batch 33); GATE readiness (batch 34, review MEDIUM 6):
#   a move is allowed only as $readyExpected34 names it - id, exact before -> after, measured on a copy of mi_pro (an empty
#   placeholder until the owner approves that copy = no move allowed); each one listed by name; any other move, another
#   value, or an expected move that did not happen fails the batch.
# @@BATCH-34-END
# @@BATCH-33-BEGIN
# Batch 33 (coordinator 2026-12-11, docs\design_b33_2026-12-11.md; branch wip-b33): NO migration - S-04 follows the order's
#   cabinet kind (isFiberPillar; suggestions only, tier C, never staged), the merge of wip-b29-tools-check (41b40bc0: «أكّد الكل»
#   leaves «استنتاج تلقائي» lines, DashboardRepository::blockingErrorSql = the one blocking-error definition - read side
#   only), the dashboard label «الأخطاء الحرجة», the test runner counting FAIL lines. recalc_all only. Measured on a golden
#   clone (mipro_golden + the pending steps): recalc_all --dry-run base 1c56bfd9 and branch both changed_orders = 0, and the
#   branch recalc after the base one changes rules 0 / readiness 0 / totals 0 / status 0 (docs\reports\batch33_measure_golden.md).
#   GATE money: #4 / #16 / #46 / #74 / #172 / #173 / #21772 at the live values after batch 32; GATE scope: no other order's
#   totals / status move; GATE readiness (batch 33): NO order's readiness moves (any move fails the batch).
# @@BATCH-33-END
# @@BATCH-32-BEGIN
# Batch 32 (coordinator 2026-12-11, docs\design_b32_exit_round2_gaps_2026-12-11.md; branch wip-b32): exit test round 2 on
#   #21772 262003121 + board item 5 (warehouse reconciliation, SAP optional). Migration 088 (titles of V-21 / V-22 / S-01
#   «مواد الأمر», title only) and 089 (the rules rows of V-59 (L-21) / V-33 (G2) = the registry, a new rule version each),
#   both rules text only with their own money gates; then recalc_all. The engine: G1 a stale sketch section is read again
#   from its own file (resplit / «حدّد النوع» / prepare only - recalc_all reads nothing), G2 a missing SAP file is the D-02B
#   information line only (penalty 0, never «ناقص قبل 155» in V-33), G3 S1-DRAWING with a sketch asks for the counts.
#   GATE money: #4 / #16 / #46 / #74 / #172 / #173 unchanged and #21772 at 2586.00 / 310.32 (live after exit-test round 2); GATE scope: no other order's totals /
#   status move. GATE readiness (batch 32 only): an order moves only if it carried D-02B before the steps, and then to
#   min(100, before + 10), or + 14 when its V-33 named the SAP disbursement only (the V-33 penalty 4 goes with it); every
#   other order's readiness is unchanged. Measured on a golden clone (mipro_golden + the pending steps): 64 orders move
#   (40 x +10, 24 x +14), money 0.
# @@BATCH-32-END
# Batch 7 (owner 2026-12-08), same frame, two steps. Step 2 = migration 028: archive again the two lines «auto prepare»
#   re-added to order 252065378 / #74 on live 2026-12-08 16:24:52 (owner: «مش أنا — أرشفهم»); GATE money #74
#   2,577,353.26 / 307,601.85 -> 2,576,651.26 / 307,523.85 (028); #74 follows its money gate in the scope gate.
# Step 1 (rule R2: an LV termination counts at a connected end only):
#   migration 027 (the rules registry text of K-02 / K-08 / V-24 only - no order data, no money). GATE money: 172 stays
#   1,150,702.74 / 78,135.56 (no step changes it); GATE scope: no other order changes totals or status.
#
# Batch 6 (owner 2026-12-08), same frame, one step: migration 026 (order 262089911, the as-built drawing quantities:
#   304010102 7737 -> 8192, 304010101 540 -> 1036, 305010302 62 -> 64). GATE money: 172 = 1,140,547.74 / 77,378.56 ->
#   1,150,702.74 / 78,135.56; GATE scope: no other order changes totals or status.
#
# Batch 5 (B-007, owner 2026-12-08), same frame, one step: migration 025 (order 262089911: add 307020105 x9 and
#   308010101 x32, 102000002 54 -> 50, archive the two unreferenced lab lines; rule V-42 registered). GATE money: 172 =
#   1,099,215.74 / 74,248.06 -> 1,140,222.74 / 77,358.56; GATE scope: no other order changes totals or status.
#
# Batch 4 (owner 2026-12-08), same frame: migration 024 (archive the 6 BOQ rows + 3 site answers the owner added while
#   trying the site, clear the link confirmations) then 023 again (link statuses from the seed file). GATE money: 4 =
#   4,579,686.02 / 549,548.19 -> 4,573,114.02 / 548,773.69; 172 unchanged at 1,099,215.74 / 74,248.06. GATE scope.
#
# Batch 3 (owner 2026-12-07), same frame, two steps: migration 020 (site questions Q-12 / Q-12B + the owner's answers
#   9 / 32 on order 262089911) and migration 021 (archive the two lines added to order 252065378 / #74 on live that the
#   owner did not mean to add). GATE money: 172 = 1,099,961.74 / 74,293.66 -> 1,099,215.74 / 74,248.06 (020) and
#   74 = 2,577,353.26 / 307,601.85 -> 2,576,651.26 / 307,523.85 (021); GATE scope: no other order changes totals or
#   status. No recalc_all (nothing else is recalculated).
#
#   dryrun : the target is mipro_preapply = a FRESH copy of mi_pro: byte-exact mysqldump of mi_pro (read only) restored
#            into the check schema and compared table by table, then mipro_preapply loaded from that same verified file.
#            Every step runs on mipro_preapply (never on mi_pro). Backups of the copy go to storage\backups\batch_dryrun
#            (MIPRO_BACKUP_DIR), apart from the live backups. mipro_preapply is kept for inspection.
#   apply  : LIVE mi_pro. Needs -Confirm "APPLY-MI_PRO" (exact) and -BatchCommit <sha> (the commit of this batch's code:
#            the live copy must run it - or a descendant - before live is started on the changed DB). Before any write:
#            (M6) the live server 127.0.0.1:8085 (D:\mi-pro\_workspace\live) is STOPPED (scripts\Start-Live.ps1 -StopOnly - the same
#                 way Start-Live / Deploy-Live stop it), so nobody writes to mi_pro while it is backed up and changed;
#            (M1) PRE-FLIGHT: this script runs itself in -Mode dryrun with the same -Reasons / -HorusFile (a fresh copy of
#                 mi_pro = mipro_preapply, migrations 015 / 016, the import, recalc_all with every gate) - anything but
#                 exit 0 stops here, nothing is written on live, live is started again (DB untouched = status quo);
#            (M6, MEDIUM 4) no other client on mi_pro: information_schema.PROCESSLIST WHERE DB = 'mi_pro' (except this
#                 check's own connection) must be empty, and no server on 127.0.0.1:8087 (the UI copy D:\mi-pro\_workspace\ui) whose
#                 DB resolves to mi_pro (its config\config.php, else config.example.php; MIPRO_DB_NAME of a running
#                 process cannot be read, so a config that defaults to mi_pro counts as mi_pro) - else exit 1, listed;
#            then (1) BackupService backup + restore test, then the dump check - any failure aborts before a change; then
#            the steps. After the steps started, the FULL ROLLBACK is printed (restore mi_pro from the backup + git -C
#            <LiveRoot> checkout --detach <the live commit before> + Start-Live) - never a code-only rollback.
#            Live after the run (HIGH H-A):
#              - nothing written (aborted before the steps)   -> started again (old code, untouched DB);
#              - steps failed (exit 1 / 3 / 4)                 -> stays STOPPED: restore first (full rollback), then start;
#              - applied (exit 0 / 5) and `git -C <LiveRoot> merge-base --is-ancestor <BatchCommit> HEAD` succeeds
#                                                              -> started again (Start-Live.ps1 verifies /login 200);
#              - applied but the live copy does not have the batch code -> stays STOPPED on purpose:
#                «live واقف عمداً. الجاي: scripts\Deploy-Live.ps1 -Commit <sha>» (Deploy-Live starts it, /login 200).
#            Do not run it while the test suite runs (both use the mi_pro_restore_verify / check / mipro_preapply schemas).
#
# G-2 (pre-apply, engine batches = every batch whose steps include recalc_all): before the steps of the dry run,
#   scripts\g2_compare.ps1 makes a fresh mipro_test_g2_<pid> (its own name + TMP per run; mipro_golden + the pending steps, as tests\run_tests.ps1 does),
#   runs scripts\exam_golden.php --compare on it (the approved HORUS packages, each order rolled back, against the
#   baseline scripts\lib\golden_compare.php GOLDEN_BASELINE_DEFAULT) and drops it. It stops the batch (exit 1, nothing
#   applied) ONLY when a certificate line that matched in the baseline no longer matches - protected: the development
#   orders of the baseline (16 orders / 61 lines on 2026-12-10), not the held-out ones; order totals and new matches are
#   report only (owner 2026-12-10: «المهم الإصلاح يغير النتايج إلى الصح»). Golden folder / held-out list missing (a
#   worktree: the list is not tracked) = SKIP, written in the batch report. -Mode apply gets it through its pre-flight dry
#   run (M1). Refused while tests\run_tests.ps1 runs (same mutex).
# G-1 is report only, inside recalc_all (its report: every changed line with its source_ref).
#
# Usage: powershell -ExecutionPolicy Bypass -File scripts\apply_batch.ps1 -Batch 1|2 -Mode dryrun [-Reasons <json file>]
#        powershell -ExecutionPolicy Bypass -File scripts\apply_batch.ps1 -Batch 1|2 -Mode apply -Confirm "APPLY-MI_PRO" -BatchCommit <sha> [-Reasons <json file>]
#        (-HorusFile <review json>: batch 1 only)
# Output also goes to storage\logs\batch<N>_<mode>.log (UTF-8). Exit 0 = every step and gate passed; 3 / 4 = a recalc
# gate failed (the recalculation rolled back, see the report); 5 = every data step and gate passed, only the
# before / after report failed (no restore needed); 6 = applied (exit 0 or 5) but live did not start again; 7 = applied OK and live deliberately left STOPPED (its code lacks the batch - run Deploy-Live next); 1 = failure.
param(
    [ValidateSet('1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '13', '14', '15', '17', '18', '19', '20', '21', '22', '24', '25', '26', '27', '27b', '28', '29', '30', '31', '32', '33', '34', '35', '36', '37')]
    [string]$Batch,
    [ValidateSet('dryrun', 'apply')]
    [string]$Mode,
    [string]$Confirm = '',
    [string]$Reasons = '',
    [string]$HorusFile = 'C:\Users\ibrha\Downloads\HORUS-262089911-review (1).json',
    [string]$LiveRoot = 'D:\mi-pro\_workspace\live',
    [string]$BatchCommit = '',
    [int]$UiPort = 8087
)

$ErrorActionPreference = 'Stop'
$root     = Split-Path -Parent $PSScriptRoot
$php      = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$mysqlBin = 'C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin'
$liveDb   = 'mi_pro'
$copyDb   = 'mipro_preapply'
$checkDb  = 'mipro_restore_check'
$dbUser   = if ($env:MIPRO_DB_USER) { $env:MIPRO_DB_USER } else { 'root' }
$auth     = @('-u', $dbUser)
if ($env:MIPRO_DB_PASS) { $auth += "-p$($env:MIPRO_DB_PASS)" }
$authStr  = $auth -join ' '
$confirmText = 'APPLY-MI_PRO'
# batch 1: the reviewed reader file (tests\fixtures\horus\262089911_rev2455.json has the same SHA-256)
$horusWo  = '262089911'
$horusSha = '7c68cf1e3825bdc19c25312b22ddf2841bc33e9e3cef7d7895f2f63118318f2d'

if (-not $Batch) { throw 'Choose -Batch 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 17, 18, 19, 20, 21, 22 or 24.' }
$usesHorusFile = ($Batch -eq '1')   # batches 2 / 3 read no review file (the -HorusFile parameter is ignored)
if (-not $Mode) { throw 'Choose -Mode dryrun or -Mode apply.' }
if ($Mode -eq 'apply' -and $Confirm -cne $confirmText) {
    throw "Refused: apply mode changes the LIVE database $liveDb. Re-run with -Confirm `"$confirmText`" (exact text)."
}
$targetDb = if ($Mode -eq 'apply') { $liveDb } else { $copyDb }
if ($Mode -eq 'dryrun' -and $targetDb -eq $liveDb) { throw 'The dry-run target must not be the live DB.' }
if ($checkDb -eq $liveDb -or $checkDb -eq $targetDb) { throw 'The restore-check schema must be its own schema.' }
if ($Reasons -ne '' -and -not (Test-Path $Reasons)) { throw "Reasons file not found: $Reasons" }
$batchSha = $null
$livePrev = $null
if ($Mode -eq 'apply') {
    # HIGH H-A: the commit of this batch's code - live is started on the changed DB only when it runs that code
    if ($BatchCommit -eq '') { throw 'Refused: -Mode apply needs -BatchCommit <sha> (the commit of this batch; live is started again only when D:\mi-pro\_workspace\live has it).' }
    $batchSha = (& git -C $root rev-parse --verify --quiet "$BatchCommit^{commit}")
    if ($LASTEXITCODE -ne 0 -or -not $batchSha) { throw "Refused: unknown commit -BatchCommit $BatchCommit." }
    $batchSha = "$batchSha".Trim()
    # H-1: the batch commit must be exactly the code that runs this apply - HEAD of this checkout, with no uncommitted
    # change in the code folders - so an old sha (e.g. the live one) can never pass the live-has-the-batch check.
    $headSha = "$(& git -C $root rev-parse HEAD)".Trim()
    if ($headSha -ne $batchSha) { throw "Refused: -BatchCommit $batchSha is not HEAD of $root ($headSha). Commit the batch and pass that sha." }
    # _workspace\ (git-ignored: live copy, worktrees, backups) is outside these code folders on purpose.
    $dirty = @(& git -C $root status --porcelain -- src scripts database templates public config tools)
    if ($LASTEXITCODE -ne 0) { throw "Refused: git status failed in $root (exit $LASTEXITCODE) - cannot prove the batch commit is the running code." }
    if ($dirty.Count -gt 0) { throw "Refused: uncommitted changes in the code folders of $root - the batch commit would not be the code that runs:`n$($dirty -join "`n")" }
    # the live copy sits inside this repository: without its own .git, "git -C" would answer for the dev tree
    $liveTop = "$(& git -C $LiveRoot rev-parse --show-toplevel)".Trim() -replace '/', '\'
    if ($liveTop.TrimEnd('\') -ne "$LiveRoot".TrimEnd('\')) { throw "Refused: $LiveRoot is not the root of its own worktree (git sees '$liveTop')." }
    $livePrev = "$(& git -C $LiveRoot rev-parse HEAD)".Trim()
    if ($LASTEXITCODE -ne 0 -or $livePrev -eq '') { throw "Refused: cannot read the live copy's commit ($LiveRoot)." }
}

$logFile = Join-Path $root "storage\logs\batch${Batch}_$Mode.log"
New-Item -ItemType Directory -Force (Split-Path $logFile) | Out-Null
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$utf8 = New-Object System.Text.UTF8Encoding($false)
$logStream = New-Object System.IO.FileStream($logFile, [System.IO.FileMode]::Create, [System.IO.FileAccess]::Write, [System.IO.FileShare]::ReadWrite)
$logWriter = New-Object System.IO.StreamWriter($logStream, $utf8)
$logWriter.AutoFlush = $true
. (Join-Path $PSScriptRoot 'lib\apply_common.ps1')
. (Join-Path $PSScriptRoot 'lib\gates.ps1')   # plan item 2: the snapshot gate, beside the gates below

$reportsDir = Join-Path $root 'docs\reports'
New-Item -ItemType Directory -Force $reportsDir | Out-Null
$dbTag = $targetDb.ToLower()
$state = [ordered]@{
    mode = $Mode; db = $targetDb; source_db = $liveDb; cloned_at = $null
    title = $(if ($Mode -eq 'apply') { "Batch $Batch - apply on the live DB" } else { "Batch $Batch - dry run on a fresh copy of the live DB ($copyDb)" })
    steps_source = $(if ($Batch -eq '20') { 'Batch 20 steps (scripts\apply_batch.ps1): migration 075 (six confirmed fixes: 0020841012 = PriceList212 -> WO 92030727 header 2021, no line, 0.00 / 0.00; rules V-11 -> info (Balady permits silenced) and S-07 = P2 removed / P1 a guidance, a new version each; Q-01 text = the isolation / energising operations (no answer touched); #172 308010515 manual line noted (owner 2026-12-10 L-09, numbers unchanged); contract_items price sources = file > sheet > row where the stored price equals the official row (the official 2026 contract workbook, hash = SHA256SUMS), NULL elsewhere; rules.decided_by / decided_ref; no price, no total changes; refuses on a source file hash mismatch), recalc_all' } elseif ($Batch -eq '19') { 'Batch 19 steps (scripts\apply_batch.ps1): migration 074 (order #173 ONLY = the signed statement 252107706 p3 + the quantity calculation pp 5-6: table wo_trench_boxes (joint boxes, official 2021 model rows 33-37); the 4 sketch trench rows archived, the 10 p5 segments + the p5 joint box added with owner_doc source_ref; the engine derives every excavation / reinstatement / milling line (306010004 = 21,773.35, 306010001 = 2,439.15, 301010304 = 10.2 from the box); line 3400 (306010004 x 16,739.4, unsourced 5 m width), 306020012 / 306020002 (p6 = 0) and the 7 lab lines with no certificate (M-1) archived; 302010002 129, 302020003 235 (new), 304010202 13,262, 305020102 27, 305020402 7 (M-2), 311000016 / 311000018 6 (M-3) = p3; a source_ref on every line; #173 2,146,587.40 / 256,498.37 -> 3,347,334.05 / 401,680.08; refuses on any unexpected line / trench row), recalc_all' } elseif ($Batch -eq '18') { 'Batch 18 steps (scripts\apply_batch.ps1): migration 073 (order #74 ONLY = the owner''s final submitted file, p1 segments + p3 BOQ: 21 trench rows from p1 with owner_doc source_ref (rows 8 / 10 / 19 lengths, curbs 0), R-07 306010004 10,629.75 -> 10,857.75 by the engine from the owner_doc street classes, 306020012 x1 archived (p3 = 0), 311000016 / 311000018 32 -> 17 (old lines archived), a source_ref on every line, 302010002 = 801 from the drawing pp 8-11 (owner decision, p3 993 has no source); #74 2,576,651.26 / 307,518.75 -> 2,505,189.26 / 298,943.31; refuses if any other line differs from p3), recalc_all' } elseif ($Batch -eq '17') { 'Batch 17 steps (scripts\apply_batch.ps1): migration 072 (Phase 1 engine, decisions D1-D5 + audit 3a: the sketch trench rows of #16, #44-#63 read again by the fixed reader and updated in place, CP rows of #44 / #49 out of the calculation, trench lines regenerated; D-16: 306010004 on #16 = owner BOQ 4,984.2; #173 left as it is (batch 17b: one step to the signed statement pp 5-6); every re-read sketch length / width traced to its source, an order with a value of no source left as it is; 7 lab / VLF lines of #16 with no certificate out of the totals (new column excluded_from_total); archives measured on mipro_wt_p1: 1 D-16 (306010004 of #16), 2 D3 (S-01 of #16), 43 R-04..R-11 (old trench lines); #22696 (5540260) in the set: trench row 648 loses the default MV cable (D2), no money; #173 protected width 5 m from «15.5M» deferred to batch 17b; never #74 / #172 / #173), recalc_all' } elseif ($Batch -eq '15') { 'Batch 15 steps (scripts\apply_batch.ps1): migration 042 (rule V-43, no order data), migration 043 (owner formula links, no money), migration 065 (OLAP job by scope + consultant from the sheet on the new type + header-only rows of the other OLAP jobs of the 4 numbers, no money), migration 066 (R-11 tile / curbs by trench soil: 8 orders, -2,072.64 / -150.54), recalc_all' } elseif ($Batch -eq '14') { 'Batch 14 steps (scripts\apply_batch.ps1): migration 061 (the 2021 items cancelled in 2026 marked on the catalog, source «المقارنة» column A + UDSMtrlMnl2026D; no money), migration 062 (rules V-58 / V-59), migration 063 (the 2021 lab lines of 2026-contract orders archived, 172 -8,481.00 -> 1,174,129.74, with the 307020003 line applied on the site 2026-12-10 00:55), migration 070 (on 172: the drawing-proposal line that duplicated 305020102, ق-ط (2), -21,717.00 / -1,445.90, and the S-11 line 305020201 x1 with no transition-joint kit, -884.00 / -66.30 -> 1,151,528.74 / 77,084.86), migration 064 (row 141 price_2021 -> NULL, «21/204010201» EA 334 / 40.08 and «21/311000030» EA 650 / 78.00; no money); recalc_all (rules re-evaluated).' } elseif ($Batch -eq '13') { 'Batch 13 steps (scripts\apply_batch.ps1): migration 040 (the five network tables of the drawing reader: feeder routes, segment links, devices, ports, connections - new tables only, no existing row, no money); recalc_all (rules re-evaluated, no change expected).' } elseif ($Batch -eq '12') { 'Batch 12 steps (scripts\apply_batch.ps1): migration 060 (the stored warehouse statements read again cell by cell; ISSUED from the statement only, a UDS value in ISSUED archived first; no totals change on any order: the migration refuses to write if one would); recalc_all (rules re-evaluated).' } elseif ($Batch -eq '11') { 'Batch 11 steps (scripts\apply_batch.ps1): harvest of the two #74 screens (batch 10 meant to run it, its paths were broken so it read nothing: the documents are attached, the materials fill on the next prepare), migration 045 (curbs flag of a trench row, set on every row R-11 bills today), migration 046 (sketch checks V-53..V-57), migration 050 (material -> execution item links from the SEC assembly tables), migration 055 (rules V-48 / V-49: 304 / 305 from the package material list), migration 056 (equipment site questions on 802 / 804), migration 057 (the 6 material descriptions the screen importers wrote -> the catalog description, old rows archived); recalc_all (rules re-evaluated). No totals change on any order (money gate 172 = before, scope gate on every other order).' } elseif ($Batch -eq '10') { 'Batch 10 steps (scripts\apply_batch.ps1): migration 034 (consultant of every order), import_olap (network_done_at), harvest of the #74 UDS / warehouse screens, migration 035 (materials PLANNED / ISSUED), migration 037 (2021 prices + consultant rule), migration 038 (consultant = official list, 4 decimals), migration 039 (station questions, V-12D, V-47 v2); recalc_all (the 4-decimal consultant price of the % line 301010308); money moves on 262089911 (consultant -1,750 by 037 + 038), 252065378 (-5.10) and 252107706 (-3.68) only.' } elseif ($Batch -eq '9') { 'Batch 9 steps (scripts\apply_batch.ps1): migration 033 (bring back line 1157 = 305020102 x19 on 262089911, archived by the all-zero drawing-counts save of 2026-12-08 22:04:53, 172 -> 1,157,761.74).' } elseif ($Batch -eq '8') { 'Batch 8 steps (scripts\apply_batch.ps1): migration 029 (schema only: approved-version lines, unique version number, planned material quantity), migration 030 (archive line 307020002 that came back on 252065378, #74 -> 2,576,651.26), migration 031 (archive the sketch push on 262089911, 172 -> 1,150,702.74), migration 032 (three owner lines on 262089911, 172 -> 1,157,761.74).' } elseif ($Batch -eq '7') { 'Batch 7 steps (scripts\apply_batch.ps1): migration 027 (rule R2: the registry text of K-02 / K-08 / V-24 - no order data), migration 028 (archive again the 2 lines auto-prepare re-added to 252065378, #74 -> 2,576,651.26).' } elseif ($Batch -eq '6') { 'Batch 6 steps (scripts\apply_batch.ps1): migration 026 (the as-built drawing quantities of order 262089911, 172 -> 1,150,702.74).' } elseif ($Batch -eq '5') { 'Batch 5 steps (scripts\apply_batch.ps1): migration 025 (B-007: the missing items of order 262089911, 172 -> 1,140,222.74, and rule V-42).' } elseif ($Batch -eq '4') { 'Batch 4 steps (scripts\apply_batch.ps1): migration 024 (take back the owner trial of 2026-12-08 on 252042997 and the link confirmations), migration 023 re-run (link statuses from the seed file).' } elseif ($Batch -eq '3') { 'Batch 3 steps (scripts\apply_batch.ps1): migration 020 (earthing site questions + the owner answers on order 262089911), migration 021 (archive the 2 unwanted lines of 252065378, #74 -> 2,576,651.26).' } elseif ($Batch -eq '1') { "Batch 1 steps (scripts\apply_batch.ps1): migration 015, migration 016, import_horus_review $horusWo, recalc_all." } else { 'Batch 2 steps (scripts\apply_batch.ps1): migration 011 re-run (order 252042997 Q-05 row sync, money-neutral gate on #4), migration 017 (M12 archive tables + order 262089911 owner decisions), migration 018 (archive the 4 test lines of 252042997, #4 -> 4,573,114.02), migration 019 (disable the 4 trial accounts + login throttle), recalc_all.' })
    focus_orders = $(if ($Batch -eq '1') { @(172, 74) } elseif ($Batch -eq '20') { @(172, 74, 173, 4, 22678) } else { @(172, 74, 173, 4) })
    started_at = (Get-Now); finished_at = $null; result = 'RUNNING'
    log = $logFile; backup = $null; dump = $null; steps = @(); notes = @()
}
# batch 22 (self-contained): its steps line
if ($Batch -eq '22') { $state.steps_source = 'Batch 22 steps (scripts\apply_batch.ps1): migration 077 (owner 2026-12-10 L-10 / coordinator L-37: rules V-33 / V-13 / V-08B = the registry text with the Balady-permit parts silenced (V-08B warning -> info) and S-07 source_ref = P1 by type / surface, a new version each; the 17 lab rows 307010001-307050003 (cancelled_in_2026 = 1 since 061) + the Contracts.xlsx confirmation on cancelled_2026_ref (file hash checked); decided_by V-12D / V-38 / T-04 / V-47 / S-07 -> ai «محتاج تأكيد المالك», K-02 / S-13 citations -> the current ledger line; no price, no total changes), recalc_all (changed_orders = 0 expected: the code silences V-33 «تصاريح الحفر (بلدي)», D-13 duplicate permits and D-08B; rules re-evaluated, no money).' }
# batch 24 (self-contained): its steps line
if ($Batch -eq '24') { $state.steps_source = 'Batch 24 steps (scripts\apply_batch.ps1): migration 079 (coordinator decision 2026-12-10: OCR row #179 of #172 - document #173 read by pdftotext only because the first python on PATH had no PyMuPDF - archived in full into wo_ocr_results_archive, then document #173 read again by the page reader (OcrService::readDocument, Python from DrawingReader::pythonPath) into row #179 in place; only that row; the deleted documents 59-67 never read; gates: engine pymupdf, no order total moves, #172 exactly, V-48 on #172 the same; no money), recalc_all (changed_orders = 0 expected; rules re-evaluated with the new reading).' }
# batch 26 (self-contained): its steps line
if ($Batch -eq '26') { $state.steps_source = 'Batch 26 steps (scripts\apply_batch.ps1): migration 081 (owner decision 2026-12-10: order #4 252042997 ONLY = the submitted statement «252042997 اخر تعديل لمخطط الرياض.pdf» p3 without the 7 D lines (53,720.00 / 6,446.40, no document), joints 23 on 305020102 + 1 transition on 305020201: the 10 p1 segments + the 2 p1 joint boxes with owner_doc source_ref, the engine derives the excavation / reinstatement / milling lines (306010004 = 57,336); calc_excel lines, the Q-05 row and 301010101 / 301010204 archived; Q-05 answer 44,155.8 -> 57,336 (archived first); 304010202 8,919, 305020102 23, lab from the certificate (package p28), 302010002 90, 302020002 77, 305020201 1, 305020402 14, 308020101 / 309020101 / 310020001 2 with source_ref; #4 4,573,114.02 / 548,773.69 -> 6,173,404.77 / 739,076.25; refuses a locked #4 or any line / trench row / box it does not expect), recalc_all (changed_orders = 0 expected).' }
# batch 27b (after batch 27, self-contained): its steps line
if ($Batch -eq '27b') { $state.steps_source = 'Batch 27b steps (scripts\apply_batch.ps1, after batch 27): migration 084 (review M-3 of 22795da4: rule V-23 version 2 - the drawing table «تمديد» source (docs\drawing_symbols_guide_v2:55), blocks only from the order''s one active drawing, a V-23 decision older than v2 does not silence it; rules / rule_versions / decided_by only, no money), recalc_all (changed_orders = 0 expected; #46 stays 5,603.45 / 371.29, #16 700,208.40 / 84,025.00).' }
# batch 27 (self-contained): its steps line
if ($Batch -eq '27') { $state.steps_source = 'Batch 27 steps (scripts\apply_batch.ps1): migration 082 (the owner''s guide v2 p3 check 1, surface split: order #46 262027502 ONLY - the drawing table of doc #6 أسفلت 32 + صبة 3 = 35 = the marks, so the asphalt row stays 32 m and a CONC row 3 m is added (earth excavation + 301010308 + 306020009, no milling, no asphalt reinstatement); the engine re-syncs #46 (changed lines archived); rules V-60 / V-61 / S-14 registered; #46 5,292.80 / 338.56 -> 5,603.45 / 371.29; refuses a locked #46, another PDF or a table that is not 32 / 3 / 1), recalc_all (changed_orders = 0 expected; rules re-evaluated: V-60 on #173).' }
# @@BATCH-37-BEGIN (steps source)
if ($Batch -eq '37') { $state.steps_source = 'Batch 37 steps (scripts\apply_batch.ps1): migration 091 (proposed link 8372001 -> 309010503, 2021 only) and 092 (S-04 suggestions off by the rules row, on again from /admin/rules), recalc_all; suggestions only, no order moves (no expected-moves file: any move fails)' }
# @@BATCH-37-END
# @@BATCH-36-BEGIN (steps source)
if ($Batch -eq '36') { $state.steps_source = 'Batch 36 steps (scripts\apply_batch.ps1): no migration (coordinator 2026-12-11, option b): the employee chooses the marks sum or the table on a review surface; recalc_all only' }
# @@BATCH-36-END
# @@BATCH-35-BEGIN (steps source)
if ($Batch -eq '35') { $state.steps_source = 'Batch 35 steps (scripts\apply_batch.ps1): migration 090 (coordinator 2026-12-11 after L-41, docs/design_b35_integration_spec_2026-12-11.md: wo_trench_rows.paver_source / paver_confirmed_by / paver_confirmed_at - schema + backfill: the old note mark -> user, the readers'' rows -> reader, owner_doc paver rows -> template, else NULL; notes / BOQ / totals untouched, its own gates), recalc_all (paver 306010003 on main / sub only with a sourced paver; measured on a private copy, docs/reports/batch35_measure.md: changed_orders = 0, no readiness move - the readiness gate; money 0).' }
# @@BATCH-35-END
# @@BATCH-34-BEGIN (steps source)
if ($Batch -eq '34') { $state.steps_source = 'Batch 34 steps (scripts\apply_batch.ps1): no migration (coordinator 2026-12-11, docs/design_G5_G6_cable_count_2026-12-11_ultra-side.md + decisions 7-a): the scanned table reader (three extension cells), R-G5 / V-64 cable count, G6 per-surface table vs marks, sketch tile width = the trench width - a new sketch reading only; recalc_all (measured on a golden clone, docs/reports/batch34_measure_golden.md). Money gates #4 / #16 / #46 / #74 / #172 / #173 / #21772, scope gate on every other order (#172 status included), readiness gate: a move only as `$readyExpected34 names it (id, exact before -> after, measured; an empty placeholder until then = no move), listed' }
# @@BATCH-34-END
# @@BATCH-33-BEGIN (steps source)
if ($Batch -eq '33') { $state.steps_source = 'Batch 33 steps (scripts\apply_batch.ps1): no migration (coordinator 2026-12-11, docs/design_b33_2026-12-11.md): S-04 by the order''s cabinet kind (suggestions only), the b29 tools merge (blockingErrorSql, read side), the dashboard label, the test runner; recalc_all (changed_orders = 0 and readiness unchanged measured on a golden clone, docs/reports/batch33_measure_golden.md - the readiness gate: no order moves; money 0).' }
# @@BATCH-33-END
# @@BATCH-32-BEGIN (steps source)
if ($Batch -eq '32') { $state.steps_source = 'Batch 32 steps (scripts\apply_batch.ps1): migration 088 (board item 5: the titles of V-21 / V-22 / S-01 say the order materials instead of SAP - title only, a rule version each), migration 089 (the rules rows of V-59 (L-21) and V-33 (G2: SAP never a missing-before-155 document) = the registry, a rule version each), recalc_all (changed_orders = 0 expected; readiness +10 on the orders that carried D-02B, +14 where V-33 named SAP only - the readiness gate; money 0).' }
# @@BATCH-32-END
# @@BATCH-31-BEGIN (steps source)
if ($Batch -eq '31') { $state.steps_source = 'Batch 31 steps (scripts\apply_batch.ps1): no migration (coordinator 2026-12-11, docs/design_A2_C_D_exit_test_2026-12-11.md): the engine only - A2 the package material list accepted per row, D the excavation / extension table under a scanned sketch is the base (V-62 blocks above the guide v2 tolerance, V-63 unread cells), C the cable count of a segment from its mark only (new readings only); recalc_all (changed_orders = 0 measured on a copy of live, docs/reports/batch31_measure_mi_pro.md; the rules of #21772 262003121 only - V-42 304010101 / 304010102, notes, 0.00 / 0.00).' }
# @@BATCH-31-END
# @@BATCH-30-BEGIN (steps source)
if ($Batch -eq '30') { $state.steps_source = 'Batch 30 steps (scripts\apply_batch.ps1): migration 087 (schema only: the section kinds of a bundle PDF in wo_documents.doc_type, parse_status split, parent_doc_id / page_from / page_to / kind_confidence / kind_why - no document split, no data row changed; its gates: wo_documents rows and every order unchanged), recalc_all (changed_orders = 0 expected).' }
# @@BATCH-30-END
# @@BATCH-29-BEGIN (steps source)
if ($Batch -eq '29') { $state.steps_source = 'Batch 29 steps (scripts\apply_batch.ps1): migration 085 (foundation closeout: #22696 wo 5540260 - the digits of a UUID-like file name - archived, soft delete + audit, refused if approved / locked or another number; «ready» orders with 0 counted BOQ lines -> «review», a status log + audit row each (#6 / #8 / #9 / #17); no money), migration 086 (b-5: K-06 official = guide v2 p3 control 1, G-03 decided_by engineering (stays a block), V-22 block -> warning, V-42 decided_by owner B-007 (stays a block), a new rule version each; no money), recalc_all (changed_orders = 0 expected).' }
# @@BATCH-29-END
# @@BATCH-28-BEGIN (steps source)
if ($Batch -eq '28') { $state.steps_source = 'Batch 28 steps (scripts\apply_batch.ps1): migration 083 (the owner''s catalog v3 20-region prices as the read-only reference table ref_region_prices, source «ملف المالك v3», data file hash checked; region 1 جدة = the catalog price; no order, no BOQ line, no catalog price, no money), recalc_all (changed_orders = 0 expected).' }
# @@BATCH-28-END
# @@BATCH-25-BEGIN (steps source)
if ($Batch -eq '25') { $state.steps_source = 'Batch 25 steps (scripts\apply_batch.ps1): no migration (coordinator decision 2026-12-10, docs/reports/batch25_lab_engine.md): the engine only - lab tests from the certificate (the L1 / L2 / L3 / S-05 rule is a guidance, never over a certificate), 307020002 a blank card on any tile / curb work (306020003 / 306020005 / 306020012), autoFillOrderMetadata contract from OLAP / the header only («عقد غير معروف»), one Python resolver, OCR reprocess archived, 306010006 manual with an evidence document only (no 004 / 005 on its segments); recalc_all (changed_orders = 0 expected: suggestions only, no money; #4 / #74 / #172 / #173 exactly).' }
# @@BATCH-25-END
# batch 21 (self-contained): its steps line
if ($Batch -eq '21') { $state.steps_source = 'Batch 21 steps (scripts\apply_batch.ps1): migration 076 (schema only: table wo_trench_boxes_archive - the joint boxes «مربع اللحام» are archived from the excavation frame, never deleted; no order, no BOQ line, no money), recalc_all (changed_orders = 0 expected: the code keeps the 073 / 074 citations on a resync and moves no quantity).' }
Write-Log "MI PRO batch $Batch - mode=$Mode target=$targetDb $($state.started_at)"

$savedDbName = $env:MIPRO_DB_NAME
$savedBackupDir = $env:MIPRO_BACKUP_DIR
$exitCode = 1
$backupFile = $null
$dumpFile = $null
$stepsStarted = $false
$liveStopped = $false
$liveStopTried = $false
$startLive = Join-Path $PSScriptRoot 'Start-Live.ps1'
$deployLive = Join-Path $PSScriptRoot 'Deploy-Live.ps1'
$startCmd = "powershell -ExecutionPolicy Bypass -File `"$startLive`" -LiveRoot `"$LiveRoot`""
# MEDIUM 5: is anything listening on the live port now?
function Test-LiveUp { return (@(Get-NetTCPConnection -LocalPort 8085 -State Listen -ErrorAction SilentlyContinue).Count -gt 0) }
# HIGH H-A: does the live copy run the batch's code (the batch commit or a descendant)?
function Test-LiveHasBatch {
    $ErrorActionPreference = 'Continue'
    & git -C $LiveRoot merge-base --is-ancestor $batchSha HEAD 2>$null
    return ($LASTEXITCODE -eq 0)
}
# The FULL rollback (restore the DB + the live code it ran before + start) - never a code-only rollback.
function Write-FullRollback {
    Write-Log 'FULL ROLLBACK (all four, in order - never the code alone):'
    Write-Log "  1) stop live:      powershell -ExecutionPolicy Bypass -File `"$startLive`" -LiveRoot `"$LiveRoot`" -StopOnly"
    Write-Log "  2) restore $liveDb (cmd.exe; recreates the DB from the byte-exact, restore-checked dump):"
    Write-Log "       `"$mysqlBin\mysql.exe`" $authStr -e `"DROP DATABASE ``$liveDb``; CREATE DATABASE ``$liveDb`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`""
    Write-Log "       `"$mysqlBin\mysql.exe`" $authStr --default-character-set=utf8mb4 $liveDb < `"$dumpFile`""
    Write-Log "     (BackupService copy of the same moment: $backupFile)"
    Write-Log "  3) live code back: git -C `"$LiveRoot`" checkout --detach $livePrev"
    Write-Log "  4) start live:     $startCmd"
}
# MEDIUM 4: other clients of mi_pro (except this check's own connection) and the UI server on $UiPort -> list of problems
function Get-OtherDbClients {
    $ErrorActionPreference = 'Continue'
    $problems = New-Object System.Collections.Generic.List[string]
    $q = "SELECT ID, USER, HOST, COMMAND, TIME, IFNULL(LEFT(REPLACE(INFO, CHAR(10), ' '), 80), '') FROM information_schema.PROCESSLIST WHERE DB = '$liveDb' AND ID <> CONNECTION_ID()"
    $out = @(& "$mysqlBin\mysql.exe" @auth -N -B -e $q 2>&1 | ForEach-Object { "$_" })
    if ($LASTEXITCODE -ne 0) { $problems.Add("PROCESSLIST query failed: $($out -join ' ')"); return , $problems }
    foreach ($l in $out) { if ($l.Trim() -ne '') { $problems.Add("connection on ${liveDb}: $($l -replace "`t", ' | ')") } }
    foreach ($procId in @(Get-NetTCPConnection -LocalPort $UiPort -State Listen -ErrorAction SilentlyContinue | Select-Object -ExpandProperty OwningProcess -Unique)) {
        $proc = Get-CimInstance Win32_Process -Filter "ProcessId=$procId"
        $cl = if ($proc) { "$($proc.CommandLine)" } else { '' }
        $uiDb = $liveDb   # unknown = assume mi_pro (MIPRO_DB_NAME of another process is not readable)
        if ($cl -match '-t\s+"?([A-Za-z]:\\[^"\s]+?)\\public"?') {
            $uiRoot = $Matches[1]
            $cfg = Join-Path $uiRoot 'config\config.php'
            if (-not (Test-Path -LiteralPath $cfg)) { $cfg = Join-Path $uiRoot 'config\config.example.php' }
            if (Test-Path -LiteralPath $cfg) {
                $txt = [System.IO.File]::ReadAllText($cfg)
                if ($txt -match "'name'\s*=>\s*'([A-Za-z0-9_]+)'\s*,") { $uiDb = $Matches[1] }
                elseif ($txt -match "'name'\s*=>\s*getenv\('MIPRO_DB_NAME'\)\s*\?:\s*'([A-Za-z0-9_]+)'") { $uiDb = $Matches[1] }
            }
        }
        # The real DB name of the running server: an explicit $env:MIPRO_DB_NAME='x' set by the parent process that
        # launched it (inherited by php.exe) wins over the config default. Anything else stays "assume mi_pro".
        if ($proc -and $proc.ParentProcessId) {
            $parent = Get-CimInstance Win32_Process -Filter "ProcessId=$($proc.ParentProcessId)"
            if ($parent -and "$($parent.CommandLine)" -match "\`$env:MIPRO_DB_NAME\s*=\s*['""]([A-Za-z0-9_]+)['""]") { $uiDb = $Matches[1] }
        }
        if ($uiDb -eq $liveDb) { $problems.Add("server on 127.0.0.1:$UiPort (pid $procId) uses $liveDb (config default; stop it for the apply: Stop-Process -Id $procId): $cl") }
    }
    return , $problems
}
try {
    # --- the snapshot gate's measurement file, read before anything (an apply: before live is stopped)
    $gateMoves = Join-Path $reportsDir "batch${Batch}_expected_moves.json"
    [void](Read-GateMoves $gateMoves $Batch ($Mode -eq 'apply'))
    # --- batch 1: the reader's review file: read only, its content must be the reviewed one
    if ($usesHorusFile) {
        if (-not (Test-Path -LiteralPath $HorusFile)) { throw "Review file not found: $HorusFile" }
        $fileSha = (Get-FileHash -Algorithm SHA256 -LiteralPath $HorusFile).Hash.ToLower()
        if ($fileSha -ne $horusSha) { throw "Review file SHA-256 $fileSha is not the reviewed $horusSha - nothing was run." }
        Write-Log "Review file OK (read only): $HorusFile sha256=$fileSha"
    }

    if ($Mode -eq 'apply') {
        # --- (M6) stop the live server first: nothing writes to mi_pro from here until the end
        Write-Log "=== stop the live server (scripts\Start-Live.ps1 -StopOnly, $LiveRoot) - batch commit $batchSha, live now $livePrev ==="
        $liveStopTried = $true
        $r = Invoke-Logged 'powershell' @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $startLive, '-LiveRoot', $LiveRoot, '-StopOnly')
        if ($r.Code -ne 0) { throw "Stopping the live server failed (exit $($r.Code)). Nothing was applied." }
        $liveStopped = $true
        # --- (M1) pre-flight: the whole batch as a dry run on a fresh copy, same reasons - must exit 0
        Write-Log '=== pre-flight: the same batch in -Mode dryrun on a fresh copy of mi_pro (must exit 0) ==='
        $pre = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $PSCommandPath, '-Batch', $Batch, '-Mode', 'dryrun')
        if ($usesHorusFile) { $pre += @('-HorusFile', $HorusFile) }
        if ($Reasons -ne '') { $pre += @('-Reasons', $Reasons) }
        $r = Invoke-Logged 'powershell' $pre
        $state.notes += "- pre-flight (dry run on a fresh copy, same reasons): exit $($r.Code)"
        if ($r.Code -ne 0) {
            $state.result = "ABORTED: pre-flight dry run exit $($r.Code) - nothing was applied"
            throw "Pre-flight dry run failed (exit $($r.Code), see storage\logs\batch${Batch}_dryrun.log). Nothing was applied on $liveDb."
        }
        Write-Log 'Pre-flight dry run: EXIT 0'
        # --- (M6, MEDIUM 4) nobody else on mi_pro before the backup
        Write-Log "=== other clients of $liveDb (PROCESSLIST) and the UI server on :$UiPort ==="
        $others = Get-OtherDbClients
        if ($others.Count -gt 0) {
            foreach ($o in $others) { Write-Log "  BUSY: $o" }
            $state.result = "ABORTED: other clients on $liveDb - nothing was applied"
            throw "$($others.Count) other client(s) on $liveDb (listed above). Stop them, then re-run. Nothing was applied."
        }
        Write-Log "No other client on $liveDb."
        Remove-Item Env:MIPRO_BACKUP_DIR -ErrorAction SilentlyContinue   # live backups go to storage\backups
    } else {
        $dryBackupDir = Join-Path $root 'storage\backups\batch_dryrun'
        New-Item -ItemType Directory -Force $dryBackupDir | Out-Null
        $env:MIPRO_BACKUP_DIR = $dryBackupDir
        # --- a fresh copy of mi_pro: verified dump (mi_pro only read), then mipro_preapply loaded from that same file
        $dump = Invoke-DumpCheck $liveDb "batch${Batch}_dryrun"
        $state.dump = [ordered]@{ ok = $dump.ok; file = $dump.file; sha256 = $dump.sha256; check_db = $dump.check_db; detail = $dump.detail }
        if (-not $dump.ok) { throw "Dump check failed: $($dump.detail)" }
        Import-DumpInto $targetDb $dump
        $state.cloned_at = Get-Now
    }
    $env:MIPRO_DB_NAME = $targetDb

    # --- batch 22 review M1: 077 needs batch 20 (075) on the target - refuse BEFORE the backup (077 --check-prereq is
    #     read-only: rules.decided_by + an audit event data.migration_075*, RuleRegistry::batch20Refusal)
    if ($Batch -eq '22') {
        Write-Log "=== batch 22 pre-check: batch 20 (075) applied on $targetDb ==="
        $r = Invoke-Logged $php @((Join-Path $root 'database\migrations\077_batch22_permits_lab_decided.php'), '--check-prereq')
        if ($r.Code -ne 0) {
            $state.result = "ABORTED: batch 20 (075) is not applied on $targetDb - nothing was applied"
            throw "Batch 20 (075) must be applied first: batch 22 refused on $targetDb before the backup (077 --check-prereq exit $($r.Code)). Nothing was applied."
        }
    }

    # --- (1) backup + restore test of the target
    Write-Log "=== (1) backup of $targetDb (BackupService createBackup + verifyRestore) ==="
    $bk = Invoke-PhaseBackup "batch $Batch ($Mode)"
    $backupFile = $bk.file
    $state.backup = [ordered]@{ file = $backupFile; sha256 = $bk.sha256; verify_report = $bk.verify_report }
    if (-not $bk.ok -or $bk.db -ne $targetDb) {
        $state.result = 'ABORTED: backup or restore test failed - nothing was applied'
        throw "Backup/restore verification failed (exit $($bk.code)). Nothing was applied."
    }
    Write-Log "BackupService backup OK: $backupFile"
    if ($Mode -eq 'apply') {
        $dump = Invoke-DumpCheck $liveDb "batch${Batch}_apply"
        $state.dump = [ordered]@{ ok = $dump.ok; file = $dump.file; sha256 = $dump.sha256; check_db = $dump.check_db; detail = $dump.detail }
        if (-not $dump.ok) {
            $state.result = 'ABORTED: mysqldump restore check failed - nothing was applied'
            throw "Dump check failed: $($dump.detail). Nothing was applied."
        }
        $dumpFile = $dump.file
    }

    # --- (2) snapshot BEFORE
    $snapBefore = Join-Path $reportsDir "batch${Batch}_${dbTag}_${Mode}_before_snapshot.md"
    $snapAfter  = Join-Path $reportsDir "batch${Batch}_${dbTag}_${Mode}_after_snapshot.md"
    Write-Log "=== (2) snapshot BEFORE on $targetDb ==="
    $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_snapshot.php'), "batch $Batch $Mode before", $snapBefore)
    if ($r.Code -ne 0) { $state.result = 'ABORTED: snapshot BEFORE failed - nothing was applied'; throw 'Snapshot BEFORE failed. Nothing was applied.' }

    # --- (3..6) the steps, in order; stop on the first failure
    $recalcLabel = "batch${Batch}_${dbTag}_${Mode}"
    $recalcArgs = @('--apply', "--db=$targetDb", "--confirm=$confirmText", "--backup-verified=$backupFile", "--label=$recalcLabel")
    if ($Reasons -ne '') { $recalcArgs += "--reasons=$Reasons" }
    if ($Batch -eq '1') {
        $steps = @(
            @{ name = 'migration 015'; file = 'database\migrations\015_trench_row_source.php'; args = @() },
            @{ name = 'migration 016'; file = 'database\migrations\016_rn037_link_external_rows.php'; args = @() },
            @{ name = "import_horus_review $horusWo"; file = 'scripts\import_horus_review.php'; args = @("--file=$HorusFile", "--wo=$horusWo", "--db=$targetDb", '--apply', "--confirm=$confirmText", "--backup-verified=$backupFile", "--report-dir=$reportsDir") },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '27b') {
        # batch 27b (after 27): 084 (V-23 v2, no money; idempotent) -> recalc_all (no order moves)
        $steps = @(
            @{ name = 'migration 084'; file = 'database\migrations\084_v23_v2_drawing_table.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '27') {
        # batch 27: 082 (#46 only + rules V-60 / V-61 / S-14; idempotent; its own gates: #46 = 5,603.45 / 371.29, the line
        # sum = the header, every other order unchanged) -> recalc_all (#46 is RN-059 excluded there: no order moves)
        $steps = @(
            @{ name = 'migration 082'; file = 'database\migrations\082_batch27_guide_v2.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '26') {
        # batch 26: 081 (#4 only; idempotent; refuses a locked #4 or any line / trench row / box it does not expect; its own
        # gates: #4 = 6,173,404.77 / 739,076.25 and every line = p3 minus D, the line sum = the header, every other order
        # unchanged) -> recalc_all (no order moves: the engine reproduces #4 from its owner_doc rows)
        $steps = @(
            @{ name = 'migration 081'; file = 'database\migrations\081_order4_submitted_statement.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '37') {
        # @@BATCH-37-BEGIN (steps): 091 -> 092 (both idempotent, both take the confirm - ApplyGuard) -> recalc_all (no order's
        # money / status / readiness moves; the gates below)
        $steps = @(
            @{ name = 'migration 091'; file = 'database\migrations\091_breaker_400a_link.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'migration 092'; file = 'database\migrations\092_s04_off.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-37-END
    } elseif ($Batch -eq '36') {
        # @@BATCH-36-BEGIN (steps): batch 36 = no migration; recalc_all only (no stored row is rewritten; a choice is the
        # employee's own click afterwards). Money gates as batch 34, scope gate on every other order, no readiness move.
        $steps = @(
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-36-END
    } elseif ($Batch -eq '35') {
        # @@BATCH-35-BEGIN (steps): 090 (schema + paver source backfill; idempotent: state=already on a DB that ran it; takes
        # the confirm - ApplyGuard) -> recalc_all (no order's money / status / readiness moves; the gates below)
        $steps = @(
            @{ name = 'migration 090'; file = 'database\migrations\090_trench_paver_source.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-35-END
    } elseif ($Batch -eq '34') {
        # @@BATCH-34-BEGIN (steps): batch 34 = no migration; recalc_all only (no stored trench row is rewritten; money gates
        # #4 / #16 / #46 / #74 / #172 / #173 / #21772, scope gate on every other order, readiness gate with its listed moves)
        $steps = @(
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-34-END
    } elseif ($Batch -eq '33') {
        # @@BATCH-33-BEGIN (steps): batch 33 = no migration; recalc_all only (measured: no order's money / status / readiness
        # moves; money gates #4 / #16 / #46 / #74 / #172 / #173 / #21772, scope gate on every other order, readiness gate)
        $steps = @(
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-33-END
    } elseif ($Batch -eq '32') {
        # @@BATCH-32-BEGIN (steps): 088 (titles; idempotent: already on a DB that ran it) -> 089 (V-59 / V-33 rows; idempotent)
        # -> recalc_all (no order's money moves; readiness by the readiness gate). Both take the confirm (ApplyGuard).
        $steps = @(
            @{ name = 'migration 088'; file = 'database\migrations\088_warehouse_recon_rule_titles.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'migration 089'; file = 'database\migrations\089_rule_rows_v59_v33.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-32-END
    } elseif ($Batch -eq '31') {
        # @@BATCH-31-BEGIN (steps): batch 31 = no migration; recalc_all only (measured: no order moves; the rules of #21772
        # change - notes only; money gates #4 / #16 / #46 / #74 / #172 / #173 + #21772 at 0.00 / 0.00, scope gate on every other order)
        $steps = @(
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-31-END
    } elseif ($Batch -eq '30') {
        # @@BATCH-30-BEGIN (steps): 087 (schema only; idempotent; takes the confirm - ApplyGuard) -> recalc_all (no order moves)
        $steps = @(
            @{ name = 'migration 087'; file = 'database\migrations\087_b30_bundle_sections.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-30-END
    } elseif ($Batch -eq '29') {
        # @@BATCH-29-BEGIN (steps): 085 (archive #22696 + «ready» with an empty statement -> review; its own gates: every
        # order's totals, BOQ lines, trench rows, catalog prices unchanged; no status outside its set) -> 086 (four rule
        # decisions, no order data) -> recalc_all (no order moves). The two migrations take the confirm (ApplyGuard).
        $steps = @(
            @{ name = 'migration 085'; file = 'database\migrations\085_batch29_closeout.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'migration 086'; file = 'database\migrations\086_batch29_rule_decisions.php'; args = @('--apply', "--confirm=$confirmText") },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-29-END
    } elseif ($Batch -eq '28') {
        # @@BATCH-28-BEGIN (steps): 083 (new read-only reference table + rows, idempotent, refuses a changed data file) ->
        # recalc_all (no order moves: nothing prices from the table)
        $steps = @(
            @{ name = 'migration 083'; file = 'database\migrations\083_region_prices_reference.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-28-END
    } elseif ($Batch -eq '25') {
        # @@BATCH-25-BEGIN (steps): batch 25 = no migration; recalc_all only (no order moves: the lab / 307020002 changes
        # are suggestions, M3 / L-01 move no line; money gates #4 / #74 / #172 / #173, scope gate on every other order)
        $steps = @(
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
        # @@BATCH-25-END
    } elseif ($Batch -eq '24') {
        # batch 24: 079 (idempotent; refuses without the #173 file / a Python with PyMuPDF / when #179 is not the pdftotext
        # reading of #173; its own gates: engine pymupdf, every order's totals unchanged, #172 = 1,151,528.74 / 77,084.86,
        # only OCR row #179 changes, V-48 on #172 the same) -> recalc_all (no order moves)
        $steps = @(
            @{ name = 'migration 079'; file = 'database\migrations\079_batch24_ocr_reread_179.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '22') {
        # batch 22: 077 (idempotent; refuses without 061's columns or the Contracts.xlsx file of the right SHA-256; its own
        # gates: every order's totals unchanged, #172 = 1,151,528.74 / 77,084.86, no contract_items price changes, the
        # cancelled_in_2026 mark of every other catalog row unchanged) -> recalc_all (no order moves)
        $steps = @(
            @{ name = 'migration 077'; file = 'database\migrations\077_batch22_permits_lab_decided.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '21') {
        # batch 21: 076 (schema only, idempotent: the archive table of the joint boxes; refuses without wo_trench_boxes = 074)
        # -> recalc_all (no order moves)
        $steps = @(
            @{ name = 'migration 076'; file = 'database\migrations\076_trench_box_archive.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '20') {
        # six confirmed fixes: 075 (idempotent; ALTERs only the missing columns; its own gates: every order's totals
        # unchanged, WO 92030727 = 0.00 / 0.00, #172 = 1,151,528.74 / 77,084.86, no contract_items price changes, #172's
        # 308010515 line unchanged) -> recalc_all
        $steps = @(
            @{ name = 'migration 075'; file = 'database\migrations\075_batch20_six_fixes.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '19') {
        # order #173 = the signed statement: 074 (#173 only; idempotent; creates wo_trench_boxes; refuses a locked #173 or any
        # line / trench row it does not expect; its own gates: #173 = 3,347,334.05 / 401,680.08 and every line = p3, every other
        # order unchanged) -> recalc_all
        $steps = @(
            @{ name = 'migration 074'; file = 'database\migrations\074_order173_signed_statement.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '18') {
        # order #74 = the final submitted file: 073 (#74 only; idempotent; refuses a locked #74 or any line off p3 beyond the
        # four expected; its own gates: #74 = 2,505,189.26 / 298,943.31, every other order unchanged) -> recalc_all
        $steps = @(
            @{ name = 'migration 073'; file = 'database\migrations\073_order74_final_submitted.php'; args = @('--apply') },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '17') {
        # Phase 1 engine: 072 (idempotent; refuses approved / locked orders; its own gates #172 / #4) -> recalc_all
        $steps = @(
            @{ name = 'migration 072'; file = 'database\migrations\072_phase1_engine_rederive.php'; args = @() },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '15') {
        # after batch 14: 042 -> 043 -> 065 -> 066 (each idempotent; 066 refuses approved / locked orders)
        $steps = @(
            @{ name = 'migration 042'; file = 'database\migrations\042_v43_network_ends_rule.php'; args = @() },
            @{ name = 'migration 043'; file = 'database\migrations\043_owner_formula_links.php'; args = @() },
            @{ name = 'migration 065'; file = 'database\migrations\065_olap_header_by_scope.php'; args = @() },
            @{ name = 'migration 066'; file = 'database\migrations\066_r11_tile_curbs_soil.php'; args = @() },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '14') {
        # team prices (docs\team_prices_2021_decision_2026-12-09.md §4): 061 -> 062 -> 063 -> 064, each refuses without the one before
        $steps = @(
            @{ name = 'migration 061'; file = 'database\migrations\061_catalog_cancelled_2026.php'; args = @() },
            @{ name = 'migration 062'; file = 'database\migrations\062_register_price_rules.php'; args = @() },
            @{ name = 'migration 063'; file = 'database\migrations\063_archive_cancelled_2021_lines_2026.php'; args = @() },
            @{ name = 'migration 070'; file = 'database\migrations\070_drawing_proposal_duplicates.php'; args = @() },
            @{ name = 'migration 064'; file = 'database\migrations\064_catalog_2021_unit_rows.php'; args = @() },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '13') {
        # HORUS port P6a (spec §2.4 / §5.4): new tables only - a person's feeder routes and segment links; no order total moves
        $steps = @(
            @{ name = 'migration 040'; file = 'database\migrations\040_wo_network_nodes.php'; args = @() },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '12') {
        # owner 2026-12-09 (262089911: «رجع النموذج زي الاول وفيه الكميات فقط وكل كمية من مصدرها»): the warehouse statements
        # read cell by cell - materials ISSUED only, no order total moves (060 rolls back if one would)
        $steps = @(
            @{ name = 'migration 060'; file = 'database\migrations\060_batch12_reread_warehouse_statements.php'; args = @() },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '11') {
        # team branches qty / materials / rules (golden exam 4/23 -> 17/23): registry, links, questions and the curbs flag -
        # no order total moves (045 flags every row R-11 bills today; 046 / 050 / 055 / 056 write no order line)
        # + the #74 screens harvest that batch 10 meant to run: its file paths were broken (a backslash lost), so on live it
        #   read nothing (files=0, nothing written); 057: material descriptions from the catalog (owner 2026-12-09)
        $o74 = @(Get-ChildItem -LiteralPath (Join-Path $env:USERPROFILE 'OneDrive\Alsahly') -Directory -Recurse -Depth 3 -Filter '252065378' -ErrorAction SilentlyContinue |
            Where-Object { Test-Path -LiteralPath (Join-Path $_.FullName '252065378 x.jpeg') })
        if ($o74.Count -ne 1) { throw "Batch 11: expected one #74 screens folder, found $($o74.Count). Nothing was applied." }
        $o74 = $o74[0].FullName
        if (-not (Test-Path -LiteralPath "$o74\252065378.jpeg") -or -not (Test-Path -LiteralPath "$o74\252065378 x.jpeg")) { throw "Batch 11: the two #74 screens are not in $o74. Nothing was applied." }
        $steps = @(
            @{ name = 'harvest UDS / warehouse screens of 252065378 (#74)'; file = 'scripts\harvest_material_screens.php'; args = @('--apply', '--wo=252065378', "--file=warehouse:$o74\252065378.jpeg", "--file=ysms:$o74\252065378 x.jpeg") },
            @{ name = 'migration 045'; file = 'database\migrations\045_trench_curbs_flag.php'; args = @() },
            @{ name = 'migration 046'; file = 'database\migrations\046_sketch_check_rules.php'; args = @() },
            @{ name = 'migration 050'; file = 'database\migrations\050_material_exec_links.php'; args = @() },
            @{ name = 'migration 055'; file = 'database\migrations\055_asbuilt_source_rules.php'; args = @() },
            @{ name = 'migration 056'; file = 'database\migrations\056_equipment_questions_802_804.php'; args = @() },
            @{ name = 'migration 057'; file = 'database\migrations\057_material_catalog_descriptions.php'; args = @() },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '10') {
        # #74's two screens (warehouse statement + YSMS0H9), visually checked 2026-12-09: the folder is found at run time
        # (no Arabic literal in this non-BOM script) = the one 252065378 folder under OneDrive\Alsahly holding «252065378 x.jpeg»
        $o74 = @(Get-ChildItem -LiteralPath (Join-Path $env:USERPROFILE 'OneDrive\Alsahly') -Directory -Recurse -Depth 3 -Filter '252065378' -ErrorAction SilentlyContinue |
            Where-Object { Test-Path -LiteralPath (Join-Path $_.FullName '252065378 x.jpeg') })
        if ($o74.Count -ne 1) { throw "Batch 10: expected one #74 screens folder, found $($o74.Count). Nothing was applied." }
        $o74 = $o74[0].FullName
        $steps = @(
            @{ name = 'migration 034'; file = 'database\migrations\034_work_order_consultant.php'; args = @() },
            @{ name = 'import_olap (network_done_at)'; file = 'scripts\import_olap.php'; args = @() },
            @{ name = 'harvest UDS / warehouse screens of 252065378 (#74)'; file = 'scripts\harvest_material_screens.php'; args = @('--apply', '--wo=252065378', "--file=warehouse:$o74\252065378.jpeg", "--file=ysms:$o74\252065378 x.jpeg") },
            @{ name = 'migration 035'; file = 'database\migrations\035_fill_planned_and_issued.php'; args = @() },
            @{ name = 'migration 037'; file = 'database\migrations\037_consultant_price_no_supervision.php'; args = @() },
            @{ name = 'migration 038'; file = 'database\migrations\038_catalog_sweep_leftovers.php'; args = @() },
            @{ name = 'migration 039'; file = 'database\migrations\039_b2_station_questions_rules.php'; args = @() },
            # the consultant unit price now has 4 decimals (038): the % line 301010308 of #74 / #173 (0.01 -> 0.0084)
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    } elseif ($Batch -eq '9') {
        $steps = @(
            @{ name = 'migration 033'; file = 'database\migrations\033_restore_drawing_counts_save_order172.php'; args = @() }
        )
    } elseif ($Batch -eq '8') {
        $steps = @(
            @{ name = 'migration 029'; file = 'database\migrations\029_version_items_planned_qty.php'; args = @() },
            @{ name = 'migration 030'; file = 'database\migrations\030_archive_readded_307020002_order74.php'; args = @() },
            @{ name = 'migration 031'; file = 'database\migrations\031_archive_sketch_push_order172.php'; args = @() },
            @{ name = 'migration 032'; file = 'database\migrations\032_order172_recon_lines.php'; args = @() }
        )
    } elseif ($Batch -eq '7') {
        $steps = @(
            @{ name = 'migration 027'; file = 'database\migrations\027_k02_connected_ends.php'; args = @() },
            @{ name = 'migration 028'; file = 'database\migrations\028_rearchive_unwanted_rows_order74.php'; args = @() }
        )
    } elseif ($Batch -eq '6') {
        $steps = @(
            @{ name = 'migration 026'; file = 'database\migrations\026_order172_drawing_quantities.php'; args = @() }
        )
    } elseif ($Batch -eq '5') {
        $steps = @(
            @{ name = 'migration 025'; file = 'database\migrations\025_b007_order172_missing_items.php'; args = @() }
        )
    } elseif ($Batch -eq '4') {
        $steps = @(
            @{ name = 'migration 024'; file = 'database\migrations\024_revert_owner_test_2026_12_08.php'; args = @() },
            @{ name = 'migration 023 (re-run)'; file = 'database\migrations\023_seed_material_links_csv.php'; args = @() }
        )
    } elseif ($Batch -eq '3') {
        $steps = @(
            @{ name = 'migration 020'; file = 'database\migrations\020_earthing_questions_order172.php'; args = @() },
            @{ name = 'migration 021'; file = 'database\migrations\021_archive_unwanted_rows_order74.php'; args = @() }
        )
    } else {
        $steps = @(
            @{ name = 'migration 011 (re-run)'; file = 'database\migrations\011_site_answer_rows.php'; args = @() },
            @{ name = 'migration 017'; file = 'database\migrations\017_batch2_archive_tables_order172.php'; args = @() },
            @{ name = 'migration 018'; file = 'database\migrations\018_archive_test_rows_order4.php'; args = @() },
            @{ name = 'migration 019'; file = 'database\migrations\019_account_lock_login_throttle.php'; args = @() },
            @{ name = 'recalc_all'; file = 'scripts\recalc_all.php'; args = $recalcArgs }
        )
    }
    # Money gate of this batch (batch 2: #4 252042997): «contractor / consultant» must equal the expected figures before
    # the steps (else nothing is applied) and after every step (else the batch stops there - FAILED, full rollback on
    # live). 'changedBy' = the one step that moves them (018 archives the 4 test lines): from that step on the expected
    # figures are 'then'. An order moved by more than one step lists them in 'stages' (step name -> its figures from
    # that step on; batch 8: #172 at 031 and 032). Read straight from the target DB.
    $moneyNeutral = $(if ($Batch -eq '2') { @(@{ id = 4; wo = '252042997'; totals = '4573617.02 / 548819.91'; changedBy = 'migration 018'; then = '4573114.02 / 548773.69' }) }
        elseif ($Batch -eq '3') { @(@{ id = 172; wo = '262089911'; totals = '1099961.74 / 74293.66'; changedBy = 'migration 020'; then = '1099215.74 / 74248.06' },
            @{ id = 74; wo = '252065378'; totals = '2577353.26 / 307601.85'; changedBy = 'migration 021'; then = '2576651.26 / 307523.85' }) }
        elseif ($Batch -eq '4') { @(@{ id = 4; wo = '252042997'; totals = '4579686.02 / 549548.19'; changedBy = 'migration 024'; then = '4573114.02 / 548773.69' },
            @{ id = 172; wo = '262089911'; totals = '1099215.74 / 74248.06'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '5') { @(@{ id = 172; wo = '262089911'; totals = '1099215.74 / 74248.06'; changedBy = 'migration 025'; then = '1140222.74 / 77358.56' }) }
        elseif ($Batch -eq '6') { @(@{ id = 172; wo = '262089911'; totals = '1140547.74 / 77378.56'; changedBy = 'migration 026'; then = '1150702.74 / 78135.56' }) }
        elseif ($Batch -eq '7') { @(@{ id = 172; wo = '262089911'; totals = '1150702.74 / 78135.56'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2577353.26 / 307601.85'; changedBy = 'migration 028'; then = '2576651.26 / 307523.85' }) }
        elseif ($Batch -eq '8') { @(@{ id = 172; wo = '262089911'; totals = '1678529.80 / 111792.62'; changedBy = ''; then = ''
                stages = @{ 'migration 031' = '1150702.74 / 78135.56'; 'migration 032' = '1157761.74 / 78666.86' } },
            @{ id = 74; wo = '252065378'; totals = '2576703.26 / 307523.85'; changedBy = 'migration 030'; then = '2576651.26 / 307523.85' }) }
        elseif ($Batch -eq '9') { @(@{ id = 172; wo = '262089911'; totals = '1136044.74 / 77220.96'; changedBy = 'migration 033'; then = '1157761.74 / 78666.86' }) }
        elseif ($Batch -eq '10') { @(@{ id = 172; wo = '262089911'; totals = '1159951.74 / 78834.86'; changedBy = ''; then = ''
                stages = @{ 'migration 037' = '1159951.74 / 77224.86'; 'migration 038' = '1159951.74 / 77084.86' } },
            @{ id = 74; wo = '252065378'; totals = '2576651.26 / 307523.85'; changedBy = 'recalc_all'; then = '2576651.26 / 307518.75' },
            @{ id = 173; wo = '252107706'; totals = '2146587.40 / 256502.05'; changedBy = 'recalc_all'; then = '2146587.40 / 256498.37' }) }
        elseif ($Batch -eq '27b') { @(@{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '27') { @(@{ id = 46; wo = '262027502'; totals = '5292.80 / 338.56'; changedBy = 'migration 082'; then = '5603.45 / 371.29'
                reason = 'دليل المالك v2 ص3 ضابط 1' },
            @{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '26') { @(@{ id = 4; wo = '252042997'; totals = '4573114.02 / 548773.69'; changedBy = 'migration 081'; then = '6173404.77 / 739076.25'
                reason = 'قرار المالك 2026-12-10: البيان المقدَّم ص3 من غير D' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '37') { @(@(4, '252042997'), @(16, '252113059'), @(46, '262027502'), @(74, '252065378'), @(172, '262089911'), @(173, '252107706'), @(21772, '262003121') |  # @@BATCH-37 (money gates: the figures read before the steps)
            ForEach-Object { @{ id = $_[0]; wo = $_[1]; totals = 'before'; changedBy = ''; then = '' } }) }
        elseif ($Batch -eq '36') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-36 (money gates; the live totals after batch 34)
            @{ id = 16; wo = '252113059'; totals = '719749.40 / 85966.00'; changedBy = ''; then = '' },
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 21772; wo = '262003121'; totals = '2586.00 / 310.32'; changedBy = ''; then = '' }) }  # batch 36 moves no money
        elseif ($Batch -eq '35') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-35 (money gates; the live totals after batch 33)
            @{ id = 16; wo = '252113059'; totals = '719749.40 / 85966.00'; changedBy = ''; then = '' },   # 2026-12-12: the owner edited #16 by hand on live (audit_events 2336-2397: line re-counts, item edits, archived material rows; was 700208.40 / 84025.00 after batch 33) - owner-confirmed manual work, not the batch; the figures are the live ones at 03:11
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 21772; wo = '262003121'; totals = '2586.00 / 310.32'; changedBy = ''; then = '' }) }  # no money on any order (#4's main / sub paver rows = template; #74 / #173 protected unchanged)
        elseif ($Batch -eq '34') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-34 (money gates; the live totals after batch 35 = the figures after batch 33 except #16)
            @{ id = 16; wo = '252113059'; totals = '719749.40 / 85966.00'; changedBy = ''; then = '' },   # the owner's manual work on live (see batch 35); batch 34 moves no money
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 21772; wo = '262003121'; totals = '2586.00 / 310.32'; changedBy = ''; then = '' }) }  # no money on any order (a new sketch reading only; no stored trench row rewritten)
        elseif ($Batch -eq '33') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-33 (money gates; the live totals after batch 32)
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 21772; wo = '262003121'; totals = '2586.00 / 310.32'; changedBy = ''; then = '' }) }  # no money on any order (S-04 cards are tier C suggestions, never staged)
        elseif ($Batch -eq '32') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-32 (money gates; the live totals after batch 31)
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 21772; wo = '262003121'; totals = '2586.00 / 310.32'; changedBy = ''; then = '' }) }  # rules / readiness only, no money (live after the coordinator's exit-test round 2: 304010102 186 + 304010101 52 + 305010302 2)
        elseif ($Batch -eq '31') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-31 (money gates; measured on mipro_b31_measure)
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 21772; wo = '262003121'; totals = '0.00 / 0.00'; changedBy = ''; then = '' }) }  # the one measured order: rules only (V-42), no money
        elseif ($Batch -eq '30') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-30 (money gates; after batch 29)
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '29') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-29 (money gates; after batches 26 / 27)
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '28') { @(@{ id = 4; wo = '252042997'; totals = '6173404.77 / 739076.25'; changedBy = ''; then = '' },  # @@BATCH-28 (money gates; #4 after batch 26)
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },  # #16 like batch 26 (review LOW 6)
            @{ id = 46; wo = '262027502'; totals = '5603.45 / 371.29'; changedBy = ''; then = '' }) }  # #46 = after batch 27 (28 runs after 27)
        elseif ($Batch -eq '25') { @(@{ id = 4; wo = '252042997'; totals = '4573114.02 / 548773.69'; changedBy = ''; then = '' },  # @@BATCH-25 (money gates)
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '24') { @(@{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '22') { @(@{ id = 4; wo = '252042997'; totals = '4573114.02 / 548773.69'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '21') { @(@{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 4; wo = '252042997'; totals = '4573114.02 / 548773.69'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '20') { @(@{ id = 22678; wo = '92030727'; totals = '0.00 / 0.00'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 4; wo = '252042997'; totals = '4573114.02 / 548773.69'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '3347334.05 / 401680.08'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '19') { @(@{ id = 173; wo = '252107706'; totals = '2146587.40 / 256498.37'; changedBy = 'migration 074'; then = '3347334.05 / 401680.08' },
            @{ id = 74; wo = '252065378'; totals = '2505189.26 / 298943.31'; changedBy = ''; then = '' },
            @{ id = 4; wo = '252042997'; totals = '4573114.02 / 548773.69'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '18') { @(@{ id = 74; wo = '252065378'; totals = '2576651.26 / 307518.75'; changedBy = 'migration 073'; then = '2505189.26 / 298943.31' },
            @{ id = 4; wo = '252042997'; totals = '4573114.02 / 548773.69'; changedBy = ''; then = '' },
            @{ id = 172; wo = '262089911'; totals = '1151528.74 / 77084.86'; changedBy = ''; then = '' },
            @{ id = 173; wo = '252107706'; totals = '2146587.40 / 256498.37'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '700208.40 / 84025.00'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '17') { @(@{ id = 172; wo = '262089911'; totals = 'before'; changedBy = ''; then = '' },
            @{ id = 4; wo = '252042997'; totals = 'before'; changedBy = ''; then = '' },
            @{ id = 16; wo = '252113059'; totals = '302521.90 / 35828.98'; changedBy = 'migration 072'; then = '700208.40 / 84025.00' },
            @{ id = 44; wo = '252114862'; totals = '18199.94 / 1159.59'; changedBy = 'migration 072'; then = '16457.94 / 1052.39' },
            @{ id = 45; wo = '262018571'; totals = '1775.40 / 113.08'; changedBy = 'migration 072'; then = '1819.40 / 116.38' },
            @{ id = 46; wo = '262027502'; totals = '5715.00 / 364.00'; changedBy = 'migration 072'; then = '5292.80 / 338.56' },
            @{ id = 47; wo = '262033595'; totals = '1232.40 / 78.48'; changedBy = 'migration 072'; then = '1252.40 / 79.48' },
            @{ id = 49; wo = '262069331'; totals = '45822.00 / 2918.40'; changedBy = 'migration 072'; then = '46279.80 / 2958.21' },
            @{ id = 50; wo = '262075485'; totals = '462.00 / 29.40'; changedBy = 'migration 072'; then = '455.00 / 28.00' },
            @{ id = 51; wo = '262076513'; totals = '52511.60 / 3358.57'; changedBy = 'migration 072'; then = '52511.60 / 3358.57' },
            @{ id = 52; wo = '262084799'; totals = '11880.00 / 756.00'; changedBy = 'migration 072'; then = '11700.00 / 720.00' },
            @{ id = 53; wo = '262084977'; totals = '2398.30 / 153.41'; changedBy = 'migration 072'; then = '2398.30 / 153.41' },
            @{ id = 54; wo = '262085378'; totals = '7959.90 / 506.98'; changedBy = 'migration 072'; then = '8151.90 / 521.13' },
            @{ id = 55; wo = '262085382'; totals = '1980.00 / 126.00'; changedBy = 'migration 072'; then = '1950.00 / 120.00' },
            @{ id = 56; wo = '262085524'; totals = '15967.50 / 1017.00'; changedBy = 'migration 072'; then = '16354.00 / 1045.55' },
            @{ id = 57; wo = '262086449'; totals = '3273.30 / 208.46'; changedBy = 'migration 072'; then = '3336.50 / 212.35' },
            @{ id = 58; wo = '262088399'; totals = '18627.00 / 1186.40'; changedBy = 'migration 072'; then = '19086.00 / 1220.70' },
            @{ id = 59; wo = '262088924'; totals = '2661.20 / 169.99'; changedBy = 'migration 072'; then = '2661.20 / 169.99' },
            @{ id = 60; wo = '262091222'; totals = '31905.60 / 2032.12'; changedBy = 'migration 072'; then = '32672.60 / 2088.52' },
            @{ id = 61; wo = '262091405'; totals = '7375.92 / 469.78'; changedBy = 'migration 072'; then = '7552.92 / 482.78' },
            @{ id = 62; wo = '262097943'; totals = '19932.90 / 1269.58'; changedBy = 'migration 072'; then = '20542.68 / 1314.04' },
            @{ id = 63; wo = '262098372'; totals = '1090.08 / 69.42'; changedBy = 'migration 072'; then = '1107.08 / 70.22' },
            @{ id = 22696; wo = '5540260'; totals = '553.28 / 56.16'; changedBy = 'migration 072'; then = '553.28 / 56.16' },
            @{ id = 173; wo = '252107706'; totals = 'before'; changedBy = ''; then = '' }) }
        elseif ($Batch -eq '15') { @(@{ id = 172; wo = '262089911'; totals = 'before'; changedBy = ''; then = '' },
            @{ id = 44; wo = '252114862'; totals = '18433.62 / 1176.56'; changedBy = 'migration 066'; then = '18199.94 / 1159.59' },
            @{ id = 47; wo = '262033595'; totals = '1435.60 / 93.24'; changedBy = 'migration 066'; then = '1232.40 / 78.48' },
            @{ id = 54; wo = '262085378'; totals = '8163.10 / 521.74'; changedBy = 'migration 066'; then = '7959.90 / 506.98' },
            @{ id = 56; wo = '262085524'; totals = '16170.70 / 1031.76'; changedBy = 'migration 066'; then = '15967.50 / 1017.00' },
            @{ id = 57; wo = '262086449'; totals = '3964.18 / 258.64'; changedBy = 'migration 066'; then = '3273.30 / 208.46' },
            @{ id = 58; wo = '262088399'; totals = '18728.60 / 1193.78'; changedBy = 'migration 066'; then = '18627.00 / 1186.40' },
            @{ id = 59; wo = '262088924'; totals = '2712.00 / 173.68'; changedBy = 'migration 066'; then = '2661.20 / 169.99' },
            @{ id = 63; wo = '262098372'; totals = '1476.16 / 97.46'; changedBy = 'migration 066'; then = '1090.08 / 69.42' }) }
        elseif ($Batch -eq '14') { @(@{ id = 172; wo = '262089911'; totals = '1182610.74 / 78597.06'; changedBy = ''; then = ''
                stages = @{ 'migration 063' = '1174129.74 / 78597.06'; 'migration 070' = '1151528.74 / 77084.86' } }) }
        elseif ($Batch -eq '11' -or $Batch -eq '12' -or $Batch -eq '13') { @(@{ id = 172; wo = '262089911'; totals = 'before'; changedBy = ''; then = '' }) } else { @() })
    $readTotal = {
        param([int]$oid)
        $v = @(& "$mysqlBin\mysql.exe" @auth -N -B -e "SELECT CONCAT(contractor_total, ' / ', consultant_total) FROM work_orders WHERE id = $oid" $targetDb 2>&1 | ForEach-Object { "$_".Trim() } | Where-Object { $_ -ne '' })
        if ($LASTEXITCODE -ne 0 -or $v.Count -ne 1) { return "ERROR($($v -join ' '))" }
        return $v[0]
    }
    # Scope gate (batch 2, review MEDIUM 2): the 011 re-run walks every order, so ANY order other than #172 whose totals
    # or status differ from before the steps stops the batch (#4: status here, its totals by the money gate above and by
    # migration 018). Empty list = gate off (batch 1).
    # Batch 15 (review M1): 065 inserts the header-only rows of the other OLAP jobs (801) of its 4 numbers - a new row of
    # one of those numbers that is header-only (olap_header) with total 0 is the expected insert, not a moved order; any
    # other new row (or one with money) still stops the batch.
    $gateMaxId = 0
    if ($Batch -eq '15') {
        $mx = @(& "$mysqlBin\mysql.exe" @auth -N -B -e "SELECT COALESCE(MAX(id), 0) FROM work_orders" $targetDb 2>&1 | ForEach-Object { "$_".Trim() } | Where-Object { $_ -ne '' })
        if ($LASTEXITCODE -ne 0 -or $mx.Count -ne 1 -or $mx[0] -notmatch '^\d+$') { throw "Scope gate max-id query failed: $($mx -join ' ')" }
        $gateMaxId = [long]$mx[0]
    }
    $readOthers = {
        $moneyGated = $(if ($Batch -eq '2' -or $Batch -eq '4') { '4' } elseif ($Batch -eq '3' -or $Batch -eq '7' -or $Batch -eq '8' -or $Batch -eq '18') { '74' } elseif ($Batch -eq '10') { '74, 173' } elseif ($Batch -eq '19') { '173' } elseif ($Batch -eq '26') { '4' } elseif ($Batch -eq '27') { '46' } elseif ($Batch -eq '20') { '22678' } elseif ($Batch -eq '22' -or $Batch -eq '24') { '0' } elseif ($Batch -eq '15') { '44, 47, 54, 56, 57, 58, 59, 63' } elseif ($Batch -eq '17') { '16, 44, 45, 46, 47, 49, 50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 61, 62, 63, 22696' } elseif ($Batch -eq '36' -or $Batch -eq '37') { '172' } elseif ($Batch -eq '35' -or $Batch -eq '34') { '172' } elseif ($Batch -eq '33') { '172' } else { '0' })   # the order whose totals the money gate follows instead
        $newHeaderRows = $(if ($Batch -eq '15') { " AND NOT (id > $gateMaxId AND operational_stage = 'olap_header' AND contractor_total = 0 AND consultant_total = 0 AND wo_number IN ('262069331', '262076513', '262088399', '262091405'))" } else { '' })
        # batch 29: 085 moves #6 / #8 / #9 / #17 «ready» -> «review» (its own gate follows them); their totals stay gated here
        $statusGated = $(if ($Batch -eq '29') { '6, 8, 9, 17' } else { '0' })
        # @@BATCH-33 (review LOW): #172 is in the scope gate for its STATUS (the money gate reads totals only); its totals stay
        # with its money gate ('money-gate' above). Older batches keep «id <> 172».
        $scopeIds = $(if ($Batch -eq '33') { '1 = 1' } else { 'id <> 172' })
        if ($Batch -eq '35' -or $Batch -eq '34') { $scopeIds = '1 = 1' }   # @@BATCH-35 / 34: as 33 (#172's status in, its totals on the money gate)
        if ($Batch -eq '36') { $scopeIds = '1 = 1' }   # @@BATCH-36: as 34 / 35
        if ($Batch -eq '37') { $scopeIds = '1 = 1' }   # @@BATCH-37: as 36
        $v = @(& "$mysqlBin\mysql.exe" @auth -N -B -e "SELECT id, IF(id IN ($statusGated), 'status-085', status), IF(id IN ($moneyGated), 'money-gate', contractor_total), IF(id IN ($moneyGated), 'money-gate', consultant_total) FROM work_orders WHERE $scopeIds$newHeaderRows ORDER BY id" $targetDb 2>&1 | ForEach-Object { "$_".Trim() } | Where-Object { $_ -ne '' })
        if ($LASTEXITCODE -ne 0 -or $v.Count -eq 0) { throw "Scope gate query failed: $($v -join ' ')" }
        return , $v
    }
    $othersBefore = $null
    if ($Batch -ne '1') {
        $othersBefore = & $readOthers
        Write-Log "GATE scope: $($othersBefore.Count) orders other than #172 recorded before the steps$(if ($Batch -eq '33' -or $Batch -eq '34') { ' (batch 33 / 34: #172 included for its status, its totals on the money gate)' })"
    }
    # @@BATCH-32-BEGIN (readiness gate): id, readiness, carried D-02B, V-33 named the SAP disbursement only (its message ends
    # «SAP.» with no «/» of the as-built) - recorded before the steps; after each step an order may move only if it carried
    # D-02B, and then exactly to min(100, before + 10 (+ 4 when V-33 was SAP only)); 0 before = clamped, may rise less
    $readyBefore = $null
    $readyLast = $null
    # @@BATCH-34 (review MEDIUM 6): the ONLY readiness moves batch 34 accepts, [long]id = @(before, after) exactly - PLACEHOLDER:
    # empty until the coordinator fills it from a measurement on a copy of mi_pro (once the owner approves a copy); empty = no move
    $readyExpected34 = @{ }
    $readReady = {
        $v = @(& "$mysqlBin\mysql.exe" @auth -N -B -e "SELECT o.id, IFNULL(o.readiness_score, -1), EXISTS(SELECT 1 FROM wo_warnings w WHERE w.work_order_id = o.id AND w.rule_code = 'D-02B'), EXISTS(SELECT 1 FROM wo_warnings w WHERE w.work_order_id = o.id AND w.rule_code = 'V-33' AND w.message LIKE '%SAP.' AND w.message NOT LIKE '%/%'), EXISTS(SELECT 1 FROM wo_warnings w WHERE w.work_order_id = o.id AND w.rule_code = 'D-18' AND HEX(LEFT(w.message, 14)) = 'D8ADD8AFD8AF20D986D988D8B920D8A7D984D8B4D8A7D8B1D8B9'), o.wo_number, EXISTS(SELECT 1 FROM wo_ocr_results r WHERE r.work_order_id = o.id AND r.extracted_text LIKE '%--- ASBUILT TABLE (cells) ---%') FROM work_orders o WHERE o.deleted_at IS NULL ORDER BY o.id" $targetDb 2>&1 | ForEach-Object { "$_".Trim() } | Where-Object { $_ -ne '' })
        if ($LASTEXITCODE -ne 0 -or $v.Count -eq 0) { throw "Readiness gate query failed: $($v -join ' ')" }
        $m = @{}
        foreach ($line in $v) { $c = $line -split "`t"; $m[[long]$c[0]] = @{ score = [int]$c[1]; d02b = ($c[2] -eq '1'); sapOnly = ($c[3] -eq '1'); d18 = ($c[4] -eq '1'); wo = "$($c[5])"; scan = ($c[6] -eq '1') } }
        return $m
    }
    $checkReady = {
        param($after)
        $bad = @(); $plus10 = 0; $plus14 = 0; $other = 0; $named = @()
        foreach ($id in $readyBefore.Keys) {
            $b = $readyBefore[$id]
            $a = $(if ($after.ContainsKey($id)) { $after[$id].score } else { $b.score })
            if ($a -eq $b.score) { continue }
            # @@BATCH-35: batch 35 moves no readiness (measured on a private copy, docs/reports/batch35_measure.md) - any move fails
            if ($Batch -eq '35') { $bad += "#$id $($b.score)->$a (batch 35 moves no readiness)"; continue }
            if ($Batch -eq '36') { $bad += "#$id $($b.score)->$a (batch 36 moves no readiness)"; continue }
            if ($Batch -eq '37') { $bad += "#$id $($b.score)->$a (batch 37 moves no readiness)"; continue }   # @@BATCH-37
            # @@BATCH-33: batch 33 moves no readiness (measured on a golden clone) - any move fails the gate, with ONE named
            # exception (coordinator decision 2026-12-11, option 1): #21772 262003121 exactly 64 -> 54 when D-18 «حدد نوع الشارع…»
            # is new on it. Its trench rows 680-682 were created on live at 15:05:36 by «نقل أطوال الكروكي» (audit 2322 / 2323),
            # after batch 32's recalc, so the stored rules predate them; the BASE code alone (1c56bfd9 = live) reproduces the
            # move on mipro_test_b33m_base - not batch 33 (docs\reports\batch33_measure_mi_pro.md). Any other value = FAIL.
            # (the D-18 text «حدد نوع الشارع» is matched in the readiness query as HEX(LEFT(message, 14)) of its UTF-8 bytes:
            # Windows PowerShell 5.1 reads this BOM-less file as ANSI, so a literal Arabic string in the SQL would never match)
            # @@BATCH-34: a readiness move only as $readyExpected34 names it (id, exact before -> after; measured) - listed by name;
            # any other move = FAIL (the scanned-table flag is said for the diagnosis only)
            if ($Batch -eq '34') {
                $e = $readyExpected34[[long]$id]
                if ($null -ne $e -and $b.score -eq $e[0] -and $a -eq $e[1]) { $named += "#$id $($b.wo) $($b.score)->$a (expected, measured)"; continue }
                $bad += "#$id $($b.wo) $($b.score)->$a (batch 34: not an expected move$(if ($null -ne $e) { "; expected $($e[0])->$($e[1])" })$(if ($b.scan) { '; scanned sketch table' }))"; continue
            }
            if ($Batch -eq '33') {
                $an = $(if ($after.ContainsKey($id)) { $after[$id] } else { $null })
                if ($id -eq 21772 -and $b.wo -eq '262003121' -and $b.score -eq 64 -and $a -eq 54 -and -not $b.d18 -and $null -ne $an -and $an.d18) {
                    $named += "#21772 64->54 (D-18 new: trench rows 680-682 after batch 32's recalc)"; continue
                }
                $bad += "#$id $($b.score)->$a (batch 33 moves no readiness$(if ($id -eq 21772) { '; #21772 is allowed only 64->54 with a new D-18' }))"; continue
            }
            if (-not $b.d02b -or $b.score -lt 0) { $bad += "#$id $($b.score)->$a (no D-02B before)"; continue }
            $exp = [math]::Min(100, $b.score + 10 + $(if ($b.sapOnly) { 4 } else { 0 }))
            $okMove = ($a -eq $exp) -or ($b.score -eq 0 -and $a -gt 0 -and $a -le $exp)
            if (-not $okMove) { $bad += "#$id $($b.score)->$a (expected $exp)"; continue }
            if ($a - $b.score -eq 10) { $plus10++ } elseif ($a - $b.score -eq 14) { $plus14++ } else { $other++ }
        }
        if ($Batch -eq '34') {   # @@BATCH-34: an expected move that did not happen = FAIL too (exact before -> after)
            foreach ($id in $readyExpected34.Keys) {
                $e = $readyExpected34[$id]
                $a = $(if ($after.ContainsKey($id)) { $after[$id].score } elseif ($readyBefore.ContainsKey($id)) { $readyBefore[$id].score } else { $null })
                $b0 = $(if ($readyBefore.ContainsKey($id)) { $readyBefore[$id].score } else { $null })
                if ($b0 -ne $e[0] -or $a -ne $e[1]) { $bad += "#$id $b0->$a (batch 34 expected $($e[0])->$($e[1]))" }
            }
        }
        return @{ bad = $bad; plus10 = $plus10; plus14 = $plus14; other = $other; named = $named }
    }
    if ($Batch -eq '32' -or $Batch -eq '33' -or $Batch -eq '34' -or $Batch -eq '35' -or $Batch -eq '36' -or $Batch -eq '37') {   # @@BATCH-33 / 34 / 35: batches 33 and 35 record readiness too (no order may move; 34: its listed moves only)
        $readyBefore = & $readReady
        Write-Log "GATE readiness: $($readyBefore.Count) orders recorded before the steps ($(@($readyBefore.Values | Where-Object { $_.d02b }).Count) carry D-02B)"
    }
    # @@BATCH-32-END
    foreach ($mn in $moneyNeutral) {
        $got = & $readTotal $mn.id
        # 'before' (batch 10, no totals change): the expected figures are the ones read now, and must not move after any step
        if ($mn.totals -eq 'before' -and $got -notlike 'ERROR*') { $mn.totals = $got }
        Write-Log "GATE money #$($mn.id) $($mn.wo) before the steps: totals=$got (expected $($mn.totals))"
        if ($got -ne $mn.totals) {
            $state.result = "ABORTED: order #$($mn.id) $($mn.wo) totals $got are not the expected $($mn.totals) - nothing was applied"
            throw "Money gate: order #$($mn.id) totals $got <> expected $($mn.totals). Nothing was applied."
        }
        $state.notes += "- gate money #$($mn.id) ($($mn.wo)): before the steps $got = expected $($mn.totals)"
    }
    # --- G-2 (engine batch = a batch with a recalc_all step): scripts\g2_compare.ps1 before the steps = a fresh
    #     mipro_test_g2_<pid> (mipro_golden + the pending steps, as tests\run_tests.ps1 step 2d) -> exam_golden.php --compare ->
    #     the clone dropped. Stops the batch ONLY when a baseline-matched certificate line no longer matches (exit 5);
    #     totals / new matches are report only. Exit 9 = SKIP (inputs missing), logged + noted.
    #     Dry run only: -Mode apply runs it through its pre-flight dry run (M1), before anything is written on live.
    if ($Mode -eq 'dryrun' -and @($steps | Where-Object { $_.name -eq 'recalc_all' }).Count -gt 0) {
        Write-Log '=== G-2 golden compare (scripts\g2_compare.ps1: fresh mipro_test_g2_<pid>, rolled back, dropped) ==='
        $g2 = Invoke-Logged 'powershell' @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $PSScriptRoot 'g2_compare.ps1'))
        $g2Line = "$($g2.Lines | Where-Object { $_ -match '^(G-2 (OK|FAILED|REFUSED)|SKIP G-2)' } | Select-Object -Last 1)"
        if ($g2.Code -eq 9) {
            $state.notes += "- G-2 golden compare: SKIP - $g2Line"
        } elseif ($g2.Code -ne 0) {
            $state.notes += "- **G-2 golden compare FAILED (exit $($g2.Code))**: $g2Line"
            $state.result = "ABORTED: G-2 golden compare exit $($g2.Code) - nothing was applied"
            throw "G-2 $(if ($g2.Code -eq 5) { 'exit 5 «تراجع»: سطر كان مطابق في الأساس ما بقاش مطابق، أو أمر محجوز ما اتقاسش' } elseif ($g2.Code -eq 9) { 'exit 9 «SKIP: لم يُقَس»' } else { "فشل (exit $($g2.Code))" }). Nothing was applied."
        } else {
            $state.notes += "- G-2 golden compare: OK - $g2Line"
        }
    }
    # --- the snapshot gate (scripts\lib\gates.ps1), beside the gates above: «before» = now; moves only as the file names them
    $observed = if ($Mode -eq 'dryrun') { Join-Path $root "storage\logs\batch${Batch}_observed_moves.json" } else { '' }
    $gates = Start-LiveGates $targetDb $Batch $gateMoves ($Mode -eq 'apply') $observed
    $oldGateFailed = $false   # money / scope / readiness only, for the agreement line
    Write-Log "=== (3..6) steps on $targetDb ==="
    $failedStep = $null
    $gateCode = 0
    $stepsStarted = $true
    $n = 0
    foreach ($step in $steps) {
        $n++
        Write-Log "--- step $n/$($steps.Count): $($step.name) ---"
        $sw = [System.Diagnostics.Stopwatch]::StartNew()
        $r = Invoke-Logged $php (@((Join-Path $root $step.file)) + $step.args)
        $sw.Stop()
        $summary = ($r.Lines | Where-Object { $_ -match '^(APPLIED|IMPORTED|DRY-RUN|RECALC|REFUSED|FAIL)' } | Select-Object -Last 1)
        $report = ''
        $rl = $r.Lines | Where-Object { $_ -match '^report: (.+)$' } | Select-Object -Last 1
        if ($rl -and $rl -match '^report: (.+)$') {
            $report = $Matches[1].Trim()
            if (Test-Path $report) { $report = (Resolve-Path $report).Path } else { Write-Log "WARNING: step report not found: $report" }
        }
        $state.steps += [ordered]@{ step = $step.name; exit = $r.Code; seconds = [math]::Round($sw.Elapsed.TotalSeconds, 1); summary = "$summary"; report = $report }
        Write-Log "--- step $n EXIT $($r.Code) ($([math]::Round($sw.Elapsed.TotalSeconds, 1))s)$(if ($report) { " report: $report" }) ---"
        if ($step.name -eq 'recalc_all') {
            $state.notes += "- recalc_all: ``$summary``"
            if ($r.Code -eq 3 -or $r.Code -eq 4) {
                $gateCode = $r.Code
                $state.notes += "- **recalc gate failed (exit $($r.Code))** - the recalculation was rolled back; the report lists the orders: ``$report``"
                continue
            }
        }
        if ($r.Code -ne 0) { $failedStep = $step.name; break }
        $newBad = Test-LiveGates $gates $targetDb $step.name   # read before the gates below, so both verdicts exist
        $mnFail = $null
        foreach ($mn in $moneyNeutral) {
            if ($mn.changedBy -eq $step.name) {
                $mn.totals = $mn.then
                # batch 26: the expected move carries its reason (the owner's decision) into the batch report
                if ($mn.reason) { $state.notes += "- gate money #$($mn.id) ($($mn.wo)): expected move at $($step.name) to $($mn.then) - $($mn.reason)" }
            }
            if ($mn.stages -and $mn.stages.ContainsKey($step.name)) { $mn.totals = $mn.stages[$step.name] }
            $got = & $readTotal $mn.id
            Write-Log "GATE money #$($mn.id) $($mn.wo) after $($step.name): totals=$got (expected $($mn.totals))"
            if ($got -ne $mn.totals) { $mnFail = "$($step.name): order #$($mn.id) $($mn.wo) totals $got <> expected $($mn.totals) (money gate)" }
        }
        if ($mnFail) { $oldGateFailed = $true; $failedStep = $mnFail; $state.notes += "- **gate money FAILED** after $mnFail"; break }
        if ($null -ne $othersBefore) {
            $moved = @(Compare-Object -ReferenceObject $othersBefore -DifferenceObject (& $readOthers))
            if ($moved.Count -gt 0) {
                $oldGateFailed = $true
                $failedStep = "$($step.name): $($moved.Count) order row(s) other than #172 changed (scope gate): $(($moved | Select-Object -First 10 | ForEach-Object { "$($_.SideIndicator) $($_.InputObject -replace "`t", ' ')" }) -join '; ')"
                Write-Log "GATE scope FAILED: $failedStep"
                $state.notes += "- **gate scope FAILED** after $failedStep"
                break
            }
            Write-Log "GATE scope after $($step.name): no order other than #172 changed"
        }
        if ($null -ne $readyBefore) {
            $rg = & $checkReady (& $readReady)
            if ($rg.bad.Count -gt 0) {
                $oldGateFailed = $true
                $failedStep = "$($step.name): $($rg.bad.Count) order(s) moved readiness outside the batch $Batch rule (readiness gate): $(($rg.bad | Select-Object -First 10) -join '; ')"
                Write-Log "GATE readiness FAILED: $failedStep"
                $state.notes += "- **gate readiness FAILED** after $failedStep"
                break
            }
            Write-Log "GATE readiness after $($step.name): +10 on $($rg.plus10), +14 on $($rg.plus14), other clamped $($rg.other)$(if (@($rg.named).Count -gt 0) { '; named exception: ' + (@($rg.named) -join '; ') }); every other order unchanged"
            $readyLast = $rg
        }
        # an apply stops at once; a dry run goes on (so the observed measurement is whole) and fails at the end
        if ($newBad.Count -gt 0 -and $Mode -eq 'apply') { $failedStep = "$($step.name): snapshot gate, $($newBad.Count) unnamed move(s)"; $state.notes += "- **gate snapshot FAILED** after $failedStep"; break }
    }
    if ($gateCode -eq 0) {   # a rolled-back recalc (exit 3 / 4) keeps its own code
        $done = Complete-LiveGates $gates $targetDb $oldGateFailed $observed ([bool]$failedStep)
        $state.notes += $done.notes
        if ($done.failure -and -not $failedStep) { $failedStep = $done.failure; $state.notes += "- **gate snapshot FAILED** at the end: $($done.failure)" }
    }
    if (-not $failedStep) {
        foreach ($mn in $moneyNeutral) { $state.notes += "- gate money #$($mn.id) ($($mn.wo)): as expected after every step, ends at $($mn.totals) (OK)" }
        if ($Batch -eq '35' -and $null -ne $readyLast) { $state.notes += "- gate readiness (batch 35): no order's readiness moved after any step ($($readyBefore.Count) orders) (OK)" }
        if ($Batch -eq '34' -and $null -ne $readyLast) { $state.notes += "- gate readiness (batch 34): $(@($readyLast.named).Count) order(s) moved, each one expected (before -> after measured): $(if (@($readyLast.named).Count -gt 0) { @($readyLast.named) -join '; ' } else { 'none' }); every other order unchanged ($($readyBefore.Count) orders) (OK)" }
        elseif ($Batch -eq '36' -and $null -ne $readyLast) { $state.notes += "- gate readiness (batch 36): no order's readiness moved after any step ($($readyBefore.Count) orders) (OK)" }
        elseif ($Batch -eq '37' -and $null -ne $readyLast) { $state.notes += "- gate readiness (batch 37): no order's readiness moved after any step ($($readyBefore.Count) orders) (OK)" }
        elseif ($Batch -eq '33' -and $null -ne $readyLast) { $state.notes += "- gate readiness (batch 33): no order's readiness moved after any step ($($readyBefore.Count) orders)$(if (@($readyLast.named).Count -gt 0) { ' except the named exception: ' + (@($readyLast.named) -join '; ') }) (OK)" }
        elseif ($null -ne $readyBefore -and $null -ne $readyLast) { $state.notes += "- gate readiness: only orders that carried D-02B moved - +10 on $($readyLast.plus10), +14 (V-33 SAP only) on $($readyLast.plus14), clamped at 100 / from 0 on $($readyLast.other); every other order unchanged (OK)" }
        if ($null -ne $othersBefore) { $state.notes += "- gate scope: $($othersBefore.Count) orders other than #172 unchanged (totals + status; a money-gated order's totals follow its money gate) after every step (OK)" }
    }
    foreach ($s in ($steps | Select-Object -Skip $state.steps.Count)) { $state.steps += [ordered]@{ step = $s.name; exit = 'not run'; seconds = ''; summary = ''; report = '' } }

    # --- (7) snapshot AFTER
    Write-Log "=== (7) snapshot AFTER on $targetDb ==="
    $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_snapshot.php'), "batch $Batch $Mode after", $snapAfter)
    $snapOk = ($r.Code -eq 0)

    # the stored findings of the focus orders after the run (code | severity | title | message)
    foreach ($fid in $state.focus_orders) {
        $w = Invoke-Logged $php @((Join-Path $root 'scripts\phase_compare.php'), 'warnings', "$fid")
        $state.notes += ''
        $state.notes += "### Findings of order #$fid after the run"
        $state.notes += ''
        $rows = @($w.Lines | Where-Object { $_ -like 'WARNING_ROW=*' } | ForEach-Object { $_.Substring(12) })
        if ($rows.Count -eq 0) { $state.notes += '- none' } else { foreach ($wr in $rows) { $state.notes += "- $wr" } }
    }

    if ($failedStep) {
        $state.result = "FAILED at $failedStep - the steps before it were applied"
        $exitCode = 1
    } elseif (-not $snapOk) {
        $state.result = 'steps OK, snapshot AFTER failed'
        $exitCode = 1
    } elseif ($gateCode -ne 0) {
        $state.result = "steps OK, recalc gate failed (exit $gateCode) - recalculation rolled back"
        $exitCode = $gateCode
    } else {
        $state.result = 'OK - every step exited 0 and the recalc gates passed'
        $exitCode = 0
    }
    $state.finished_at = Get-Now

    # --- (8) before/after report
    if ($snapOk) {
        $stepsJson = Join-Path $root "storage\logs\batch${Batch}_${Mode}_steps.json"
        [System.IO.File]::WriteAllText($stepsJson, ($state | ConvertTo-Json -Depth 5), $utf8)
        $out = Join-Path $reportsDir "batch${Batch}_${dbTag}_$Mode.md"
        Write-Log "=== (8) report ==="
        $r = Invoke-Logged $php @((Join-Path $root 'scripts\phase_compare.php'), 'compare', $snapBefore, $snapAfter, $stepsJson, $out)
        if ($r.Code -ne 0) {
            Write-Log 'WARNING: writing the before/after report failed (the data steps are not affected).'
            if ($exitCode -eq 0) { $exitCode = 5 }
        }
    }
    Write-Log "RESULT: $($state.result)"
} catch {
    Write-Log "ERROR: $($_.Exception.Message)"
    $exitCode = 1
} finally {
    if ($Mode -eq 'apply' -and $stepsStarted) {
        Write-Log ''
        if ($exitCode -eq 0) {
            Write-Log "Applied on $liveDb (exit 0). Backups taken before any step:"
        } elseif ($exitCode -eq 5) {
            Write-Log "Every data step and gate passed on $liveDb; only the before/after report failed - no restore needed. Backups taken before any step:"
        } else {
            Write-Log "LIVE DB $liveDb may be partially changed (exit $exitCode). Backups taken before any step:"
        }
        Write-Log "  mysqldump (byte-exact, restore-checked): $dumpFile"
        Write-Log "  BackupService: $backupFile"
        Write-FullRollback
    }
    if ($Mode -eq 'apply' -and $liveStopTried) {
        $start = $false
        if (-not $liveStopped) {
            # MEDIUM 5: the stop itself failed - say what state live is in and how to start it
            if (Test-LiveUp) {
                Write-Log "The live server could not be stopped and is still listening on 127.0.0.1:8085 - nothing was applied."
            } else {
                Write-Log "LIVE IS DOWN: the stop failed half-way and nothing listens on 127.0.0.1:8085 - nothing was applied. Start it: $startCmd"
            }
        } elseif (-not $stepsStarted) {
            Write-Log "Nothing was written on $liveDb - the live server is started again on its own code ($livePrev)."
            $start = $true
        } elseif ($exitCode -ne 0 -and $exitCode -ne 5) {
            Write-Log "The live server stays STOPPED until $liveDb is restored (FULL ROLLBACK above) or the result is accepted. Then: $startCmd"
        } elseif (Test-LiveHasBatch) {
            Write-Log "The live copy runs the batch code ($batchSha is an ancestor of $LiveRoot HEAD) - starting it."
            $start = $true
        } else {
            Write-Log "live واقف عمداً. الجاي: scripts\Deploy-Live.ps1 -Commit $batchSha"
            Write-Log "  ($LiveRoot is on $livePrev, which does not contain the batch commit ${batchSha}: its old code must not serve the changed $liveDb."
            Write-Log "   powershell -ExecutionPolicy Bypass -File `"$deployLive`" -Commit $batchSha  -> checks out the commit and starts live, /login 200."
            Write-Log '   If the batch must be undone instead: the FULL ROLLBACK above.)'
            if ($exitCode -eq 0) { $exitCode = 7 }   # applied OK, live deliberately left stopped (Deploy-Live is next)
        }
        if ($start) {
            Write-Log "=== start the live server again (scripts\Start-Live.ps1, $LiveRoot) ==="
            $r = Invoke-Logged 'powershell' @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $startLive, '-LiveRoot', $LiveRoot)
            if ($r.Code -ne 0) {
                Write-Log "ERROR: the live server did not start (exit $($r.Code)). Start it by hand: $startCmd"
                if ($exitCode -eq 0 -or $exitCode -eq 5) { $exitCode = 6 }
            }
        }
        if (-not (Test-LiveUp)) { Write-Log "LIVE STATE: nothing listens on 127.0.0.1:8085 now." }
    }
    if ($Mode -eq 'dryrun') { Write-Log "Dry-run DB $copyDb kept for inspection." }
    if ($null -ne $savedDbName) { $env:MIPRO_DB_NAME = $savedDbName } else { Remove-Item Env:MIPRO_DB_NAME -ErrorAction SilentlyContinue }
    if ($null -ne $savedBackupDir) { $env:MIPRO_BACKUP_DIR = $savedBackupDir } else { Remove-Item Env:MIPRO_BACKUP_DIR -ErrorAction SilentlyContinue }
    Write-Log "=== EXIT $exitCode ==="
    $logWriter.Dispose()
}
exit $exitCode
