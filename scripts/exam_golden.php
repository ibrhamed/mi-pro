<?php
declare(strict_types=1);

/**
 * Accuracy exam of the BOQ engine on the 23 approved HORUS packages (owner 2026-12-10: «أيوه ابدأ»).
 *
 * Ground truth: G:\My Drive\HORUS ACOS  MAQAWELONA\tests\golden\<wo>.json — the approved certificate statement of each
 * package (`expected_statement` {code: [qty, contractor unit, consultant unit]}) and its inputs as structured data
 * (`order.segments` = trench rows, `order.materials` = the package «قائمة المواد» planned / asbuilt + warehouse).
 *
 * ENGINE LEVEL: the inputs are fed as rows (no PDF, no reader), then BoqPreparationService::buildBoq runs exactly as
 * the «إعداد مقايسة» button. Mapping:
 *   segment  → wo_trench_rows (layer, soil, length, lv/mv cables, street_width → protected_width, faradah → use_paver,
 *              tile_type text → code, tileCode()). Any other segment key, or a non-empty pits / micro, stops the order.
 *   material → wo_materials planned_qty = golden `planned` = the «المخطط» column of the package materials list
 *              (pages.materials; e.g. the 252017451 doubt «material list p5 planned 0, actual 7»), taken as MI PRO's
 *              PLANNED (owner 2026-12-09: PLANNED = UDS «الفعلية») — ASSUMPTION, not checked against the UDS screen;
 *              disbursed_qty = `warehouse` (بيان المستودع «المستخدم بالموقع») only, 0 when the package has none.
 *              `asbuilt` is not fed as a row: MI PRO reads «الكمية المنفذة» from the package material-list page
 *              (PackageMaterialList, ADR-154). With --texts=DIR that page's extracted text is fed (see LEVEL below);
 *              without it the engine falls back to planned (V-48) and the cable section measures that cost.
 *   lab (307…, 2021): golden `lab` = the certificate's own lab quantities (21 of 23 files; 4 have none) — feeding it
 *              would hand the engine the answer, and MI PRO takes lab input from the reader. Those certificate lines
 *              are «not_fed», counted outside every accuracy figure and listed apart.
 *
 * SPLIT: held-out orders = docs/exam/held_out.csv when approved, else the PROPOSAL docs/reviewer/team/held_out_proposed.csv.
 * The held-out orders appear only as totals: no line, family or cable detail (CSV included), so they stay unseen.
 *
 * SAFETY: mipro_test ONLY, or a clone named mipro_test_<suffix> (two guards). Each order runs inside one transaction that is ROLLED BACK; if the engine ends
 * the transaction (implicit commit) the run stops at once (exit 4). A CHECKSUM of EVERY base table of the DB before /
 * after must be equal (exit 3 otherwise). Nothing is written to mi_pro or live.
 *
 * Usage (from D:\mi-pro):
 *   $env:MIPRO_DB_NAME='mipro_test'; php scripts/exam_golden.php [--golden=DIR] [--only=WO] [--out=docs/exam/NAME.md]
 *   $env:MIPRO_DB_NAME='mipro_test'; php scripts/exam_golden.php --compare[=<baseline.csv>] [--golden=DIR] [--heldout=PATH]
 *
 * G-2 --compare (scripts/lib/golden_compare.php; default baseline GOLDEN_BASELINE_DEFAULT = the engine-level exam
 *   docs/exam/golden_exam_2026-12-10.csv — compare the same level: no --texts against it): the same run, then every
 *   certificate line that MATCHED in the baseline must still match. Exit 5 = a line went match -> not (right -> wrong),
 *   listed (held-out orders: a count, never a code). REPORT ONLY (never an exit code): new matches, lines that were
 *   already wrong and moved, order totals (owner 2026-12-10: «المهم الإصلاح يغير النتايج إلى الصح»). Exit 9 = SKIP: the
 *   golden folder or the held-out list is missing (the reason is printed; the caller shows SKIP — never a silent pass).
 *   Protected = the development lines the baseline carries (2026-12-10: 16 development orders / 61 matched lines); the
 *   7 held-out orders are NOT protected line by line (totals only, report). An order already holding rows in the DB =
 *   «SKIP for this order» (not a regression). --texts is refused with --compare. Worktrees: the held-out list is not
 *   tracked → SKIP unless --heldout=PATH. Refreshing the baseline (who / when / command): scripts/lib/golden_compare.php.
 *   No run ever writes over the default baseline (its .csv / .md, by real path) — e.g. a plain run on 2026-12-10 is
 *   refused; pass --out=docs/exam/<new name>.md.
 *   Writes no report file unless --out is given (and --out never overwrites the baseline). Called by tests/run_tests.ps1
 *   before the suites (on the fresh clone) and by scripts/apply_batch.ps1 before the steps of an engine batch (a batch with recalc_all).
 * Exit: 0 OK, 2 abort, 3 checksum changed, 4 implicit commit, 5 G-2 regression (or a held-out order skipped), 9 G-2 skipped
 *       (inputs missing, a development order skipped, a golden JSON missing).
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';
require_once $root . '/scripts/lib/golden_compare.php';

use MiPro\AuditLogger;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\ExcelParserService;
use MiPro\MaterialCatalog;
use MiPro\OcrService;
use MiPro\PackageMaterialList;
use MiPro\RulesEngine;
use MiPro\SmartSuggestionEngine;
use MiPro\TrenchCalcEngine;

const EXAM_DB = 'mipro_test';
const CONTRACTS = ['2021' => '4400014765', '2026' => '4400023690'];
const QTY_TOL = 0.01;    // absolute: the certificate prints 2 decimals
const PRICE_TOL = 0.005; // SAR
const NOT_FED = ['2021' => ['307']]; // item families whose input the golden files do not carry (lab results)
const SEGMENT_KEYS = ['layer', 'soil', 'length', 'lv_cables', 'mv_cables', 'street_width', 'faradah', 'tile_type'];
const MATERIAL_KEYS = ['code', 'group', 'desc', 'planned', 'asbuilt', 'warehouse'];

/**
 * HORUS stores the tile type as the official model's text («خلع وإعادة تركيب بلاط أرصفة من نوع الانترلوك»), MI PRO as
 * the item code (TrenchCalcEngine::TILE_TYPES; the three texts = contract_items descriptions of the codes). A text that
 * matches no type stops the order (never a guessed code).
 */
