<?php
declare(strict_types=1);

/**
 * MI PRO Migration 064 — the 2021 price of two catalog rows whose 2026 unit is not the 2021 unit (decisions ق3 / ق4,
 * docs/team_prices_2021_decision_2026-12-09.md §1 / §4.5). Runs AFTER 063 (refused without data.migration_063). No money.
 *
 *   ق4 row 141 (204010201, unit M in 2026): price_2021 334.00 / consultant_price_2021 40.0800 are the price of ONE cable
 *      (2021 unit EA), not of a metre → both back to NULL; the old values are kept in the audit event
 *      data.catalog_price_2021_corrected (before_json). A 2021 item of its own is added: «21/204010201» EA 334.00 / 40.08 —
 *      2021_عقد الكهرباء.xlsx Sheet1 row 118 (A = 21/204010201, D = EA, K = 334.00), «2026_حساب كميات عقد 2026
 *      النهائي.xlsx» PriceList212 row 118 (E = EA, F = 334) and Cnslt21 row 145 (F = 40.08); «المقارنة» row 164: 2026 = M, 100.
 *   ق3 row 610 (310000032 ← 2021 311000030, unit M): price_2021 stays NULL (the unit guard of apply2021PriceList refuses
 *      it); a 2021 item of its own is added: «21/311000030» EA 650.00 / 78.00 — Sheet1 row 593 (D = EA, K = 650.00),
 *      PriceList212 row 593 (E = EA, F = 650); not in Cnslt21 → 12 % × 650 = 78.00 (the 2021 rule,
 *      CatalogRepository::CONSULTANT_RATE_2021); «المقارنة» row 724: 2026 = M, 20.
 *
 * Every value is read back from the official files (SHA-256 below) and must be the one above, else nothing is written.
 * Guards: row 141 / 610 exactly as expected; no «21/…» row of those codes yet (the same row = already); no open line on
 * rows 141 / 610 or with codes 204010201 / 311000030 on a 2021 order (the decision found 0 — a line would lose its price);
 * every order total unchanged (measured before / after), else everything is rolled back. A 2021 order now resolves
 * 204010201 / 311000030 to the new EA rows (CatalogRepository::findByCodeForYear prefers the row that has a 2021 price).
 *
 * Applied once (audit data.migration_064; a re-run changes nothing: state=already). --dry-run applies, measures and rolls
 * back. Writes docs/reports/migration064_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/064_catalog_2021_unit_rows.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\CatalogRepository;
use MiPro\Database;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M064_REASON = 'سعر 2021 للكابل الواحد (EA) مش للمتر (M): صف 2026 من غير سعر 2021، وبند 2021 بوحدته في صف «21/…» (القرارين ق3 / ق4)';
const M064_CONTRACT = 'D:\\Deskt\\HORUS_LARAVEL_DATA\\contract-sources\\2021_عقد الكهرباء.xlsx';
const M064_CONTRACT_SHA256 = '7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8';
const M064_BOOK26 = 'D:\\Deskt\\HORUS_LARAVEL_DATA\\contract-sources\\2026_حساب كميات عقد 2026 النهائي.xlsx';
const M064_BOOK26_SHA256 = 'ea083baae6dd279860fed8b9a952d65647f1b7b6a0d884aa9789eaf05db02d73';
/** ق4: the 2026 row whose 2021 price goes back to NULL — id => [item_code, code_2021, unit, old price_2021, old consultant_price_2021] */
const M064_CLEAR = [141 => ['204010201', '204010201', 'M', 334.00, 40.08]];
/** ق3: the 2026 row that keeps NULL (checked, not changed) */
const M064_KEEP_NULL = [610 => ['310000032', '311000030', 'M']];
/**
 * the 2021-only rows: item_code => [code_2021, unit, price_2021, consultant_price_2021, Sheet1 row, PriceList212 row,
 * Cnslt21 row (null = not listed → 12 %), «المقارنة» row]
 */
const M064_ADD = [
    '21/204010201' => ['204010201', 'EA', 334.00, 40.08, 118, 118, 145, 164],
    '21/311000030' => ['311000030', 'EA', 650.00, 78.00, 593, 593, null, 724],
];

