<?php
declare(strict_types=1);

/**
 * MI PRO Migration 043 — ROADMAP 3.0B (RN-011): material → contract item links from the FORMULAS of the owner's
 * certificate workbooks, with their cell-level source.
 *
 * Data: database/data/043_owner_formula_links.csv — written by scripts/extract_owner_formula_links.py (read only) from
 * every sibling of «شهادة المقايسة السهلي تلقائي.xlsx» that has a «بنود الحساب» sheet (7 تلقائي / v1 workbooks + «السهلي
 * القيادة النهائية.xlsm»). One evidence row per (material, price year, workbook, calc cell): the item chain
 * «بنود الحساب!A/B<r> → the calc cell it sums → that cell's formula → its input rows (size / voltage labels)», and the
 * material placed on those rows by its official group description (docs/reports/phase3_0B_mapping.md §2). Each evidence
 * row carries the workbook, its sha256 and both cells; a «direct» row is a formula of the «المواد» sheet that reads a calc
 * cell (compared only, never written).
 *
 * For each (material, price year) of the item chains (all its evidence rows must give ONE item):
 *   - its link row (same material, year, relation, item, not retired) exists → its source gets the formula provenance
 *     appended once (marker «صيغة المالك (043)»), status / item / multiplier untouched (the old source is archived in the
 *     audit event, never lost) — «provenance» / «already»;
 *   - no row of that material, year and relation → a new row, status active, ×1 («inserted»);
 *   - a non-retired row of that material, year and relation points to ANOTHER item → nothing written for it, listed as a
 *     conflict (an owner / contract decision, never overwritten by this migration).
 * The cable allowance in the owner's formulas (+2 / +3 m per kit, or none in 2021) differs between the workbooks: the
 * multiplier stays 1 (SAP net) — listed in the report, an owner decision (phase3_0B_mapping.md §8.1).
 * The report also compares the result with SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP and MAT_GROUP_TO_BOQ_MAP.
 *
 * Writes nothing else: no order, no BOQ line, no money (one audit event data.migration_043). Idempotent: a re-run
 * changes nothing (state=already). --dry-run applies, measures and rolls back.
 * Writes docs/reports/migration043_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/043_owner_formula_links.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\Database;
use MiPro\MaterialLinkRepository;
use MiPro\SmartSuggestionEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M043_FILE = 'database/data/043_owner_formula_links.csv';
const M043_MARK = 'صيغة المالك (043)';
const M043_PRIMARY = 'شهادة المقايسة السهلي تلقائي.xlsx';
const M043_LEAD = 'السهلي القيادة النهائية.xlsm';
const M043_QTY_BASIS = ['تمديد' => 'بالمتر', 'وصلة' => 'بالعدد', 'نهاية' => 'بالعدد'];

foreach (['material_item_links', 'audit_events', 'users', 'contract_items'] as $t) {
    if (!(bool)$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($t))->fetchColumn()) {
        fwrite(STDERR, "Table {$t} missing — apply migrations 022 / 023 first.\n");
        exit(1);
    }
}

// ---- the file
$want = ['material_code', 'material_desc', 'group_code', 'group_desc', 'price_year', 'relation', 'item_code', 'kind',
    'owner_file', 'owner_sha256', 'item_cell', 'item_formula', 'calc_cell', 'calc_formula', 'input_rows', 'calc_sheet_item', 'wo_type_gate'];
$csvPath = $rootDir . '/' . M043_FILE;
$fh = is_file($csvPath) ? fopen($csvPath, 'r') : false;
if ($fh === false) {
    fwrite(STDERR, "ERROR: {$csvPath} not found.\n");
    exit(2);
}
$header = fgetcsv($fh, null, ',', '"', '');
if ($header !== $want) {
    fwrite(STDERR, 'ERROR: unexpected header in ' . M043_FILE . ': ' . json_encode($header, JSON_UNESCAPED_UNICODE) . "\n");
    exit(2);
}
$chains = []; // "material|year" => list of evidence rows
$direct = [];
while (($cols = fgetcsv($fh, null, ',', '"', '')) !== false) {
    if ($cols === [null] || count($cols) !== count($want)) {
        continue;
    }
    $r = array_combine($want, array_map('trim', $cols));
    $okCodes = preg_match('/^[1-9]\d{6}$/', $r['material_code']) === 1 && in_array($r['price_year'], ['2021', '2026'], true)
        && preg_match('/^\d{64}$|^[0-9a-f]{64}$/', $r['owner_sha256']) === 1 && $r['item_cell'] !== '' && $r['calc_cell'] !== '';
    if ($r['kind'] === 'item_chain') {
        $okCodes = $okCodes && preg_match('/^30[45]\d{6}$/', $r['item_code']) === 1 && isset(M043_QTY_BASIS[$r['relation']]);
    } elseif ($r['kind'] !== 'direct') {
        $okCodes = false;
    }
    if (!$okCodes) {
        fwrite(STDERR, 'ERROR: bad row ' . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n");
        exit(2);
    }
    if ($r['kind'] === 'direct') {
        $direct[] = $r;
    } else {
        $chains[$r['material_code'] . '|' . $r['price_year']][] = $r;
    }
}
fclose($fh);
ksort($chains);

/** One link of the file: its item (all evidence must agree), relation and the compact cell-level source note. */
$plans = [];
$fileErrors = [];
foreach ($chains as $key => $ev) {
    [$mc, $yr] = explode('|', (string)$key);
    $items = array_values(array_unique(array_column($ev, 'item_code')));
    $rels = array_values(array_unique(array_column($ev, 'relation')));
    if (count($items) !== 1 || count($rels) !== 1) {
        $fileErrors[] = "{$mc} {$yr}: the workbooks disagree (" . implode(' / ', $items) . ')';
        continue;
    }
    // the note: the primary workbook of each family (تلقائي, القيادة) with its sha256 and both cells; the other copies counted
    $byFile = [];
    foreach ($ev as $e) {
        $byFile[$e['owner_file']][] = $e;
    }
    $parts = [];
    $copies = 0;
    foreach ([M043_PRIMARY, M043_LEAD] as $pf) {
        if (!isset($byFile[$pf])) {
            continue;
        }
        $es = $byFile[$pf];
        $calcCells = implode(' / ', array_values(array_unique(array_column($es, 'calc_cell'))));
        $parts[] = "«{$pf}» sha256 " . substr($es[0]['owner_sha256'], 0, 12) . ' ' . $es[0]['item_cell'] . ' → ' . $calcCells
            . ' [' . $es[0]['input_rows'] . ']' . ($es[0]['wo_type_gate'] !== '' ? ' (بوابة نوع الأمر)' : '');
    }
    foreach (array_keys($byFile) as $f) {
        if (!in_array($f, [M043_PRIMARY, M043_LEAD], true)) {
            $copies++;
        }
    }
    if ($parts === []) {
        $first = $ev[0];
        $parts[] = "«{$first['owner_file']}» sha256 " . substr($first['owner_sha256'], 0, 12) . " {$first['item_cell']} → {$first['calc_cell']} [{$first['input_rows']}]";
    }
    $note = M043_MARK . ': ' . implode(' · ', $parts) . ($copies > 0 ? " · نفس البند في {$copies} نسخ تانية" : '');
    $plans[] = ['material' => $mc, 'year' => (int)$yr, 'relation' => $rels[0], 'item' => $items[0], 'note' => $note,
        'desc' => $ev[0]['material_desc'], 'group' => $ev[0]['group_code'], 'files' => array_keys($byFile),
        'calc_formulas' => array_values(array_unique(array_map(static fn(array $e): string => $e['calc_cell'] . ' ' . $e['calc_formula'], $ev)))];
}
if ($fileErrors !== []) {
    fwrite(STDERR, 'ERROR: ' . implode(' | ', $fileErrors) . "\n");
    exit(2);
}