function tileCode(string $t): string
{
    $t = trim($t);
    if ($t === '' || isset(TrenchCalcEngine::TILE_TYPES[$t])) {
        return $t;
    }
    $map = [
        'خلع وإعادة تركيب بلاط أرصفة من نوع الانترلوك' => '306020001',
        'توريد وتركيب بلاط أرصفة سيراميك أوميزايكو'   => '306020005',
        'توريد وتركيب بلاط أرصفة سيراميك أو ميزايكو'  => '306020005',
        'توريد وتركيب بلاط أرصفة خرساني'               => '306020003',
    ];
    if (!isset($map[$t])) {
        throw new RuntimeException("نوع بلاط مش معروف في golden: «{$t}»");
    }
    return $map[$t];
}

function notFed(string $code, string $year): bool
{
    foreach (NOT_FED[$year] ?? [] as $p) {
        if (str_starts_with($code, $p)) {
            return true;
        }
    }
    return false;
}

$golden = 'G:/My Drive/HORUS ACOS  MAQAWELONA/tests/golden';
$out = $root . '/docs/exam/golden_exam_' . date('Y-m-d') . '.md';
$only = null;
$heldOutArg = null; // --heldout=PATH: the held-out list (needed in a worktree: docs/reviewer/team/held_out_proposed.csv is not tracked)
$compare = null; // --compare[=CSV]: G-2 (scripts/lib/golden_compare.php)
$outGiven = false;
$texts = null; // --texts=DIR: <wo>.json = scripts/extract_pdf.py output of the package (feeds its material-list page(s) only)
foreach (array_slice($argv ?? [], 1) as $a) {
    if (str_starts_with($a, '--golden=')) {
        $golden = substr($a, 9);
    } elseif (str_starts_with($a, '--out=')) {
        $rel = str_replace('\\', '/', ltrim(substr($a, 6), '/\\'));
        if (!preg_match('#^docs/exam/[A-Za-z0-9_\-]+\.md$#', $rel)) {
            fwrite(STDERR, "ABORT: --out must be docs/exam/NAME.md (got '{$rel}')\n");
            exit(2);
        }
        $out = $root . '/' . $rel;
        $outGiven = true;
    } elseif ($a === '--compare') {
        $compare = $root . '/' . GOLDEN_BASELINE_DEFAULT;
    } elseif (str_starts_with($a, '--compare=')) {
        $compare = substr($a, 10);
    } elseif (str_starts_with($a, '--heldout=')) {
        $heldOutArg = substr($a, 10);
    } elseif (str_starts_with($a, '--texts=')) {
        $texts = rtrim(substr($a, 8), '/\\');
    } elseif (str_starts_with($a, '--only=')) {
        $only = substr($a, 7);
    }
}
$csvOut = preg_replace('/\.md$/', '.csv', $out);
// M-2: never write over a baseline (the default one in every mode — a plain run on its date would name the same file —
// and the --compare one), by real path, its .csv or its .md
$normPath = static fn(string $p): string => strtolower(str_replace('\\', '/', realpath($p) ?: $p));
// (a --compare run without --out writes no file: nothing to guard)
foreach ($compare !== null && !$outGiven ? [] : array_filter([$root . '/' . GOLDEN_BASELINE_DEFAULT, $compare !== null ? (is_file($compare) ? $compare : $root . '/' . $compare) : null]) as $bl) {
    foreach ([$bl, (string)preg_replace('/\.csv$/', '.md', $bl)] as $blFile) {
        if ($normPath($blFile) === $normPath((string)$csvOut) || $normPath($blFile) === $normPath($out)) {
            fwrite(STDERR, 'ABORT: the report would overwrite the baseline ' . $blFile . " — pass --out=docs/exam/<new name>.md\n");
            exit(2);
        }
    }
}
if ($compare !== null && $texts !== null) {
    // L-5: the baseline is the engine level (no material-list text); a --texts run is another level
    fwrite(STDERR, "ABORT: --texts cannot be used with --compare (the baseline is the engine level, no --texts)\n");
    exit(2);
}
$baseline = null;
if ($compare !== null) {
    // G-2: a missing input = SKIP with the reason (exit 9), never a silent pass nor a failure
    if (!is_dir($golden)) {
        fwrite(STDOUT, "SKIP G-2: golden folder not found ({$golden})\n");
        exit(9);
    }
    $hoProbe = $heldOutArg ?? (is_file($root . '/docs/exam/held_out.csv') ? $root . '/docs/exam/held_out.csv' : $root . '/docs/reviewer/team/held_out_proposed.csv');
    if (!is_file($hoProbe)) {
        fwrite(STDOUT, "SKIP G-2: held-out list not found ({$hoProbe}; pass --heldout=PATH)\n");
        exit(9);
    }
    if (!is_file($compare) && is_file($root . '/' . $compare)) {
        $compare = $root . '/' . $compare;
    }
    try {
        $baseline = goldenBaselineRead($compare); // read BEFORE anything is written
    } catch (Throwable $e) {
        fwrite(STDERR, 'ABORT: ' . $e->getMessage() . "\n");
        exit(2);
    }
}

$config = require $root . '/config/config.php';
// mipro_test, or a clone of it named mipro_test_<suffix> (a worktree's own copy while the main test run holds mipro_test)
$examDb = (string)($config['db']['name'] ?? '');
if (preg_match('/^' . EXAM_DB . '(_[a-z0-9_]+)?$/', $examDb) !== 1) {
    fwrite(STDERR, "ABORT: the exam runs on '" . EXAM_DB . "' (or a mipro_test_<suffix> clone) only (got '" . ($config['db']['name'] ?? '?') . "'). Set MIPRO_DB_NAME=" . EXAM_DB . "\n");
    exit(2);
}
$pdo = Database::connect($config['db']);
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $examDb) {
    fwrite(STDERR, "ABORT: connected DB is not " . $examDb . "\n");
    exit(2);
}