foreach (['contract_items', 'work_orders', 'wo_boq_items', 'audit_events', 'users'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply the base schema first.\n");
        exit(1);
    }
}

$totalsAll = static function () use ($pdo): array {
    $out = [];
    foreach ($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $out[(int)$o['id']] = [round((float)$o['contractor_total'], 2), round((float)$o['consultant_total'], 2)];
    }
    return $out;
};
$num = static fn(string $v): ?float => is_numeric($t = str_replace([',', '⃁', ' ', "\u{00A0}"], '', trim($v))) ? (float)$t : null;
/** the rows of one sheet of an .xlsx by their real row number (the reader of migration 038) */
$readSheetRows = static function (string $file, string $sheet, ?array $rows): array {
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        throw new RuntimeException("cannot open {$file} — nothing written.");
    }
    $shared = [];
    $ss = $zip->getFromName('xl/sharedStrings.xml');
    if ($ss !== false) {
        $x = new XMLReader();
        $x->XML($ss);
        while ($x->read() && !($x->nodeType === XMLReader::ELEMENT && $x->localName === 'si')) {
        }
        while ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'si') { // every <si>, in order (the index is the string id)
            $shared[] = html_entity_decode(strip_tags((string)preg_replace('/<rPh\b.*?<\/rPh>/s', '', $x->readOuterXml())), ENT_QUOTES | ENT_XML1, 'UTF-8');
            if (!$x->next('si')) {
                break;
            }
        }
    }
    $wb = simplexml_load_string((string)$zip->getFromName('xl/workbook.xml'));
    $rels = simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'));
    $target = null;
    foreach ($wb->sheets->sheet as $sh) {
        if ((string)$sh['name'] === $sheet) {
            $rid = (string)$sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($rels->Relationship as $rel) {
                if ((string)$rel['Id'] === $rid) {
                    $target = 'xl/' . preg_replace('#^/?xl/#', '', ltrim((string)$rel['Target'], '/'));
                }
            }
        }
    }
    if ($target === null) {
        throw new RuntimeException("sheet «{$sheet}» not found in {$file} — nothing written.");
    }
    $xml = (string)$zip->getFromName($target);
    $zip->close();
    $want = $rows === null ? null : array_flip($rows);
    $out = [];
    $x = new XMLReader();
    $x->XML($xml);
    while ($x->read() && !($x->nodeType === XMLReader::ELEMENT && $x->localName === 'row')) {
    }
    while ($x->nodeType === XMLReader::ELEMENT && $x->localName === 'row') { // every <row> of sheetData, by its real number r
        $rn = (int)$x->getAttribute('r');
        if ($want === null || isset($want[$rn])) {
            $row = simplexml_load_string($x->readOuterXml());
            $cells = [];
            foreach ($row->c as $c) {
                $col = (string)preg_replace('/\d+/', '', (string)$c['r']);
                $v = isset($c->v) ? (string)$c->v : (isset($c->is) ? strip_tags($c->is->asXML()) : '');
                $cells[$col] = (string)$c['t'] === 's' ? ($shared[(int)$v] ?? '') : $v;
            }
            $out[$rn] = $cells;
        }
        if (!$x->next('row')) {
            break;
        }
    }
    return $out;
};

