<?php
declare(strict_types=1);

/**
 * MI PRO Migration 061 — the 2021 work items SEC cancelled from the 2026 contract (team prices, task 1, 2026-12-09).
 * Runs AFTER 038 (refused without data.migration_038).
 *
 * Sources (decision file docs/team_prices_2021_decision_2026-12-09.md §3.5): the PRIMARY source is the sheet «المقارنة» of
 * «2026_حساب كميات عقد 2026 النهائي.xlsx» (in contract-sources SHA256SUMS.txt): column A = the 2021 code of every 2021 item
 * that has a 2026 counterpart — none of the 82 codes below may be in column A (else nothing written). The list of the 82
 * codes and their split is CONFIRMED by UDSMtrlMnl2026D.xlsx, sheet «بنود عمل ملغية من العقد» (SHA-256 below, the first of
 * M061_SOURCES found), rows 1-82: column A = the 2021 code, F = «ملغي» (row 1: «c»), G = #N/A (77 codes, no 2026
 * counterpart) or the same code (5 codes whose number lives on in 2026 for another work), and by HORUS
 * data/uds_cancelled_items.json (ADR-125, its SHA-256 below): cancelled = CatalogRepository::CANCELLED_2021_CODES, reused =
 * CatalogRepository::REUSED_2021_CODES — else nothing written. UDSMtrlMnl2026D is not in REFERENCE_MAP, so it is never the
 * only source: when no copy with its SHA-256 is reachable, the HORUS file (which records that SHA-256) + «المقارنة» decide
 * and the report says so. (Renumbered from the team branch's 040: main has 040_wo_network_nodes.php.)
 *
 *   schema: contract_items.cancelled_in_2026 TINYINT(1) NOT NULL DEFAULT 0 and cancelled_2026_ref VARCHAR(255) NULL
 *           (the mark and its source, per row).
 *   data:   the catalog rows that ARE one of those 2021 items (CatalogRepository::isCancelledIn2026 by 2021 identity: a
 *           «21/…» 2021-only row or a row whose own code is the 2021 code) → cancelled_in_2026 = 1 + the source row. They
 *           must be exactly M061_IDS (the 17 lab rows 1856-1872, the 2021-only rows 1873-1922) — anything else = nothing
 *           written. A 2026 row that only shares a reused number (84 = 201040003 ← 2021 201040004, …) is not touched.
 *           No price cell changes: a 2021 order prices these rows as before (price_2021); a 2026 order gets NULL
 *           (CatalogRepository::resolvePriceForOrder / resolveConsultantPriceForOrder).
 *   absent: the 2021 codes of the list with no catalog row (707000011… and the reused 707000001/2/7 — also absent from
 *           PriceList212, so no 2021 price exists to add) are reported, never invented.
 *
 * Orders: the lines of the marked rows on open 2026 orders go through the catalog-change repricer
 * (BoqRepository::repriceOrderForCatalogChanges, year 2026). Their catalog price on a 2026 order is NULL (already by the
 * code rule, so the repricer sees no catalog change), and a NULL price never overwrites a line price: the lines are KEPT
 * and listed in the report («kept») — the lab lines of order 172 stay as they are here (migration 063 archives them: decision ق1) and the engine's
 * V-58 warning names them. Approved / versioned / certified orders are never touched; every
 * order's totals must be unchanged outside the repriced set, else everything is rolled back.
 *
 * Applied once (audit data.migration_061; a re-run changes nothing). --dry-run adds the columns, applies, measures, rolls the
 * data back and drops the columns it added (no trace). Writes docs/reports/migration061_<db>_<dryrun|apply>.md.
 * Usage: php database/migrations/061_catalog_cancelled_2026.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M061_REASON = 'بنود عقد 2021 الملغية من عقد 2026 (قائمة SEC «بنود عمل ملغية من العقد»): ممنوع تتسعّر على أمر 2026، وأمر 2021 بيسعّرها زي ما هو';
/** the copies of UDSMtrlMnl2026D.xlsx (same SHA-256); the first one found is read */
const M061_SOURCES = [
    'G:\\ملفاتي\\Alsahly_SEC_Bot_BACKUP_20260826\\horus_status_fix\\references\\knowledge_2026_08_23\\UDSMtrlMnl2026D.xlsx',
    'G:\\My Drive\\Alsahly_SEC_Bot_BACKUP_20260826\\horus_status_fix\\references\\knowledge_2026_08_23\\UDSMtrlMnl2026D.xlsx',
    'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\مجمع ارشادات وشروحات نظام العقد الموحد\\02_الأعمال_والمواد_والأسعار\\UDSMtrlMnl2026D.xlsx',
];
const M061_BOOK26 = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\2026_حساب كميات عقد 2026 النهائي.xlsx';
const M061_BOOK26_SHA256 = 'ea083baae6dd279860fed8b9a952d65647f1b7b6a0d884aa9789eaf05db02d73';
const M061_SOURCE_SHA256 = 'd1f95a6f2db6e5fecfc0ccb15771f2c0dc141dd66b3d2d780988f30595fa9b20';
const M061_SHEET = 'بنود عمل ملغية من العقد';
const M061_JSON = 'D:\\Deskt\\mq-whsource\\data\\uds_cancelled_items.json';
const M061_JSON_SHA256 = 'a57c4cc11d2048826e96ba2f0f763094f94bb4063b5e140f8a872fc86474caa0';
/** the catalog rows that are a cancelled 2021 item (17 lab rows + 50 «21/…» rows) — exactly, else refused */
const M061_IDS = [1856, 1857, 1858, 1859, 1860, 1861, 1862, 1863, 1864, 1865, 1866, 1867, 1868, 1869, 1870, 1871, 1872,
    1873, 1874, 1875, 1876, 1877, 1878, 1879, 1880, 1881, 1882, 1883, 1884, 1885, 1886, 1887, 1888, 1889, 1890, 1891, 1892,
    1893, 1894, 1895, 1896, 1897, 1898, 1899, 1900, 1901, 1902, 1903, 1904, 1905, 1906, 1907, 1908, 1909, 1910, 1911, 1912,
    1913, 1914, 1915, 1916, 1917, 1918, 1919, 1920, 1921, 1922];