$t0 = microtime(true);
$res = ['rows' => [], 'inserted' => 0, 'provenance' => 0, 'already' => 0, 'conflict' => 0];
$pdo->beginTransaction();
try {
    $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
    if ($ownerId <= 0) {
        throw new RuntimeException('no admin (owner) account.');
    }
    $catSel = $pdo->prepare('SELECT description, unit FROM contract_items WHERE (item_code = :c OR code_2021 = :c2) AND is_active = 1 ORDER BY id LIMIT 1');
    $sel = $pdo->prepare("SELECT * FROM material_item_links WHERE material_code = :mc AND price_year = :yr AND relation = :rel
        AND relation <> :exec AND status <> 'retired' ORDER BY id FOR UPDATE");
    $why = [];
    foreach ($plans as &$p) {
        $catSel->execute([':c' => $p['item'], ':c2' => $p['item']]);
        $cat = $catSel->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cat)) {
            $why[] = "{$p['material']} {$p['year']}: item {$p['item']} is not an active catalog item";
            continue;
        }
        $p['item_desc'] = (string)$cat['description'];
        $p['unit'] = (string)$cat['unit'];
        $sel->execute([':mc' => $p['material'], ':yr' => $p['year'], ':rel' => $p['relation'], ':exec' => MaterialLinkRepository::RELATION_EXEC]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        $same = null;
        $other = [];
        foreach ($rows as $ex) {
            if ((string)$ex['item_code'] === $p['item']) {
                $same ??= $ex;
            } elseif (trim((string)$ex['item_code']) !== '') {
                $other[] = $ex;
            }
        }
        if ($same !== null) {
            $src = trim((string)$same['source']);
            if (str_contains($src, M043_MARK)) {
                $p['action'] = 'already';
            } else {
                $newSrc = ($src !== '' ? $src . ' · ' : '') . $p['note'];
                if (mb_strlen($newSrc, 'UTF-8') > 500) {
                    $why[] = "{$p['material']} {$p['year']}: link #{$same['id']} source would be " . mb_strlen($newSrc, 'UTF-8') . ' chars (> 500)';
                    continue;
                }
                $p['action'] = 'provenance';
                $p['new_source'] = $newSrc;
            }
            $p['id'] = (int)$same['id'];
            $p['status'] = (string)$same['status'];
            $p['old_source'] = $src;
        } elseif ($other !== []) {
            $p['action'] = 'conflict';
            $p['id'] = (int)$other[0]['id'];
            $p['status'] = (string)$other[0]['status'];
            $p['table_item'] = (string)$other[0]['item_code'];
        } else {
            $p['action'] = 'insert';
            $p['status'] = 'active';
        }
    }
    unset($p);
    if ($why !== []) {
        throw new RuntimeException('nothing written: ' . implode(' | ', $why));
    }

    $upd = $pdo->prepare('UPDATE material_item_links SET source = :src WHERE id = :id AND source = :was');
    $ins = $pdo->prepare(<<<'SQL'
INSERT INTO material_item_links
    (material_code, material_desc, price_year, relation, item_code, item_desc, unit, price, qty_basis, qty_multiplier, exclude_wo_types, status, orders_using, source)
VALUES
    (:mc, :mdesc, :yr, :rel, :ic, :idesc, :unit, NULL, :qb, 1, '', 'active', 0, :src)
SQL);
    foreach ($plans as &$p) {
        if ($p['action'] === 'provenance') {
            $upd->execute([':src' => $p['new_source'], ':id' => $p['id'], ':was' => $p['old_source']]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException("link #{$p['id']} moved while it was updated — nothing written.");
            }
        } elseif ($p['action'] === 'insert') {
            $ins->execute([':mc' => $p['material'], ':mdesc' => mb_substr((string)$p['desc'], 0, 255, 'UTF-8'), ':yr' => $p['year'],
                ':rel' => $p['relation'], ':ic' => $p['item'], ':idesc' => mb_substr($p['item_desc'], 0, 255, 'UTF-8'),
                ':unit' => mb_substr($p['unit'], 0, 32, 'UTF-8'), ':qb' => M043_QTY_BASIS[$p['relation']], ':src' => $p['note']]);
            $p['id'] = (int)$pdo->lastInsertId();
        }
        $res[$p['action'] === 'insert' ? 'inserted' : $p['action']]++;
    }
    unset($p);

    $changedRows = array_values(array_filter($plans, static fn(array $p): bool => in_array($p['action'], ['insert', 'provenance'], true)));
    if ($changedRows !== []) {
        (new AuditLogger($pdo))->log(null, 'data.migration_043', $ownerId, 'admin',
            ['links' => array_map(static fn(array $p): array => ['id' => $p['id'], 'source' => $p['old_source'] ?? null], $changedRows)],
            ['links' => array_map(static fn(array $p): array => ['id' => $p['id'], 'action' => $p['action'], 'material' => $p['material'],
                'year' => $p['year'], 'item' => $p['item'], 'source' => $p['new_source'] ?? $p['note']], $changedRows)],
            'migration 043: material → item links from the owner certificate formulas (ROADMAP 3.0B) — ' . M043_FILE);
    }

    if ($dryRun) {
        $pdo->rollBack();
    } else {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 043 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$seconds = round(microtime(true) - $t0, 1);
$changed = $res['inserted'] + $res['provenance'];
$state = $changed > 0 ? 'before' : 'already';

// ---- comparisons (read only)
$owner = []; // material => year => item
foreach ($plans as $p) {
    $owner[$p['material']][$p['year']] = $p['item'];
}
$mapCmp = [];
$mapCount = ['match' => 0, 'mi_pro_only' => 0, 'conflict' => 0];
foreach (SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP as $mc => $entry) {
    $mc = ltrim((string)$mc, '0');
    $o = $owner[$mc] ?? [];
    $verdict = $o === [] ? 'mi_pro_only' : (count(array_unique($o)) === 1 && reset($o) === $entry['boq_code'] ? 'match' : 'conflict');
    $mapCount[$verdict]++;
    $mapCmp[] = [$mc, (string)$entry['boq_code'], $o === [] ? '—' : implode(' / ', array_map(static fn($y, $i) => "{$y}: {$i}", array_keys($o), $o)), $verdict];
}
$groupCmp = [];
foreach ($owner as $mc => $o) {
    if (isset(SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP[(string)$mc])) {
        continue;
    }
    $grp = '';
    foreach ($plans as $p) {
        if ($p['material'] === (string)$mc) {
            $grp = substr((string)$p['group'], 0, 7);
            break;
        }
    }
    $g = SmartSuggestionEngine::MAT_GROUP_TO_BOQ_MAP[$grp]['boq_code'] ?? '';
    $oi = (string)reset($o);
    $groupCmp[] = [(string)$mc, $grp, $g === '' ? '—' : $g, $oi, $g === '' ? 'no_fallback' : ($g === $oi ? 'match' : 'conflict')];
}
$directCmp = [];
foreach ($direct as $d) {
    $chainItem = $owner[$d['material_code']][(int)$d['price_year']] ?? '';
    $directCmp[] = [$d['material_code'], $d['price_year'], $d['owner_file'], $d['item_cell'] . ' ' . $d['item_formula'], $d['item_code'], $chainItem,
        $chainItem === $d['item_code'] ? 'match' : 'conflict'];
}
$bySource = [];
foreach ($plans as $p) {
    foreach ($p['files'] as $f) {
        $bySource[$f][$p['year']] = ($bySource[$f][$p['year']] ?? 0) + 1;
    }
}
$notActive = array_values(array_filter($plans, static fn(array $p): bool => $p['action'] !== 'conflict' && ($p['status'] ?? 'active') !== 'active'));
$conflicts = array_values(array_filter($plans, static fn(array $p): bool => $p['action'] === 'conflict'));

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration043', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $e = static fn(string $s): string => str_replace('|', '\|', $s);
    $actionLabel = ['insert' => 'اتضاف (active ×1)', 'provenance' => 'اتضاف المصدر بالخلية', 'already' => 'متطبق من قبل', 'conflict' => '⚠ تعارض — ما اتكتبش'];
    $L = [];
    $L[] = '# Migration 043 — ربط المادة بالبند من صيغ ملفات شهادة المالك (ROADMAP 3.0B / RN-011)';
    $L[] = '';
    $L[] = '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i') . " — {$seconds} ث.";
    $L[] = '- الملف: `' . M043_FILE . '` (من `scripts/extract_owner_formula_links.py`، قراءة بس) — اتكتب: `material_item_links` بس (+ حدث تدقيق `data.migration_043` فيه المصدر القديم). ولا أمر، ولا بند مقايسة، ولا فلوس.';
    $L[] = "- النتيجة: روابط " . count($plans) . " (مادة × سنة) — اتضاف {$res['inserted']} · اتضاف المصدر {$res['provenance']} · متطبق {$res['already']} · تعارض {$res['conflict']}.";
    $L[] = '';
    $L[] = '## 1. الروابط حسب الملف المصدر';
    $L[] = '| الملف | 2026 | 2021 |';
    $L[] = '|---|---|---|';
    foreach ($bySource as $f => $c) {
        $L[] = '| ' . $e((string)$f) . ' | ' . ($c[2026] ?? 0) . ' | ' . ($c[2021] ?? 0) . ' |';
    }
    $L[] = '';
    $L[] = '## 2. المقارنة مع `MATERIAL_TO_BOQ_MAP` (' . count($mapCmp) . ") — تطابق {$mapCount['match']} · MI PRO بس {$mapCount['mi_pro_only']} · تعارض {$mapCount['conflict']}";
    $L[] = '| المادة | MI PRO | صيغة المالك | الحكم |';
    $L[] = '|---|---|---|---|';
    foreach ($mapCmp as $m) {
        $L[] = "| {$m[0]} | {$m[1]} | {$m[2]} | {$m[3]} |";
    }
    $L[] = '';
    $L[] = '## 3. المواد اللي عند المالك ومش في الخريطة: احتياطي المجموعة `MAT_GROUP_TO_BOQ_MAP`';
    $L[] = '| المادة | المجموعة | احتياطي MI PRO | صيغة المالك | الحكم |';
    $L[] = '|---|---|---|---|---|';
    foreach ($groupCmp as $g) {
        $L[] = "| {$g[0]} | {$g[1]} | {$g[2]} | {$g[3]} | {$g[4]} |";
    }
    $L[] = '';
    $L[] = '## 4. الصيغ المباشرة في ورقة «المواد» (مقارنة بس)';
    $L[] = '| المادة | السنة | الملف | الخلية | بندها | بند سلسلة البنود | الحكم |';
    $L[] = '|---|---|---|---|---|---|---|';
    foreach ($directCmp as $d) {
        $L[] = "| {$d[0]} | {$d[1]} | " . $e($d[2]) . ' | ' . $e($d[3]) . " | {$d[4]} | {$d[5]} | {$d[6]} |";
    }
    $L[] = '';
    $L[] = '## 5. روابط الصيغة اللي حالتها في الجدول مش active (ما اتغيرتش — قرار مالك/عقد)';
    if ($notActive === []) {
        $L[] = '- مفيش.';
    }
    foreach ($notActive as $p) {
        $L[] = "- {$p['material']} {$p['year']} → {$p['item']}: صف #{$p['id']} «{$p['status']}».";
    }
    foreach ($conflicts as $p) {
        $L[] = "- ⚠ تعارض: {$p['material']} {$p['year']}: الصيغة {$p['item']}، والجدول #{$p['id']} «{$p['status']}» → {$p['table_item']}.";
    }
    $L[] = '';
    $L[] = '## 6. الروابط';
    $L[] = '| المادة | السنة | الصلة | البند | الإجراء | الصف | صيغ الحساب (السماحية = قرار مالك، المعامل ×1) | المصدر |';
    $L[] = '|---|---|---|---|---|---|---|---|';
    foreach ($plans as $p) {
        $L[] = "| {$p['material']} | {$p['year']} | {$p['relation']} | {$p['item']} | " . ($actionLabel[$p['action']] ?? $p['action']) . ' | #' . ($p['id'] ?? '—')
            . ' | ' . $e(implode(' ؛ ', $p['calc_formulas'])) . ' | ' . $e($p['note']) . ' |';
    }
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 043 on DB={$dbName}: changed={$changed} state={$state} links=" . count($plans)
    . " inserted={$res['inserted']} provenance={$res['provenance']} already={$res['already']} conflict={$res['conflict']}"
    . " map_match={$mapCount['match']} map_mi_pro_only={$mapCount['mi_pro_only']} map_conflict={$mapCount['conflict']} ({$seconds}s)\n";
echo 'report: ' . $reportFile . "\n";