$heldOutFile = $heldOutArg ?? (is_file($root . '/docs/exam/held_out.csv') ? $root . '/docs/exam/held_out.csv' : $root . '/docs/reviewer/team/held_out_proposed.csv');
if (!is_file($heldOutFile)) {
    // never a silent «all development»: the held-out orders would be shown line by line
    fwrite(STDERR, "ABORT: held-out list not found ({$heldOutFile}). Pass --heldout=PATH\n");
    exit(2);
}
$heldOutProposed = !str_ends_with(str_replace('\\', '/', $heldOutFile), 'docs/exam/held_out.csv');
$heldOut = [];
if (is_file($heldOutFile) && ($fh = fopen($heldOutFile, 'r')) !== false) {
    $hdr = array_map(static fn($h) => trim((string)$h, "\xEF\xBB\xBF \t"), (array)fgetcsv($fh));
    while (($row = fgetcsv($fh)) !== false) {
        $r = array_combine($hdr, array_slice(array_pad($row, count($hdr), ''), 0, count($hdr)));
        if (!isset($r['decision']) || $r['decision'] === 'held_out') {
            $heldOut[trim((string)$r['wo_number']) . '|' . trim((string)$r['wo_type'])] = true;
        }
    }
    fclose($fh);
}
$files = glob($golden . '/*.json') ?: [];
$files = array_values(array_filter($files, static fn(string $f): bool => ctype_digit(basename($f, '.json'))));
$goldenWos = array_map(static fn(string $f): string => basename($f, '.json'), $files); // G-2: a baseline order with no JSON = SKIP (9)
sort($files);
if ($only !== null) {
    $files = array_values(array_filter($files, static fn(string $f): bool => basename($f, '.json') === $only));
}
if ($files === []) {
    fwrite(STDERR, "ABORT: no golden files in {$golden}\n");
    exit(2);
}

// every base table of the DB (the engine writes wo_warnings, archives, decisions … — all must come back unchanged)
$TABLES = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")
    ->fetchAll(PDO::FETCH_COLUMN);