foreach (['contract_items', 'work_orders', 'wo_boq_items', 'audit_events', 'wo_versions', 'wo_financial_lifecycle', 'users'] as $t) {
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
/** @return array<int, array<string, string>> every row of a named sheet: row => [column letter => value] */
$readSheet = static function (string $file, string $sheet): array {
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        throw new RuntimeException("cannot open {$file} — nothing written.");
    }
    $shared = [];
    $ss = $zip->getFromName('xl/sharedStrings.xml');
    if ($ss !== false) {
        foreach (simplexml_load_string($ss)->si as $si) {
            $t = '';
            foreach ($si->xpath('.//*[local-name()="t"]') as $node) {
                $t .= (string)$node;
            }
            $shared[] = $t;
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
    $xml = simplexml_load_string((string)$zip->getFromName($target));
    $zip->close();
    $out = [];
    foreach ($xml->sheetData->row as $row) {
        $cells = [];
        foreach ($row->c as $c) {
            $col = (string)preg_replace('/\d+/', '', (string)$c['r']);
            $v = isset($c->v) ? (string)$c->v : '';
            $cells[$col] = trim((string)$c['t'] === 's' ? ($shared[(int)$v] ?? '') : $v);
        }
        $out[(int)$row['r']] = $cells;
    }
    return $out;
};

$r = ['state' => '', 'schema' => [], 'cells' => [], 'already' => [], 'absent' => [], 'orders' => [], 'locked' => [], 'skipped' => [], 'kept' => [], 'notes' => []];

// ---- schema (DDL: before the data transaction)
$added = [];
$colDefs = [
    'cancelled_in_2026' => "ALTER TABLE contract_items ADD COLUMN cancelled_in_2026 TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active",
    'cancelled_2026_ref' => "ALTER TABLE contract_items ADD COLUMN cancelled_2026_ref VARCHAR(255) NULL DEFAULT NULL AFTER cancelled_in_2026",
];
try {
    if ((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_038'")->fetchColumn() === 0) {
        throw new RuntimeException('migration 038 is not applied — run 038 first. Nothing written.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_061'")->fetchColumn() === 0) {
        foreach ($colDefs as $c => $ddl) {
            if (!is_array($pdo->query('SHOW COLUMNS FROM contract_items LIKE ' . $pdo->quote($c))->fetch(PDO::FETCH_ASSOC))) {
                $pdo->exec($ddl);
                $added[] = $c;
                $r['schema'][] = "contract_items.{$c} اتضاف";
            }
        }
    }
} catch (Throwable $e) {
    foreach (array_reverse($added) as $c) {
        $pdo->exec("ALTER TABLE contract_items DROP COLUMN {$c}");
    }
    fwrite(STDERR, 'MIGRATION 061 FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}

$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);
$pdo->beginTransaction();
try {
    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_061'")->fetchColumn();
    $r['state'] = $done > 0 ? 'already' : 'before';

    if ($r['state'] === 'before') {
        // ---- the sources: «المقارنة» (primary) + UDSMtrlMnl2026D and HORUS ADR-125 (confirmation)
        if (!is_file(M061_BOOK26) || hash_file('sha256', M061_BOOK26) !== M061_BOOK26_SHA256) {
            throw new RuntimeException('primary source missing or its SHA-256 differs (' . M061_BOOK26 . ') — nothing written.');
        }
        if (!is_file(M061_JSON) || hash_file('sha256', M061_JSON) !== M061_JSON_SHA256) {
            throw new RuntimeException('uds_cancelled_items.json missing or its SHA-256 differs — nothing written.');
        }
        $json = json_decode((string)file_get_contents(M061_JSON), true);
        if (!is_array($json) || ($json['source']['sha256'] ?? '') !== M061_SOURCE_SHA256) {
            throw new RuntimeException('uds_cancelled_items.json does not record the UDSMtrlMnl2026D SHA-256 — nothing written.');
        }
        $why = [];
        $sorted = static function (array $a): array {
            $a = array_map('strval', $a);
            sort($a);
            return $a;
        };
        $udsFile = null;
        foreach (M061_SOURCES as $cand) {
            if (is_file($cand) && hash_file('sha256', $cand) === M061_SOURCE_SHA256) {
                $udsFile = $cand;
                break;
            }
        }
        $list = []; // 2021 code => [row (UDS row or null), F, G]
        if ($udsFile !== null) {
            foreach ($readSheet($udsFile, M061_SHEET) as $rn => $x) {
                $code = (string)($x['A'] ?? '');
                if (preg_match('/^\d{9}$/', $code) !== 1) {
                    $why[] = "صف {$rn} في «" . M061_SHEET . "» مش كود بند (" . json_encode($x, JSON_UNESCAPED_UNICODE) . ')';
                    continue;
                }
                $list[$code] = ['row' => $rn, 'F' => (string)($x['F'] ?? ''), 'G' => (string)($x['G'] ?? '')];
            }
            $r['notes'][] = 'UDSMtrlMnl2026D.xlsx اتقرا (SHA-256 مطابق): ' . $udsFile;
        } else {
            foreach (array_keys($json['cancelled'] ?? []) as $code) {
                $list[(string)$code] = ['row' => null, 'F' => 'ملغي', 'G' => '#N/A'];
            }
            foreach (array_keys($json['reused'] ?? []) as $code) {
                $list[(string)$code] = ['row' => null, 'F' => 'ملغي', 'G' => (string)$code];
            }
            $r['notes'][] = 'UDSMtrlMnl2026D.xlsx مش متاح بالـ SHA-256 المسجل: القائمة من HORUS uds_cancelled_items.json (اللي مسجل نفس الـ SHA-256) + «المقارنة»';
        }
        $reusedOfficial = array_keys(array_filter($list, static fn(array $l, $c): bool => $l['G'] === (string)$c, ARRAY_FILTER_USE_BOTH));
        $cancelledOfficial = array_keys(array_filter($list, static fn(array $l): bool => $l['G'] === '#N/A'));
        if (count($list) !== 82 || count($reusedOfficial) + count($cancelledOfficial) !== 82
            || $sorted($cancelledOfficial) !== $sorted(CatalogRepository::CANCELLED_2021_CODES)
            || $sorted($reusedOfficial) !== $sorted(CatalogRepository::REUSED_2021_CODES)
            || $sorted(array_keys($json['cancelled'] ?? [])) !== $sorted(CatalogRepository::CANCELLED_2021_CODES)
            || $sorted(array_keys($json['reused'] ?? [])) !== $sorted(CatalogRepository::REUSED_2021_CODES)) {
            $why[] = 'القائمة الرسمية (' . count($list) . ' صف) أو uds_cancelled_items.json مش هي CANCELLED_2021_CODES (77) + REUSED_2021_CODES (5)';
        }
        foreach ($list as $code => $l) {
            if (!in_array($l['F'], ['ملغي', 'c'], true)) {
                $why[] = "«" . M061_SHEET . "» صف {$l['row']} ({$code}): العمود F = «{$l['F']}» مش «ملغي»";
            }
        }
        // primary: «المقارنة» column A (the 2021 code of every 2021 item kept in 2026) carries none of the 82 codes
        $cmpA = [];
        foreach ($readSheet(M061_BOOK26, 'المقارنة') as $rn => $x) {
            $a = trim((string)($x['A'] ?? ''));
            if ($a !== '') {
                $cmpA[$a] = $rn;
            }
        }
        if (count($cmpA) < 900) {
            $why[] = '«المقارنة» العمود A فيه ' . count($cmpA) . ' كود بس (متوقع أكتر من 900) — الورقة مش هي';
        }
        foreach (array_keys($list) as $code) {
            if (isset($cmpA[(string)$code])) {
                $why[] = "«المقارنة» صف {$cmpA[(string)$code]}: العمود A = {$code} (ليه مقابل في 2026) — مش ملغي";
            }
        }

        // ---- the catalog rows that ARE those 2021 items
        $codes = array_keys($list);
        $in = implode(',', array_fill(0, count($codes), '?'));
        $q = $pdo->prepare("SELECT * FROM contract_items WHERE code_2021 IN ({$in}) OR item_code IN ({$in}) OR item_code IN ({$in}) OR cancelled_in_2026 = 1 ORDER BY id FOR UPDATE");
        $q->execute(array_merge($codes, $codes, array_map(static fn(string $c): string => '21/' . $c, $codes)));
        $hits = [];
        $snap = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $id = (int)$c['id'];
            $identity = $c;
            unset($identity['cancelled_in_2026']);
            if (!CatalogRepository::isCancelledIn2026($identity)) {
                if ((int)$c['cancelled_in_2026'] === 1) {
                    $why[] = "صف {$id} ({$c['item_code']}) متعلّم ملغي ومش بند 2021 من القائمة";
                }
                continue; // e.g. 84 = 2026 201040003 ← 2021 201040004: a valid 2026 item
            }
            $hits[] = $id;
            $snap[$id] = $c;
        }
        if ($hits !== M061_IDS) {
            $why[] = 'صفوف الكتالوج الملغية مش المتوقعة: [' . implode(',', $hits) . ']';
        }
        $found = array_map(static fn(array $c): string => (string)$c['code_2021'], $snap);
        foreach ($list as $code => $l) {
            if (!in_array((string)$code, $found, true)) {
                $r['absent'][] = "{$code} («" . M061_SHEET . '»' . ($l['row'] !== null ? " صف {$l['row']}" : '') . ($l['G'] === '#N/A' ? '' : '، الرقم مستخدم في 2026 لبند تاني') . ')';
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
        $upd = $pdo->prepare('UPDATE contract_items SET cancelled_in_2026 = 1, cancelled_2026_ref = :ref WHERE id = :id AND cancelled_in_2026 = 0');
        $find = $pdo->prepare('SELECT * FROM contract_items WHERE id = :id');
        $set26 = [];
        foreach ($snap as $id => $c) {
            $l = $list[(string)$c['code_2021']];
            $ref = '«المقارنة» العمود A: ' . $c['code_2021'] . ' مش موجود (2026_حساب كميات عقد 2026 النهائي.xlsx) · تأكيد: '
                . ($l['row'] !== null ? 'UDSMtrlMnl2026D.xlsx «' . M061_SHEET . '» صف ' . $l['row'] . ': F = ' . $l['F'] . '، G = ' . $l['G']
                    : 'HORUS uds_cancelled_items.json (UDSMtrlMnl2026D «' . M061_SHEET . '»)');
            if ((int)$c['cancelled_in_2026'] === 1) {
                $r['already'][] = (string)$id;
                continue;
            }
            $upd->execute([':ref' => $ref, ':id' => $id]);
            $r['cells'][] = ['id' => $id, 'item_code' => (string)$c['item_code'], 'code_2021' => (string)$c['code_2021'], 'field' => 'cancelled_in_2026', 'old' => 0, 'new' => 1, 'source' => $ref,
                'price_2021' => $c['price_2021'], 'contractor_price' => $c['contractor_price']];
            $audit->log(null, 'data.catalog_cancelled_2026_set', $ownerId, 'admin', ['catalog_id' => $id, 'item_code' => (string)$c['item_code'], 'code_2021' => $c['code_2021'], 'cancelled_in_2026' => 0],
                ['cancelled_in_2026' => 1, 'cancelled_2026_ref' => $ref, 'source' => $ref, 'migration' => '061'], M061_REASON);
            $find->execute([':id' => $id]);
            $set26[] = ['catalog_id' => $id, 'item_code' => (string)$c['item_code'], 'before' => $c, 'after' => $find->fetch(PDO::FETCH_ASSOC)];
        }

        // ---- orders: open 2026 orders with a line on a marked row → the catalog-change repricer
        if ($set26 !== []) {
            $ids = array_column($set26, 'catalog_id');
            $cs = array_values(array_unique(array_merge(array_column($set26, 'item_code'), array_map(static fn(array $s): string => (string)$s['before']['code_2021'], $set26))));
            $inI = implode(',', array_fill(0, count($ids), '?'));
            $inC = implode(',', array_fill(0, count($cs), '?'));
            $os = $pdo->prepare("SELECT DISTINCT wo.* FROM work_orders wo INNER JOIN wo_boq_items b ON b.work_order_id = wo.id
                WHERE wo.deleted_at IS NULL AND (b.contract_item_id IN ({$inI}) OR (b.contract_item_id IS NULL AND b.item_code IN ({$inC}))) ORDER BY wo.id");
            $os->execute(array_merge($ids, $cs));
            $lk = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
                + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");
            $rules = new RulesEngine($pdo);
            $catRepo = new CatalogRepository($pdo);
            $bq = $pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :wo ORDER BY id');
            $tq = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
            $repriced = [];
            foreach ($os->fetchAll(PDO::FETCH_ASSOC) as $o) {
                $woId = (int)$o['id'];
                $lk->execute([':a' => $woId, ':b' => $woId]);
                $info = CatalogRepository::priceYearInfo($o);
                if ($info['source'] === 'unknown' || $info['year'] !== 2026) {
                    continue; // a 2021 order prices these rows as before: nothing changes (checked by the totals below)
                }
                if ((string)$o['status'] === 'approved' || (int)$lk->fetchColumn() > 0) {
                    $r['locked'][] = $woId . ' (' . $o['wo_number'] . ', ' . ((string)$o['status'] === 'approved' ? 'معتمد' : 'نسخة / شهادة') . ')';
                    continue;
                }
                $res = $boqRepo->repriceOrderForCatalogChanges($woId, $set26, static function (array $x) use ($audit, $woId, $ownerId): void {
                    $audit->log($woId, 'boq.repriced', $ownerId, 'admin', $x['before'], $x['after'],
                        "إعادة تسعير بعد تعليم بنود 2021 الملغية من عقد 2026 (migration 061): {$x['updated']} صف");
                }, 2026);
                $boqRepo->recalculateTotals($woId);
                if ($res['updated'] > 0) {
                    $rules->evaluate($woId);
                }
                foreach ($res['skipped'] as $sk) {
                    $r['skipped'][] = ['order' => $woId] + $sk;
                }
                // the lines that stay priced on a 2026 order although their item is cancelled from 2026 (kept: the repricer
                // never writes a NULL price over a row price; CatalogRepository already resolved these rows to NULL before
                // the mark, so it sees no catalog change) — named here and by the engine's V-58 warning
                $bq->execute([':wo' => $woId]);
                foreach ($bq->fetchAll(PDO::FETCH_ASSOC) as $b) {
                    if ($catRepo->cancelledIn2026Items([$b]) !== []) {
                        $r['kept'][] = ['order' => $woId, 'id' => (int)$b['id'], 'item_code' => (string)$b['item_code'], 'qty' => (float)$b['quantity'],
                            'price' => $b['contractor_unit_price'], 'total' => (float)$b['contractor_line_total']];
                    }
                }
                $tq->execute([':id' => $woId]);
                $now = $tq->fetch(PDO::FETCH_ASSOC);
                $repriced[$woId] = true;
                $r['orders'][] = ['id' => $woId, 'wo_number' => (string)$o['wo_number'], 'status' => (string)$o['status'], 'updated' => $res['updated'],
                    'skipped' => count($res['skipped']), 'before' => $totalsBefore[$woId], 'after' => [round((float)$now['contractor_total'], 2), round((float)$now['consultant_total'], 2)]];
            }
            $moved = [];
            foreach ($totalsAll() as $id => $tt) {
                if (!isset($repriced[$id]) && ($totalsBefore[$id] ?? null) !== $tt) {
                    $moved[] = $id . ': ' . json_encode($totalsBefore[$id] ?? null) . ' → ' . json_encode($tt);
                }
            }
            if ($moved !== []) {
                throw new RuntimeException('totals of orders outside the repriced set moved — rolled back: ' . implode(' | ', $moved));
            }
        }
        $audit->log(null, 'data.migration_061', $ownerId, 'admin', ['cells' => 0],
            ['cells' => count($r['cells']), 'schema' => $r['schema'], 'absent' => $r['absent'],
             'orders' => array_map(static fn(array $o): array => array_intersect_key($o, array_flip(['id', 'wo_number', 'updated', 'skipped', 'before', 'after'])), $r['orders']),
             'untouched' => $r['locked'], 'kept_lines' => $r['kept']], M061_REASON);
    }

    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach (array_reverse($added) as $c) {
        $pdo->exec("ALTER TABLE contract_items DROP COLUMN {$c}");
    }
    fwrite(STDERR, 'MIGRATION 061 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
if ($dryRun) {
    foreach (array_reverse($added) as $c) {
        $pdo->exec("ALTER TABLE contract_items DROP COLUMN {$c}"); // no trace: the columns this run added are dropped again
    }
}
$changed = count($r['cells']);
$n = static fn($v): string => $v === null ? 'NULL' : number_format((float)$v, 2);

$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration061', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changed > 0 || !is_file($reportFile)) {
    $L = ['# Migration 061 — بنود عقد 2021 الملغية من عقد 2026', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (الأعمدة اتضافت، البيانات اتطبقت واتقاست واترجعت، والأعمدة اتشالت تاني)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- حالة القاعدة قبل التشغيل: ' . ($r['state'] === 'before' ? 'قبل 061' : 'متطبق من قبل (ولا تغيير)'),
        '- الأعمدة: ' . ($r['schema'] === [] ? 'مفيش تغيير' : implode('، ', $r['schema'])) . '.',
        '- المصدر الأساسي: «المقارنة» في `2026_حساب كميات عقد 2026 النهائي.xlsx` (العمود A = كود 2021 اللي ليه مقابل في 2026): ولا كود من الـ 82 موجود فيه.',
        '- التأكيد: `UDSMtrlMnl2026D.xlsx` «' . M061_SHEET . '» (82 صف: 77 ملغي + 5 رقمهم مستخدم في 2026 لبند تاني)، ومتطابق مع HORUS `uds_cancelled_items.json` (ADR-125). ' . implode(' · ', $r['notes']),
        '- ولا خانة سعر اتغيرت: أمر 2021 بيسعّر البنود دي زي ما هو، وأمر 2026 بياخد NULL (CatalogRepository::isCancelledIn2026).', ''];
    $L[] = '## أوامر 2026 المفتوحة (قبل ← بعد)';
    $L[] = '';
    if ($r['orders'] === []) {
        $L[] = '- مفيش أمر 2026 مفتوح عليه سطر من البنود دي.';
    } else {
        $L[] = '| الأمر | الرقم | الحالة | سطور اتسعّرت | سطور اتسابت | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد |';
        $L[] = '|---:|---|---|---:|---:|---:|---:|---:|---:|';
        foreach ($r['orders'] as $o) {
            $L[] = "| {$o['id']} | {$o['wo_number']} | {$o['status']} | {$o['updated']} | {$o['skipped']} | {$n($o['before'][0])} | {$n($o['after'][0])} | {$n($o['before'][1])} | {$n($o['after'][1])} |";
        }
    }
    foreach ($r['skipped'] as $s) {
        $L[] = "- سطر #{$s['id']} على الأمر {$s['order']} ({$s['item_code']}) فضل بسعره ({$n($s['row_contractor_price'] ?? null)}): " . implode('، ', $s['reasons'])
            . ' — البند ملغي من 2026، والسطر بيتأرشف في 063 (القرار ق1، تنبيه V-58).';
    }
    foreach ($r['kept'] as $k) {
        $L[] = "- الأمر {$k['order']} سطر #{$k['id']} ({$k['item_code']}، الكمية {$k['qty']} × {$n($k['price'])} = {$n($k['total'])}) فضل بسعره زي ما هو: البند ملغي من عقد 2026"
            . ' والسطر بيتأرشف في 063 (القرار ق1، تنبيه V-58). أي سطر جديد بالكود ده على أمر 2026 هيطلع من غير سعر.';
    }
    $L[] = '- أوامر ما اتلمستش (معتمدة / بنسخة / بشهادة): ' . ($r['locked'] === [] ? 'مفيش' : implode('، ', $r['locked'])) . '.';
    $L[] = '- كل الأوامر التانية (ومنها أوامر 2021): الإجماليات زي ما هي (اتقاست قبل وبعد).';
    $L[] = '';
    $L[] = '## الخانات اللي اتغيرت (' . $changed . ')';
    $L[] = '';
    $L[] = '| صف | الكود | كود 2021 | الحقل | قبل | بعد | سعر 2021 (زي ما هو) | المصدر |';
    $L[] = '|---:|---|---|---|---:|---:|---:|---|';
    foreach ($r['cells'] as $x) {
        $L[] = "| {$x['id']} | {$x['item_code']} | {$x['code_2021']} | {$x['field']} | {$x['old']} | {$x['new']} | {$n($x['price_2021'])} | {$x['source']} |";
    }
    if ($r['already'] !== []) {
        $L[] = '';
        $L[] = '- متعلّم من قبل: ' . implode('، ', $r['already']) . '.';
    }
    $L[] = '';
    $L[] = '## أكواد القائمة اللي مالهاش صف في الكتالوج (' . count($r['absent']) . ')';
    $L[] = '';
    $L[] = '- ' . ($r['absent'] === [] ? 'مفيش' : implode('، ', $r['absent'])) . '. مش موجودين كمان في PriceList212 (عمود جدة)، فمفيش سعر 2021 يتضاف؛ وأمر 2026 بالكود ده: V-58 بيعلّمه (القائمة في CatalogRepository::CANCELLED_2021_CODES).';
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back) ' : 'APPLIED ') . "MIGRATION 061 on DB={$dbName}: changed={$changed} state={$r['state']}"
    . ' schema=' . count($r['schema']) . ' absent=' . count($r['absent']) . ' orders_seen=' . count($r['orders']) . ' untouched_orders=' . count($r['locked']) . ' kept_lines=' . count($r['kept']) . "\n";
echo 'report: ' . $reportFile . "\n";