$r = ['state' => '', 'cleared' => [], 'added' => [], 'kept' => [], 'sources' => []];
$audit = new AuditLogger($pdo);
$pdo->beginTransaction();
try {
    if ((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_063'")->fetchColumn() === 0) {
        throw new RuntimeException('migration 063 is not applied — run 063 first. Nothing written.');
    }
    $r['state'] = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_064'")->fetchColumn() > 0 ? 'already' : 'before';

    if ($r['state'] === 'before') {
        // ---- the official values, read back
        foreach ([[M064_CONTRACT, M064_CONTRACT_SHA256], [M064_BOOK26, M064_BOOK26_SHA256]] as [$file, $sum]) {
            if (!is_file($file) || hash_file('sha256', $file) !== $sum) {
                throw new RuntimeException('source missing or its SHA-256 differs (' . $file . ') — nothing written.');
            }
        }
        $sheet1 = $readSheetRows(M064_CONTRACT, 'Sheet1', array_column(M064_ADD, 4));
        $pl212 = $readSheetRows(M064_BOOK26, 'PriceList212', array_column(M064_ADD, 5));
        $cnslt = $readSheetRows(M064_BOOK26, 'Cnslt21', null);
        $cmp = $readSheetRows(M064_BOOK26, 'المقارنة', array_column(M064_ADD, 7));
        $why = [];
        $src = [];
        foreach (M064_ADD as $ic => [$c21, $unit, $p, $s, $rS1, $rPl, $rCn, $rCmp]) {
            $a = $sheet1[$rS1] ?? [];
            if (trim((string)($a['A'] ?? '')) !== $ic || trim((string)($a['D'] ?? '')) !== $unit || $num((string)($a['K'] ?? '')) !== $p) {
                $why[] = "2021_عقد الكهرباء.xlsx Sheet1 صف {$rS1} مش {$ic} / {$unit} / {$p} (" . json_encode(array_intersect_key($a, array_flip(['A', 'D', 'K'])), JSON_UNESCAPED_UNICODE) . ')';
            }
            $b = $pl212[$rPl] ?? [];
            if (trim((string)($b['A'] ?? '')) !== $c21 || trim((string)($b['E'] ?? '')) !== $unit || $num((string)($b['F'] ?? '')) !== $p) {
                $why[] = "PriceList212 صف {$rPl} مش {$c21} / {$unit} / {$p}";
            }
            $cnRows = array_keys(array_filter($cnslt, static fn(array $x): bool => trim((string)($x['A'] ?? '')) === $c21));
            if ($rCn === null) {
                if ($cnRows !== [] || abs(round(CatalogRepository::CONSULTANT_RATE_2021 * $p, 2) - $s) >= 0.005) {
                    $why[] = "{$c21}: متوقع مش في Cnslt21 (صفوف: " . implode(',', $cnRows) . ') واستشاري 12% = ' . $s;
                }
                $consSrc = 'مش في Cnslt21 ⇒ 12% × ' . number_format($p, 2) . ' = ' . number_format($s, 2) . ' (قاعدة 2021)';
            } else {
                $c = $cnslt[$rCn] ?? [];
                if ($cnRows !== [$rCn] || trim((string)($c['E'] ?? '')) !== $unit || $num((string)($c['F'] ?? '')) !== $s) {
                    $why[] = "Cnslt21 صف {$rCn} مش {$c21} / {$unit} / {$s}";
                }
                $consSrc = "Cnslt21 صف {$rCn}: F = " . number_format($s, 2);
            }
            $m = $cmp[$rCmp] ?? [];
            if (trim((string)($m['A'] ?? '')) !== $c21 || trim((string)($m['E'] ?? '')) !== 'M') {
                $why[] = "«المقارنة» صف {$rCmp} مش {$c21} بوحدة M في 2026";
            }
            $src[$ic] = "2021_عقد الكهرباء.xlsx Sheet1 صف {$rS1} (A = {$ic}، D = {$unit}، K = " . number_format($p, 2) . ") · PriceList212 صف {$rPl} (E = {$unit}، F = "
                . number_format($p, 2, '.', '') . ") · {$consSrc} · «المقارنة» صف {$rCmp}: 2026 = M، " . trim((string)($m['D'] ?? ''));
            $r['sources'][$ic] = ['desc' => trim((string)($a['E'] ?? '')), 'src' => $src[$ic]];
        }

        // ---- the catalog rows as expected
        $row = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id FOR UPDATE');
        foreach (M064_CLEAR as $id => [$ic, $c21, $unit, $p, $s]) {
            $row->execute([':id' => $id]);
            $c = $row->fetch(PDO::FETCH_ASSOC);
            if (!is_array($c) || (string)$c['item_code'] !== $ic || (string)$c['code_2021'] !== $c21 || (string)$c['unit'] !== $unit
                || $c['price_2021'] === null || abs((float)$c['price_2021'] - $p) >= 0.005 || $c['consultant_price_2021'] === null || abs((float)$c['consultant_price_2021'] - $s) >= 0.00005) {
                $why[] = "صف {$id} مش {$ic} ← {$c21} / {$unit} / {$p} / {$s} (" . json_encode(is_array($c) ? array_intersect_key($c, array_flip(['item_code', 'code_2021', 'unit', 'price_2021', 'consultant_price_2021'])) : null, JSON_UNESCAPED_UNICODE) . ')';
            }
        }
        foreach (M064_KEEP_NULL as $id => [$ic, $c21, $unit]) {
            $row->execute([':id' => $id]);
            $c = $row->fetch(PDO::FETCH_ASSOC);
            if (!is_array($c) || (string)$c['item_code'] !== $ic || (string)$c['code_2021'] !== $c21 || (string)$c['unit'] !== $unit || $c['price_2021'] !== null || $c['consultant_price_2021'] !== null) {
                $why[] = "صف {$id} مش {$ic} ← {$c21} / {$unit} من غير سعر 2021";
            } else {
                $r['kept'][] = "صف {$id} ({$ic} ← {$c21}، {$unit}): سعر 2021 فاضل NULL (وحدة 2021 EA ≠ {$unit})";
            }
        }
        $find = $pdo->prepare('SELECT * FROM contract_items WHERE item_code = :c');
        foreach (M064_ADD as $ic => $x) {
            $find->execute([':c' => $ic]);
            if (is_array($find->fetch(PDO::FETCH_ASSOC))) {
                $why[] = "الصف {$ic} موجود من قبل ومفيش data.migration_064";
            }
        }
        // ---- no 2021 order line would lose its price
        $ln = $pdo->prepare("SELECT b.work_order_id, b.id, b.item_code FROM wo_boq_items b INNER JOIN work_orders wo ON wo.id = b.work_order_id
            WHERE wo.deleted_at IS NULL AND (b.contract_item_id IN (" . implode(',', array_merge(array_keys(M064_CLEAR), array_keys(M064_KEEP_NULL))) . ")
            OR b.item_code IN ('204010201', '311000030', '21/204010201', '21/311000030'))");
        $ln->execute();
        $orderRow = $pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        foreach ($ln->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $orderRow->execute([':id' => (int)$l['work_order_id']]);
            if (CatalogRepository::priceYearInfo($orderRow->fetch(PDO::FETCH_ASSOC) ?: [])['year'] === 2021) {
                $why[] = "أمر 2021 {$l['work_order_id']} سطر #{$l['id']} ({$l['item_code']}) — القرار لقى 0 سطور";
            }
        }
        if ($why !== []) {
            throw new RuntimeException('nothing written: ' . implode(' | ', $why));
        }

        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        $totalsBefore = $totalsAll();
        $clr = $pdo->prepare('UPDATE contract_items SET price_2021 = NULL, consultant_price_2021 = NULL WHERE id = :id');
        foreach (M064_CLEAR as $id => [$ic, $c21, $unit, $p, $s]) {
            $clr->execute([':id' => $id]);
            $ref = "ق4: {$c21} في 2021 بالوحدة EA (" . $src['21/' . $c21] . ") ≠ وحدة الصف {$unit} — السعر اتنقل لصف «21/{$c21}»";
            $audit->log(null, 'data.catalog_price_2021_corrected', $ownerId, 'admin',
                ['catalog_id' => $id, 'item_code' => $ic, 'code_2021' => $c21, 'unit' => $unit, 'price_2021' => $p, 'consultant_price_2021' => $s],
                ['price_2021' => null, 'consultant_price_2021' => null, 'source' => $ref, 'migration' => '064'], M064_REASON);
            $r['cleared'][] = ['id' => $id, 'item_code' => $ic, 'unit' => $unit, 'old' => [$p, $s], 'source' => $ref];
        }
        $ins = $pdo->prepare("INSERT INTO contract_items (item_code, code_2021, description, unit, category, contractor_price, consultant_price, price_2021, consultant_price_2021, wo_types, is_active)
            VALUES (:ic, :c21, :d, :u, 'عقد 2021 فقط', 0, 0, :p, :s, '*', 1)");
        foreach (M064_ADD as $ic => [$c21, $unit, $p, $s]) {
            $desc = mb_substr($r['sources'][$ic]['desc'], 0, 500, 'UTF-8');
            if ($desc === '') {
                throw new RuntimeException("no description for {$ic} in Sheet1 — nothing written.");
            }
            $ins->execute([':ic' => $ic, ':c21' => $c21, ':d' => $desc, ':u' => $unit, ':p' => $p, ':s' => $s]);
            $newId = (int)$pdo->lastInsertId();
            $audit->log(null, 'data.catalog_2021_item_added', $ownerId, 'admin', null,
                ['catalog_id' => $newId, 'item_code' => $ic, 'code_2021' => $c21, 'unit' => $unit, 'price_2021' => $p, 'consultant_price_2021' => $s,
                 'source' => $src[$ic], 'migration' => '064'], M064_REASON);
            $r['added'][] = ['id' => $newId, 'item_code' => $ic, 'unit' => $unit, 'price' => $p, 'consultant' => $s, 'source' => $src[$ic]];
        }
        $moved = [];
        foreach ($totalsAll() as $id => $tt) {
            if (($totalsBefore[$id] ?? null) !== $tt) {
                $moved[] = $id . ': ' . json_encode($totalsBefore[$id] ?? null) . ' → ' . json_encode($tt);
            }
        }
        if ($moved !== []) {
            throw new RuntimeException('order totals moved — rolled back: ' . implode(' | ', $moved));
        }
        $audit->log(null, 'data.migration_064', $ownerId, 'admin', ['cleared' => array_map(static fn(array $c): array => ['id' => $c['id'], 'old' => $c['old']], $r['cleared'])],
            ['added' => array_map(static fn(array $a): array => ['id' => $a['id'], 'item_code' => $a['item_code']], $r['added']), 'kept_null' => array_keys(M064_KEEP_NULL), 'money' => 0], M064_REASON);
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 064 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

$changed = count($r['cleared']) + count($r['added']);
$n = static fn($v): string => $v === null ? 'NULL' : number_format((float)$v, 2);
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration064', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 064 — سعر 2021 بوحدته: صف 141 من غير سعر 2021، و«21/204010201» و«21/311000030» (القرارين ق3 / ق4)', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- حالة القاعدة قبل التشغيل: ' . ($r['state'] === 'before' ? 'قبل 064' : 'متطبق من قبل (ولا تغيير)'),
        '- فلوس: 0 (ولا سطر على أمر 2021 بالأكواد دي؛ إجماليات كل الأوامر اتقاست قبل وبعد).', '',
        '## صف رجع سعر 2021 بتاعه NULL (القديم في حدث التدقيق data.catalog_price_2021_corrected)', '',
        '| الصف | الكود | الوحدة | سعر 2021 قبل | استشاري 2021 قبل | بعد | المصدر |', '|---:|---|---|---:|---:|---|---|'];
    foreach ($r['cleared'] as $c) {
        $L[] = "| {$c['id']} | {$c['item_code']} | {$c['unit']} | {$n($c['old'][0])} | {$n($c['old'][1])} | NULL / NULL | {$c['source']} |";
    }
    $L[] = '';
    $L[] = '## صفوف 2021 اتضافت';
    $L[] = '';
    $L[] = '| الصف | الكود | الوحدة | سعر 2021 | استشاري 2021 | المصدر |';
    $L[] = '|---:|---|---|---:|---:|---|';
    foreach ($r['added'] as $a) {
        $L[] = "| {$a['id']} | {$a['item_code']} | {$a['unit']} | {$n($a['price'])} | {$n($a['consultant'])} | {$a['source']} |";
    }
    $L[] = '';
    $L[] = '- ' . ($r['kept'] === [] ? 'صف 610: ما اتفحصش (متطبق من قبل).' : implode('؛ ', $r['kept'])) . '.';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 064 on DB={$dbName}: changed={$changed} state={$r['state']} cleared=" . count($r['cleared']) . ' inserted=' . count($r['added']) . "\n";
echo 'report: ' . $reportFile . "\n";