$checksum = static function () use ($pdo, $TABLES): array {
    $r = [];
    foreach ($TABLES as $t) {
        $row = $pdo->query("CHECKSUM TABLE `{$t}`")->fetch(PDO::FETCH_ASSOC);
        $r[$t] = (string)($row['Checksum'] ?? '');
    }
    return $r;
};
// tables keyed by work_order_id: the order must have no row in any of them (the exam needs an empty order)
$WO_TABLES = $pdo->query("SELECT c.TABLE_NAME FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
                          ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
                          WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'work_order_id' ORDER BY c.TABLE_NAME")
    ->fetchAll(PDO::FETCH_COLUMN);
$IGNORE_FOR_EMPTY = ['audit_events', 'wo_status_log']; // history of the header row itself, read by nothing in buildBoq
$before = $checksum();

$catRepo = new CatalogRepository($pdo);
$boqRepo = new BoqRepository($pdo);
$audit = new AuditLogger($pdo);
$parser = new ExcelParserService($pdo, $catRepo, $boqRepo);
$ocr = new OcrService($pdo);
$trench = new TrenchCalcEngine($pdo, $catRepo, $boqRepo);
$smart = new SmartSuggestionEngine($pdo, $catRepo, $boqRepo, $audit);
$prep = new BoqPreparationService($pdo, new DocumentRepository($pdo, $root), $parser, $ocr, $trench, $boqRepo, new RulesEngine($pdo), $audit, $smart);
$adminId = (int)($pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn() ?: 1);

$results = [];
$csv = [['wo', 'type', 'partition', 'code', 'status', 'exp_qty', 'got_qty', 'exp_cu', 'got_cu', 'exp_cc', 'got_cc', 'exp_value', 'got_value', 'suggested_only']];

foreach ($files as $f) {
    $res = ['wo' => basename($f, '.json'), 'type' => '?', 'year' => '?', 'partition' => '?', 'error' => null, 'doubts' => [],
            'lines' => [], 'summary' => [], 'created' => false, 'skipped' => null, 'materials' => [], 'exp_total' => 0.0, 'engine_total' => null, 'stmt_total' => 0.0];
    $g = json_decode((string)file_get_contents($f), true);
    if (!is_array($g) || !isset($g['order'], $g['expected_statement'])) {
        $res['error'] = 'ملف golden مش مقروء (JSON بايظ أو ناقص order / expected_statement)';
        $results[] = $res;
        fwrite(STDOUT, "{$res['wo']}  {$res['error']}\n");
        continue;
    }
    $o = $g['order'];
    $wo = (string)$o['wo_number'];
    $type = (string)$o['wo_type'];
    $year = (string)$o['contract'];
    $contract = CONTRACTS[$year] ?? '';
    $res = array_merge($res, ['wo' => $wo, 'type' => $type, 'year' => $year,
        'partition' => isset($heldOut[$wo . '|' . $type]) ? 'held_out' : 'development',
        'doubts' => $g['doubts'] ?? [], 'materials' => $o['materials'] ?? [],
        'stmt_total' => (float)($g['statement_totals']['total'] ?? 0), 'list' => null]);

    $pdo->beginTransaction();
    try {
        if ($contract === '') {
            throw new RuntimeException("عقد مش معروف «{$year}»");
        }
        if (($o['pits'] ?? []) !== [] || ($o['micro'] ?? []) !== []) {
            throw new RuntimeException('الملف فيه pits / micro، والامتحان لسه ما بيدخّلهمش');
        }
        $st = $pdo->prepare('SELECT id FROM work_orders WHERE wo_number = :n AND wo_type = :t AND contract_no = :c AND deleted_at IS NULL LIMIT 1');
        $st->execute([':n' => $wo, ':t' => $type, ':c' => $contract]);
        $id = (int)($st->fetchColumn() ?: 0);
        if ($id === 0) {
            $pdo->prepare("INSERT INTO work_orders (wo_number, wo_type, contract_no, price_year, location, region, status, contractor_total, consultant_total, created_by)
                           VALUES (:n, :t, :c, :y, '', :r, 'review', 0, 0, :u)")
                ->execute([':n' => $wo, ':t' => $type, ':c' => $contract, ':y' => (int)$year, ':r' => (string)($o['region'] ?? ''), ':u' => $adminId]);
            $id = (int)$pdo->lastInsertId();
            $res['created'] = true;
        }
        foreach ($WO_TABLES as $t) {
            if (in_array($t, $IGNORE_FOR_EMPTY, true)) {
                continue;
            }
            $c = $pdo->prepare("SELECT COUNT(*) FROM `{$t}` WHERE work_order_id = :id");
            $c->execute([':id' => $id]);
            if ((int)$c->fetchColumn() > 0) {
                // code 77: G-2 shows it as «SKIP for this order», never as a regression (M-3)
                throw new RuntimeException("الأمر عنده صفوف في {$t} على " . $examDb . ' — اتساب (الامتحان محتاج أمر فاضي)', 77);
            }
        }

        foreach ($o['segments'] as $s) {
            $unknown = array_diff(array_keys($s), SEGMENT_KEYS);
            if ($unknown !== []) {
                throw new RuntimeException('مقطع فيه حقول الامتحان ما بيدخّلهاش: ' . implode('، ', $unknown));
            }
            $trench->addTrenchRow($id, [
                'street_layer'    => (string)$s['layer'],
                'soil_type'       => (string)($s['soil'] ?? 'عاديه'),
                'lv_cables'       => (int)($s['lv_cables'] ?? 0),
                'mv_cables'       => (int)($s['mv_cables'] ?? 0),
                'length_m'        => (string)$s['length'],
                'protected_width' => isset($s['street_width']) ? (string)$s['street_width'] : null,
                'use_paver'       => !empty($s['faradah']),
                'tile_type'       => tileCode((string)($s['tile_type'] ?? '')),
                'notes'           => 'golden exam (rolled back)',
            ], [], !empty($s['faradah']) ? ['source' => 'template'] : []); // migration 090: the package's «فرادة» cell (a no-op without the column)
        }
        $insM = $pdo->prepare('INSERT INTO wo_materials (work_order_id, document_id, material_code, description, unit, disbursed_qty, returned_qty, net_qty, planned_qty, unit_cost, notes)
                               VALUES (:id, NULL, :code, :d, :u, :dis, 0, :dis2, :pl, 0, :n)');
        foreach ($o['materials'] as $m) {
            $unknown = array_diff(array_keys($m), MATERIAL_KEYS);
            if ($unknown !== []) {
                throw new RuntimeException('مادة فيها حقول الامتحان ما بيدخّلهاش: ' . implode('، ', $unknown));
            }
            $code = (string)$m['code'];
            $wh = isset($m['warehouse']) ? (float)$m['warehouse'] : 0.0;
            $insM->execute([':id' => $id, ':code' => $code, ':d' => MaterialCatalog::catalogDescription($code) ?: (string)($m['desc'] ?? ''),
                ':u' => MaterialCatalog::unitOf(['material_code' => $code, 'unit' => 'EA']), ':dis' => $wh, ':dis2' => $wh,
                ':pl' => (float)($m['planned'] ?? 0), ':n' => 'golden exam (rolled back) · asbuilt=' . (float)($m['asbuilt'] ?? 0)]);
        }

        // LEVEL «material list»: the package text as MI PRO stores it at intake (scripts/extract_pdf.py, «--- PAGE n ---»
        // blocks), its material-list page(s) ONLY (golden pages.materials) — never the statement page (= the answer).
        if ($texts !== null) {
            $tf = $texts . '/' . $wo . '.json';
            $mp = array_map('intval', (array)($g['pages']['materials'] ?? []));
            // the guard is in code, not in the golden data: a material-list page that is also a statement page is dropped
            $mpShared = array_values(array_intersect($mp, array_map('intval', (array)($g['pages']['statement'] ?? []))));
            $mp = array_values(array_diff($mp, $mpShared));
            $tj = is_file($tf) ? json_decode((string)file_get_contents($tf), true) : null;
            if ($mp === []) {
                $res['list'] = ['fed' => false, 'why' => $mpShared !== [] ? 'صفحة القائمة هي صفحة البيان (ص' . implode('،', $mpShared) . ') فاتشالت' : 'golden ما فيهوش صفحة قائمة مواد'];
            } elseif (!is_array($tj) || empty($tj['ok'])) {
                $res['list'] = ['fed' => false, 'why' => 'نص الحزمة مش مستخرج' . (is_array($tj) && isset($tj['error']) ? ' (' . $tj['error'] . ')' : '')];
            } else {
                $blocks = preg_split('/^(?=--- PAGE \d+)/mu', (string)$tj['text']) ?: [];
                $keep = [];
                foreach ($blocks as $bl) {
                    if (preg_match('/^--- PAGE (\d+)/u', $bl, $mm) && in_array((int)$mm[1], $mp, true)) {
                        $keep[] = rtrim($bl);
                    }
                }
                $pdo->prepare("INSERT INTO wo_documents (work_order_id, mime_type, original_name, stored_name, uploaded_by, parse_status)
                               VALUES (:id, 'application/pdf', :o, 'golden-exam-rolled-back', :u, 'ocr_done')")
                    ->execute([':id' => $id, ':o' => basename((string)$g['file']) . ' (ص' . implode('،', $mp) . ')', ':u' => $adminId]);
                $docId = (int)$pdo->lastInsertId();
                $txt = implode("\n", $keep);
                $pdo->prepare("INSERT INTO wo_ocr_results (work_order_id, document_id, engine, extracted_text, confidence) VALUES (:id, :d, 'native-pdf', :t, 90)")
                    ->execute([':id' => $id, ':d' => $docId, ':t' => $txt]);
                $pl = PackageMaterialList::fromOcrResults([['id' => 1, 'document_id' => $docId, 'extracted_text' => $txt]]);
                $res['list'] = ['fed' => true, 'found' => $pl['found'], 'rows' => count($pl['rows']),
                    'unreadable' => array_map(static fn($u) => trim((string)preg_replace('/مستند #\d+\s*/u', '', (string)$u)), $pl['unreadable']),
                    'why' => $keep === [] ? 'صفحة القائمة مش في النص المستخرج'
                        : (!$pl['found'] && $pl['unreadable'] === [] ? 'الصفحة مش متعرفة كقائمة مواد: عناوين «Material List / Actual Quantity / Planned Quantity» مش في النص المستخرج (حدّ في القارئ، مش في الامتحان)' : '')
                        . ($mpShared !== [] ? ($keep === [] ? '' : '؛ ') . 'ص' . implode('،', $mpShared) . ' اتشالت لأنها صفحة البيان' : '')];
            }
        }

        $res['summary'] = $prep->buildBoq($id, $adminId, 'admin');

        $items = $boqRepo->listByOrder($id);
        $got = [];
        foreach (CalculationEngine::countedItems($items) as $b) {
            $k = trim((string)$b['item_code']);
            $got[$k] ??= ['qty' => 0.0, 'cu' => [], 'cc' => [], 'value' => 0.0];
            $got[$k]['qty'] += (float)$b['quantity'];
            $got[$k]['value'] += (float)$b['contractor_line_total'];
            $got[$k]['cu'][number_format((float)$b['contractor_unit_price'], 2, '.', '')] = (float)$b['contractor_unit_price'];
            $got[$k]['cc'][number_format((float)$b['consultant_unit_price'], 2, '.', '')] = (float)$b['consultant_unit_price'];
        }
        // what the engine still proposes (site questions / suggest-only) — a missing line it at least asks about
        $wst = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        $wst->execute([':id' => $id]);
        $orderRow = $wst->fetch(PDO::FETCH_ASSOC) ?: [];
        $sugg = [];
        foreach ($smart->buildSuggestions($orderRow, $items, $parser->listMaterials($id), [], TrenchCalcEngine::calcRows($trench->listTrenchRows($id)), []) as $sg) {
            $sugg[trim((string)($sg['item_code'] ?? $sg['code'] ?? ''))] = true;
        }

        $exp = $g['expected_statement'];
        foreach ($exp as $code => $e3) {
            if (!is_array($e3) || count($e3) !== 3) {
                throw new RuntimeException("بند الشهادة {$code} مش بالشكل [كمية، سعر مقاول، سعر استشاري]");
            }
        }
        foreach ($exp as $code => [$q, $cu, $cc]) {
            $code = (string)$code;
            $gl = $got[$code] ?? null;
            // one price per code: several distinct prices for one code is a price difference on its own
            $gcu = $gl === null ? null : (count($gl['cu']) === 1 ? reset($gl['cu']) : null);
            $gcc = $gl === null ? null : (count($gl['cc']) === 1 ? reset($gl['cc']) : null);
            if ($gl === null) {
                $status = notFed($code, $year) ? 'not_fed' : 'missing';
            } else {
                $qOk = abs($gl['qty'] - (float)$q) <= QTY_TOL;
                $pOk = $gcu !== null && $gcc !== null && abs($gcu - (float)$cu) <= PRICE_TOL && abs($gcc - (float)$cc) <= PRICE_TOL;
                $status = $qOk && $pOk ? 'match' : (!$qOk && !$pOk ? 'qty+price' : (!$qOk ? 'qty' : 'price'));
            }
            $res['lines'][] = ['code' => $code, 'status' => $status, 'exp_q' => (float)$q, 'got_q' => $gl['qty'] ?? null,
                'exp_cu' => (float)$cu, 'got_cu' => $gcu, 'exp_cc' => (float)$cc, 'got_cc' => $gcc,
                'exp_v' => round((float)$q * (float)$cu, 2), 'got_v' => $gl !== null ? round($gl['value'], 2) : 0.0, 'sugg' => isset($sugg[$code])];
        }
        foreach ($got as $code => $gl) {
            if (!array_key_exists($code, $exp)) {
                $res['lines'][] = ['code' => (string)$code, 'status' => 'extra', 'exp_q' => 0.0, 'got_q' => $gl['qty'], 'exp_cu' => null,
                    'got_cu' => count($gl['cu']) === 1 ? reset($gl['cu']) : null, 'exp_cc' => null,
                    'got_cc' => count($gl['cc']) === 1 ? reset($gl['cc']) : null, 'exp_v' => 0.0, 'got_v' => round($gl['value'], 2), 'sugg' => false];
            }
        }
        $res['engine_total'] = round(array_sum(array_column($got, 'value')), 2);
    } catch (Throwable $e) {
        $res['error'] = $e->getMessage();
        if ($e->getCode() === 77) {
            $res['skipped'] = "golden order has rows in the DB ({$examDb}, a copy of mipro_golden): " . $e->getMessage() . ' → SKIP for this order';
        }
        $frame = null;
        foreach ($e->getTrace() as $t) { // the frames inside src/ = where the engine failed, innermost first
            if (isset($t['file']) && str_contains(str_replace('\\', '/', $t['file']), '/src/')) {
                $frame = ($frame === null ? '' : $frame . ' ← ') . basename($t['file']) . ':' . $t['line'];
            }
        }
        $res['error'] .= $frame !== null ? " (at {$frame})" : '';
        $res['lines'] = [];
    } finally {
        if (!$pdo->inTransaction()) {
            // the engine ended our transaction (implicit commit): what follows would stay in the DB — stop now
            fwrite(STDERR, "ABORT: the transaction was ended inside the engine on {$wo}/{$type} (implicit commit). "
                . "Rows of this order may have stayed in " . $examDb . " — check the checksum. No report written.\n");
            exit(4);
        }
        $pdo->rollBack();
    }
    $res['exp_total'] = round(array_sum(array_map(static fn($l) => $l['status'] === 'not_fed' ? 0.0 : $l['exp_v'], $res['lines'])), 2);
    if ($res['partition'] === 'development') { // held-out lines stay unseen, also in the CSV
        foreach ($res['lines'] as $l) {
            $csv[] = [$wo, $type, $res['partition'], $l['code'], $l['status'], $l['exp_q'], $l['got_q'], $l['exp_cu'], $l['got_cu'],
                $l['exp_cc'], $l['got_cc'], $l['exp_v'], $l['got_v'], $l['sugg'] ? 1 : 0];
        }
    }
    $results[] = $res;
    fwrite(STDOUT, sprintf("%s/%s  %s\n", $wo, $type, $res['error'] ?? ('lines ' . count($res['lines']) . ' · engine ' . number_format((float)$res['engine_total'], 2) . ' / expected ' . number_format($res['exp_total'], 2))));
}

$after = $checksum();
$changed = array_keys(array_filter($TABLES === [] ? [] : array_combine($TABLES, $TABLES), static fn($t) => $before[$t] !== $after[$t]));
$clean = $changed === [];

// ---------- report ----------
$fmt = static fn(?float $v): string => $v === null ? '—' : number_format($v, 2);
$STATUSES = ['match', 'qty', 'price', 'qty+price', 'missing', 'extra', 'not_fed'];
$byStatus = static function (array $lines) use ($STATUSES): array {
    $c = array_fill_keys($STATUSES, 0);
    foreach ($lines as $l) {
        $c[$l['status']]++;
    }
    return $c;
};
$agg = static function (array $rs) use ($byStatus): array {
    $lines = $rs === [] ? [] : array_merge(...array_map(static fn($r) => $r['lines'], $rs));
    $c = $byStatus($lines);
    $expLines = $c['match'] + $c['qty'] + $c['price'] + $c['qty+price'] + $c['missing']; // not_fed outside, extra not a certificate line
    $exp = 0.0;
    $got = 0.0;
    $lineErr = 0.0;
    foreach ($lines as $l) {
        if ($l['status'] === 'not_fed') {
            continue;
        }
        $exp += $l['exp_v'];
        $got += $l['got_v'];
        $lineErr += abs($l['got_v'] - $l['exp_v']);
    }
    $netErr = array_sum(array_map(static fn($r) => abs((float)$r['engine_total'] - $r['exp_total']), $rs));
    // median of the per-order line-level error (each order weighs the same — one big order cannot carry the figure)
    $perOrder = [];
    foreach ($rs as $r) {
        $e = 0.0;
        $x = 0.0;
        foreach ($r['lines'] as $l) {
            if ($l['status'] !== 'not_fed') {
                $e += abs($l['got_v'] - $l['exp_v']);
                $x += $l['exp_v'];
            }
        }
        if ($x > 0) {
            $perOrder[] = 100 * $e / $x;
        }
    }
    sort($perOrder);
    $n = count($perOrder);
    $median = $n === 0 ? 0.0 : ($n % 2 ? $perOrder[intdiv($n, 2)] : ($perOrder[$n / 2 - 1] + $perOrder[$n / 2]) / 2);
    $exact = count(array_filter($rs, static function ($r) {
        foreach ($r['lines'] as $l) {
            if (!in_array($l['status'], ['match', 'not_fed'], true)) {
                return false;
            }
        }
        return $r['lines'] !== [];
    }));
    return ['orders' => count($rs), 'exact_orders' => $exact, 'c' => $c, 'exp_lines' => $expLines,
            'line_acc' => $expLines > 0 ? 100 * $c['match'] / $expLines : 0.0, 'exp' => $exp, 'got' => $got,
            'line_err' => $exp > 0 ? 100 * $lineErr / $exp : 0.0, 'median_err' => $median, 'net_err' => $exp > 0 ? 100 * $netErr / $exp : 0.0];
};

$ok = array_values(array_filter($results, static fn($r) => $r['error'] === null));
$errors = array_values(array_filter($results, static fn($r) => $r['error'] !== null));
$dev = array_values(array_filter($ok, static fn($r) => $r['partition'] === 'development'));
$held = array_values(array_filter($ok, static fn($r) => $r['partition'] === 'held_out'));
$parts = ['المحجوزة (held_out)' => $held, 'التطوير (development)' => $dev, 'الكل' => $ok];

$L = [];
$L[] = '# امتحان دقة المحرك على حزم HORUS المعتمدة — ' . date('Y-m-d H:i');
$L[] = '';
$L[] = '> **قراءة بس للنتيجة.** اتشغّل على `' . $examDb . '`، وكل أمر جوّه transaction رجعت (rollback). ما اتكتبش حاجة في `mi_pro` ولا الحي.';
$L[] = '> **فحص السلامة:** checksum لكل جداول القاعدة (' . count($TABLES) . ' جدول) قبل وبعد: ' . ($clean ? '**متطابق ✓**' : '**مختلف ✗ — ' . implode('، ', $changed) . '**') . '.';
$L[] = '> **المستوى: المحرك' . ($texts === null ? '.** المدخلات صفوف (المقاطع والمواد من `order` في ملف golden)، من غير PDF ولا قارئ.' : ' + قائمة المواد.** المدخلات صفوف (المقاطع والمواد من `order` في ملف golden)، ومعاها نص صفحة قائمة المواد من PDF الحزمة (`scripts/extract_pdf.py`)، من غير قارئ تاني.') . ' والتشغيل هو نفس زرار «إعداد مقايسة» (`BoqPreparationService::buildBoq`).';
$L[] = '> **المصدر:** `' . $golden . '` (الإجابة = بيان الشهادة المعتمدة لكل حزمة). السكريبت: `scripts/exam_golden.php`. التفاصيل بند بند (التطوير بس): `' . basename($csvOut) . '`.';
$L[] = '> **التقسيمة:** المحجوزة من `' . (str_starts_with(str_replace('\\', '/', $heldOutFile), str_replace('\\', '/', $root) . '/') ? substr(str_replace('\\', '/', $heldOutFile), strlen($root) + 1) : basename($heldOutFile)) . '` (' . count($heldOut) . ' أمر' . ($heldOutProposed ? '، **مقترحة ولسه ما اتعتمدتش**' : '') . ')، والباقي تطوير. رقم الدقة الرسمي = المحجوزة، وبتظهر إجماليات بس من غير تفاصيل بنود.';
$L[] = '> **مستوى قائمة المواد:** ' . ($texts === null ? '**مش متدخلة** (من غير `--texts`): المحرك ما عندوش «الكمية المنفذة» فبيرجع للمخطط (V-48).' : '**متدخلة**: نص صفحة «قائمة المواد» بس من الحزمة (`scripts/extract_pdf.py`، صفحات `pages.materials`)، من غير صفحة البيان. والمحرك بيقرا منها «الكمية المنفذة» (`PackageMaterialList`، ADR-154).') . '';
$L[] = '> **ما اتدخلش في المحرك:** (2) نتايج المختبر (307): `lab` في golden هو كميات الشهادة نفسها (21 من 23)، فإدخاله يبقى نقل للإجابة، ومدخل المختبر في MI PRO بييجي من القارئ. بنود 307 حالتها `not_fed` وبرّه كل الأرقام.';
$L[] = '> **افتراض:** `planned` في golden = عمود «المخطط» في قائمة مواد الحزمة، واتاخد على إنه PLANNED بتاع MI PRO («الفعلية» في UDS). ما اتطابقش مع شاشة UDS نفسها. والمصروف = بيان المستودع بس.';
$L[] = '';
$L[] = '## الخلاصة';
$L[] = '';
$L[] = '| المجموعة | أوامر | مطابقة بالكامل | دقة البنود | **خطأ البنود المطلق** | وسيط خطأ الأمر | خطأ الصافي لكل أمر | مطابق | كمية | سعر | كمية+سعر | ناقص | زيادة | مش متدخل | المتوقع | المحرك |';
$L[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|';
foreach ($parts as $name => $rs) {
    $a = $agg($rs);
    $c = $a['c'];
    $L[] = sprintf('| %s | %d | %d | %.1f%% | **%.1f%%** | %.1f%% | %.1f%% | %d | %d | %d | %d | %d | %d | %d | %s | %s |', $name, $a['orders'], $a['exact_orders'],
        $a['line_acc'], $a['line_err'], $a['median_err'], $a['net_err'], $c['match'], $c['qty'], $c['price'], $c['qty+price'], $c['missing'], $c['extra'], $c['not_fed'],
        $fmt($a['exp']), $fmt($a['got']));
}
$L[] = sprintf('| أوامر فيها خطأ تشغيل | %d | | | | | | | | | | | | | | |', count($errors));
$L[] = '';
if ($texts !== null) {
    $lc = static fn(array $rs): string => count(array_filter($rs, static fn($r) => !empty($r['list']['found']))) . ' من ' . count($rs);
    $L[] = '- **قائمة المواد اتقرت في:** ' . implode('، ', array_map(static fn($n) => $n . ' ' . $lc($parts[$n]), array_keys($parts)))
        . '. الأمر اللي قائمته ما اتقراتش رقمه زي مستوى المحرك بالظبط (المخطط، V-48). والصفحة اللي اتدخلت هي صفحة الحزمة المعتمدة لوحدها، فده أفضل حالة، مش تمثيل للاستلام الحقيقي.';
}
$L[] = '- **دقة البنود** = المطابق ÷ بنود الشهادة (من غير `not_fed`).';
$L[] = '- **خطأ البنود المطلق** (الرقم الأساسي) = مجموع |المحرك − الشهادة| لكل بند، والزيادة محسوبة، ÷ مجموع الشهادة. الفروق ما بتلغيش بعضها.';
$L[] = '- **وسيط خطأ الأمر** = وسيط خطأ البنود المطلق محسوب لكل أمر لوحده، فكل أمر ليه نفس الوزن (أمر 252017451 لوحده حوالي 90% من قيمة التطوير).';
$L[] = '- **خطأ الصافي لكل أمر** = مجموع |إجمالي المحرك − إجمالي الشهادة| لكل أمر ÷ مجموع الشهادة. الفروق جوّه الأمر بتلغي بعضها، فده للعلم بس.';
$L[] = '- المطابقة: الكمية ±' . QTY_TOL . '، والسعر ±' . PRICE_TOL . ' ريال. ولو الكود له أكتر من سعر، بيتحسب فرق سعر.';
$L[] = '';

// ----- diagnostics: development orders only -----
$FAM = ['301' => 'الحفر والردم', '302' => 'الحفر اليدوي / الفتحات', '304' => 'تمديد الكابلات', '305' => 'النهايات والوصلات',
        '306' => 'الإعادة والأسفلت والبلاط', '307' => 'المختبر', '308' => 'القواعد', '309' => 'المعدات', '310' => 'التأريض',
        '311' => 'الاختبارات', '201' => 'أعمال 201', '501' => 'العدادات', '502' => 'العدادات', '503' => 'العدادات',
        '504' => 'العدادات', '505' => 'العدادات', '507' => 'العدادات'];
$L[] = '# التشخيص (أوامر التطوير بس: ' . count($dev) . ')';
$L[] = '';

$cab = ['diff' => 0, 'asbuilt' => 0, 'planned' => 0, 'rows' => []];
foreach ($dev as $r) {
    foreach ($r['lines'] as $l) {
        if (!str_starts_with($l['code'], '304') || in_array($l['status'], ['match', 'extra', 'not_fed'], true)) {
            continue;
        }
        $cab['diff']++;
        $hitA = $hitP = null;
        foreach ($r['materials'] as $m) {
            if (!str_starts_with((string)$m['code'], '811')) {
                continue;
            }
            if ($hitA === null && abs((float)($m['asbuilt'] ?? -1) - $l['exp_q']) < 0.01) {
                $hitA = (string)$m['code'];
            }
            if ($hitP === null && $l['got_q'] !== null && abs((float)($m['planned'] ?? -1) - $l['got_q']) < 0.01) {
                $hitP = (string)$m['code'];
            }
        }
        $cab['asbuilt'] += $hitA !== null ? 1 : 0;
        $cab['planned'] += $hitP !== null ? 1 : 0;
        $cab['rows'][] = sprintf('| %s | %s | %s | %s | %s | %s |', $r['wo'], $l['code'], $fmt($l['exp_q']), $l['got_q'] === null ? '—' : $fmt($l['got_q']),
            $hitA ?? '✗', $hitP ?? '✗');
    }
}
$L[] = '## الكابلات (304): الشهادة = الأزبلت؟';
$L[] = '';
$L[] = sprintf('من **%d** بند كابل مختلف: كمية الشهادة = **الكمية المنفذة (As-Built)** لمادة كابل في **%d**، وكمية المحرك = **المخطط** في **%d**.', $cab['diff'], $cab['asbuilt'], $cab['planned']);
$L[] = '';
$L[] = '| الأمر | البند | الشهادة | المحرك | مادة أزبلت = الشهادة | مادة مخطط = المحرك |';
$L[] = '|---|---|---:|---:|---|---|';
array_push($L, ...$cab['rows']);
$L[] = '';

$fam = [];
foreach ($dev as $r) {
    foreach ($r['lines'] as $l) {
        $k = substr($l['code'], 0, 3);
        $fam[$k] ??= ['exp' => 0.0, 'got' => 0.0, 'err' => 0.0, 'lines' => 0, 'match' => 0, 'missing' => 0, 'extra' => 0, 'diff' => 0, 'not_fed' => 0, 'sugg' => 0];
        $fam[$k]['exp'] += $l['exp_v'];
        $fam[$k]['got'] += $l['got_v'];
        $fam[$k]['err'] += $l['status'] === 'not_fed' ? 0.0 : abs($l['got_v'] - $l['exp_v']);
        $bucket = match ($l['status']) { 'match' => 'match', 'missing' => 'missing', 'extra' => 'extra', 'not_fed' => 'not_fed', default => 'diff' };
        $fam[$k][$bucket]++;
        $fam[$k]['lines'] += $l['status'] === 'extra' ? 0 : 1;
        $fam[$k]['sugg'] += ($l['status'] === 'missing' && $l['sugg']) ? 1 : 0;
    }
}
uasort($fam, static fn($a, $b) => $b['err'] <=> $a['err']);
$L[] = '## حسب عائلة البند';
$L[] = '';
$L[] = '| العائلة | بنود الشهادة | مطابق | فرق كمية/سعر | ناقص | منه المحرك سأل عنه | زيادة | مش متدخل | المتوقع | المحرك | الخطأ المطلق |';
$L[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|';
foreach ($fam as $k => $s) {
    $L[] = sprintf('| %s %s | %d | %d | %d | %d | %d | %d | %d | %s | %s | %s |', $k, $FAM[$k] ?? '', $s['lines'], $s['match'], $s['diff'], $s['missing'],
        $s['sugg'], $s['extra'], $s['not_fed'], $fmt($s['exp']), $fmt($s['got']), $fmt($s['err']));
}
$L[] = '';

$codeStats = [];
foreach ($dev as $r) {
    foreach ($r['lines'] as $l) {
        if (in_array($l['status'], ['match', 'not_fed'], true)) {
            continue;
        }
        $k = $l['code'] . '|' . $l['status'];
        $codeStats[$k] ??= ['code' => $l['code'], 'status' => $l['status'], 'n' => 0, 'value' => 0.0, 'sugg' => 0, 'orders' => []];
        $codeStats[$k]['n']++;
        $codeStats[$k]['value'] += abs($l['got_v'] - $l['exp_v']);
        $codeStats[$k]['sugg'] += $l['sugg'] ? 1 : 0;
        $codeStats[$k]['orders'][] = $r['wo'];
    }
}
usort($codeStats, static fn($a, $b) => $b['value'] <=> $a['value']);
$L[] = '## أكبر الفروق بالقيمة (البند · النوع)';
$L[] = '';
$L[] = '| البند | الفرق | عدد الأوامر | قيمة الفرق | المحرك سأل عنه | أوامر |';
$L[] = '|---|---|---:|---:|---:|---|';
foreach (array_slice($codeStats, 0, 30) as $s) {
    $L[] = sprintf('| %s | %s | %d | %s | %d | %s |', $s['code'], $s['status'], $s['n'], $fmt($s['value']), $s['sugg'], implode('، ', array_slice($s['orders'], 0, 6)));
}
$L[] = '';

$L[] = '## كل أمر';
$L[] = '';
$L[] = '| الأمر | النوع | القسم | بنود الشهادة | مطابق | ناقص | زيادة | مش متدخل | المتوقع | المحرك | الفرق | ملاحظة |';
$L[] = '|---|---|---|---:|---:|---:|---:|---:|---:|---:|---:|---|';
foreach ($results as $r) {
    if ($r['error'] !== null) {
        $L[] = sprintf('| %s | %s | %s | — | — | — | — | — | — | — | — | ✗ %s |', $r['wo'], $r['type'], $r['partition'], str_replace('|', '/', $r['error']));
        continue;
    }
    if ($r['partition'] === 'held_out') { // totals only
        $L[] = sprintf('| %s | %s | held_out | — | — | — | — | — | %s | %s | %s | تفاصيل البنود محجوزة |', $r['wo'], $r['type'],
            $fmt($r['exp_total']), $fmt((float)$r['engine_total']), $fmt((float)$r['engine_total'] - $r['exp_total']));
        continue;
    }
    $c = $byStatus($r['lines']);
    $L[] = sprintf('| %s | %s | development | %d | %d | %d | %d | %d | %s | %s | %s | %s |', $r['wo'], $r['type'],
        count($r['lines']) - $c['extra'], $c['match'], $c['missing'], $c['extra'], $c['not_fed'], $fmt($r['exp_total']), $fmt((float)$r['engine_total']),
        $fmt((float)$r['engine_total'] - $r['exp_total']),
        ($r['created'] ? 'رأس اتعمل مؤقتاً · ' : '') . (abs($r['stmt_total'] - $r['exp_total'] - array_sum(array_map(static fn($l) => $l['status'] === 'not_fed' ? $l['exp_v'] : 0.0, $r['lines']))) > 1 ? 'إجمالي البيان ' . $fmt($r['stmt_total']) . ' · ' : '')
        . 'ناقص المصادر: ' . (implode('، ', (array)($r['summary']['missing_sources'] ?? [])) ?: '—')
        . ($r['list'] === null ? '' : ' · قائمة المواد: ' . (!$r['list']['fed'] ? 'مش متدخلة (' . $r['list']['why'] . ')'
            : ($r['list']['found'] ? 'اتقرت (' . $r['list']['rows'] . ' مادة)' : 'ما اتقراتش' . ($r['list']['why'] !== '' ? ' (' . $r['list']['why'] . ')' : ''))
              . ($r['list']['unreadable'] !== [] ? '، صفحات مش مقروءة: ' . implode('، ', $r['list']['unreadable']) : ''))));
}
$L[] = '';
$L[] = '## الشكوك المكتوبة في ملفات golden (أوامر التطوير، من HORUS، للعلم)';
$L[] = '';
foreach ($dev as $r) {
    foreach ($r['doubts'] as $d) {
        $L[] = '- **' . $r['wo'] . ':** ' . str_replace("\n", ' ', (string)$d);
    }
}
$L[] = '';

if ($compare === null || $outGiven) {
    @mkdir(dirname($out), 0777, true);
    file_put_contents($out, implode("\n", $L) . "\n");
    $fh = fopen($csvOut, 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    foreach ($csv as $row) {
        fputcsv($fh, $row);
    }
    fclose($fh);
    fwrite(STDOUT, "\nreport: {$out}\ncsv:    {$csvOut}\n");
}
fwrite(STDOUT, 'checksum (' . count($TABLES) . ' tables) ' . ($clean ? 'UNCHANGED' : 'CHANGED: ' . implode(', ', $changed)) . "\n");
if ($baseline !== null) {
    $cmp = goldenCompare($baseline, $results, $only !== null, $goldenWos);
    fwrite(STDOUT, implode("\n", goldenCompareLines($cmp, $compare)) . "\n");
    if (!$clean) {
        exit(3);
    }
    // review MEDIUM-1 / MEDIUM-2: 5 = a match lost or a held-out order skipped (wins); 9 = not measured (dev order skipped / JSON missing)
    $g2Exit = goldenCompareExit($cmp);
    if ($cmp['regressions'] !== []) {
        fwrite(STDOUT, 'G-2 FAILED: ' . count($cmp['regressions']) . " matched line(s) no longer match\n");
    }
    if ($g2Exit === 5 && $cmp['regressions'] === []) {
        fwrite(STDOUT, "G-2 FAILED: a held-out order was not measured (the blind measurement is lost)\n");
    }
    if ($g2Exit === 9) {
        fwrite(STDOUT, 'SKIP G-2: not measured - dev orders skipped ' . count($cmp['skipped']) . ', golden JSON missing ' . count($cmp['missing_golden']) . " (see the G2 SKIP lines above)\n");
    }
    if ($g2Exit === 0) {
        fwrite(STDOUT, "G-2 OK: every baseline match still matches\n");
    }
    exit($g2Exit);
}
exit($clean ? 0 : 3);
