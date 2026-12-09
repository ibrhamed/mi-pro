<?php
declare(strict_types=1);

/**
 * MI PRO Migration 035 — UDS materials (owner 2026-12-09): fills «الكمية المخططة / PLANNED» and «كمية المستودع / ISSUED»
 * on the orders' EXISTING material rows from the screenshots already stored (wo_ocr_results of documents not deleted),
 * with the same plan as auto-prepare (MaterialScreenFill):
 *   - planned_qty ← the «الكمية الفعلية» column of the UDS screen «عرض موازنة المواد YSMS0H9», only where it is empty;
 *   - disbursed_qty (net_qty = disbursed − returned) ← ONLY the warehouse statement's «المستخدم بالموقع» (owner 2026-12-09:
 *     «لا ماياخدش المصروفه من uds لان العمود خاص بكمية المستودع»). A value in ISSUED whose provenance is a UDS document
 *     (MaterialScreenFill::issuedSource: a row made from the YSMS0H9 screen, order 74's hydrated YSMS0H9 page, or a
 *     materials-review export whose `uds_actual` column the SAP upload took as issued — decided by the stored file's
 *     header, else by its document type / name) is replaced by the statement's value, or — no statement for the code —
 *     moved out (ISSUED empty); the old row is archived first in full (wo_materials_archive, migration '035'), never
 *     deleted. A `uds_actual` value becomes the row's PLANNED when that is empty. A row a person entered, a SAP sheet with
 *     a real issued column, a reverse suggestion the owner clicked or a warehouse row is never moved (listed «kept»).
 * Not added here: a screen code that has no row on the order (listed; auto-prepare adds it).
 * Approved / locked orders (approved, an approved version, a certificate / collection) are refused (listed, unchanged).
 * When a change moves what the rules count (ExcelParserService::withPlannedEstimate: a new net, or a planned quantity on a
 * row with nothing disbursed — with ISSUED empty the rules count PLANNED), the order's totals are recalculated
 * (BoqRepository::recalculateTotals) and its rules evaluated; the report gives the totals before / after per order (and
 * for 4 / 16 / 74 / 172 / 173 always). The contractor / consultant total of EVERY order must stay the same: if one would
 * change, nothing is written (rolled back, the order and its totals listed) — the dry-run reports it.
 * One transaction. Applied once (audit data.migration_035): a re-run writes nothing. --dry-run applies, measures and
 * rolls back. Writes docs/reports/migration035_<db>_<dryrun|apply>.md (every changed cell, before → after).
 * Usage: php database/migrations/035_fill_planned_and_issued.php [--dry-run]
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\AuditLogger;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\MaterialScreenFill;
use MiPro\RulesEngine;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$dryRun = in_array('--dry-run', $argv ?? [], true);
$dbName = (string)$config['db']['name'];

const M035_REASON = 'موازنة المواد (المالك 2026-12-09): الكمية المخططة ← عمود الكمية الفعلية في موازنة مواد UDS (YSMS0H9)، كمية المستودع ← عمود المستخدم بالموقع في بيان المستودع';
const M035_WATCH = [4, 16, 74, 172, 173];

$totals = static function (int $id) use ($pdo): array {
    $o = $pdo->prepare('SELECT contractor_total, consultant_total FROM work_orders WHERE id = :id');
    $o->execute([':id' => $id]);
    $row = $o->fetch(PDO::FETCH_ASSOC) ?: ['contractor_total' => null, 'consultant_total' => null];
    $b = $pdo->prepare('SELECT quantity, contractor_unit_price, consultant_unit_price, verification_state FROM wo_boq_items WHERE work_order_id = :id');
    $b->execute([':id' => $id]);
    $s = CalculationEngine::summarizeBoq($b->fetchAll(PDO::FETCH_ASSOC));
    return ['contractor' => round((float)$row['contractor_total'], 2), 'consultant' => round((float)$row['consultant_total'], 2),
        'sum_contractor' => round((float)$s['contractor_subtotal'], 2), 'sum_consultant' => round((float)$s['consultant_subtotal'], 2)];
};
$rulesNet = static function (int $id) use ($pdo): array {
    // what the rules count per code (ExcelParserService::withPlannedEstimate), for the before / after table
    $st = $pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :id ORDER BY id');
    $st->execute([':id' => $id]);
    $out = [];
    foreach (\MiPro\ExcelParserService::withPlannedEstimate($st->fetchAll(PDO::FETCH_ASSOC)) as $m) {
        $out[(string)$m['material_code']] = round(($out[(string)$m['material_code']] ?? 0.0) + (float)$m['net_qty'], 3);
    }
    return $out;
};

$r = ['state' => '', 'orders' => [], 'refused' => [], 'watch' => []];
$audit = new AuditLogger($pdo);
$boqRepo = new BoqRepository($pdo);

$pdo->beginTransaction();
try {
    $done = (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_035'")->fetchColumn();
    $r['state'] = $done > 0 ? 'already' : 'before';
    foreach (M035_WATCH as $w) {
        $r['watch'][$w] = ['before' => $totals($w), 'after' => null];
    }

    $allTotals = static fn(): array => array_map(static fn(array $t): array => [round((float)$t['contractor_total'], 2), round((float)$t['consultant_total'], 2)],
        array_column($pdo->query('SELECT id, contractor_total, consultant_total FROM work_orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), null, 'id'));
    $allBefore = $allTotals();
    if ($r['state'] === 'before') {
        $ownerId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
        if ($ownerId <= 0) {
            throw new RuntimeException('no admin (owner) account.');
        }
        // every order with a stored screen or a material row (a UDS value in ISSUED needs no screen to be moved out)
        $orderIds = $pdo->query('SELECT id FROM work_orders w WHERE w.deleted_at IS NULL AND (
                EXISTS (SELECT 1 FROM wo_ocr_results o INNER JOIN wo_documents d ON d.id = o.document_id AND d.deleted_at IS NULL WHERE o.work_order_id = w.id)
                OR EXISTS (SELECT 1 FROM wo_materials m WHERE m.work_order_id = w.id))
            ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $docRepo = new DocumentRepository($pdo, $rootDir);
        $ocrSt = $pdo->prepare('SELECT o.* FROM wo_ocr_results o INNER JOIN wo_documents d ON d.id = o.document_id AND d.deleted_at IS NULL
            WHERE o.work_order_id = :wo ORDER BY o.created_at DESC, o.id DESC');
        $matSt = $pdo->prepare('SELECT * FROM wo_materials WHERE work_order_id = :wo ORDER BY id');
        $ordSt = $pdo->prepare('SELECT id, wo_number, status FROM work_orders WHERE id = :id FOR UPDATE');
        $lkSt = $pdo->prepare("SELECT (SELECT COUNT(*) FROM wo_versions WHERE work_order_id = :a)
            + (SELECT COUNT(*) FROM wo_financial_lifecycle WHERE work_order_id = :b AND collection_status <> 'pending')");

        foreach (array_map('intval', $orderIds) as $wo) {
            $ocrSt->execute([':wo' => $wo]);
            $values = MaterialScreenFill::valuesByCode(MaterialScreenFill::screensFromOcr($ocrSt->fetchAll(PDO::FETCH_ASSOC)));
            $udsDocs = MaterialScreenFill::udsActualDocs($pdo, $docRepo, $wo);
            $matSt->execute([':wo' => $wo]);
            $plan = MaterialScreenFill::plan($matSt->fetchAll(PDO::FETCH_ASSOC), $values, $udsDocs);
            if ($values === [] && $plan['updates'] === []) {
                continue;
            }
            $ordSt->execute([':id' => $wo]);
            $order = $ordSt->fetch(PDO::FETCH_ASSOC);
            $entry = ['id' => $wo, 'wo_number' => (string)$order['wo_number'], 'plan' => $plan, 'uds_docs' => $udsDocs, 'applied' => 0, 'rules' => false,
                'totals_before' => null, 'totals_after' => null, 'net_before' => [], 'net_after' => []];
            if ($plan['updates'] !== []) {
                $lkSt->execute([':a' => $wo, ':b' => $wo]);
                if ((string)$order['status'] === 'approved' || (int)$lkSt->fetchColumn() > 0) {
                    $r['refused'][] = $entry;
                    continue;
                }
                $entry['totals_before'] = $totals($wo);
                $entry['net_before'] = $rulesNet($wo);
                $entry['applied'] = MaterialScreenFill::applyUpdates($pdo, $wo, $plan['updates'], $ownerId, '035');
                if ($entry['applied'] !== count($plan['updates'])) {
                    throw new RuntimeException("order {$order['wo_number']}: " . count($plan['updates']) . " rows planned, {$entry['applied']} written — rolled back.");
                }
                $entry['rules'] = array_filter(array_column($plan['updates'], 'rules')) !== [];
                if ($entry['rules']) {
                    $boqRepo->recalculateTotals($wo);
                    (new RulesEngine($pdo))->evaluate($wo);
                }
                $entry['totals_after'] = $totals($wo);
                $entry['net_after'] = $rulesNet($wo);
                $audit->log($wo, 'data.migration_035', $ownerId, 'admin',
                    ['cells' => array_map(static fn(array $u): array => ['id' => $u['id'], 'code' => $u['code']] + array_diff_key($u['before'], ['notes' => 1]), $plan['updates']),
                     'totals' => $entry['totals_before']],
                    ['cells' => array_map(static fn(array $u): array => ['id' => $u['id'], 'code' => $u['code']] + array_diff_key($u['after'], ['notes' => 1]), $plan['updates']),
                     'totals' => $entry['totals_after'], 'rules_recalculated' => $entry['rules']],
                    M035_REASON);
            }
            $r['orders'][] = $entry;
        }
        $audit->log(null, 'data.migration_035', $ownerId, 'admin', null,
            ['orders_changed' => count(array_filter($r['orders'], static fn(array $e): bool => $e['applied'] > 0)),
             'cells' => array_sum(array_map(static fn(array $e): int => $e['applied'], $r['orders'])),
             'refused' => array_column($r['refused'], 'wo_number')], M035_REASON);
    }
    foreach (M035_WATCH as $w) {
        $r['watch'][$w]['after'] = $totals($w);
    }
    // no order's contractor / consultant total may change: listed, and an apply is refused (rolled back)
    $r['totals_changed'] = [];
    foreach ($allTotals() as $id => $t) {
        if (($allBefore[$id] ?? null) !== $t) {
            $r['totals_changed'][$id] = ['before' => $allBefore[$id] ?? null, 'after' => $t];
        }
    }
    if (!$dryRun && $r['totals_changed'] !== []) {
        $pdo->rollBack();
        fwrite(STDERR, 'MIGRATION 035 REFUSED, rolled back: order totals would change: ' . json_encode($r['totals_changed']) . "\n");
        exit(2);
    }
    $dryRun ? $pdo->rollBack() : $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'MIGRATION 035 FAILED, data rolled back: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
$changedRows = array_sum(array_map(static fn(array $e): int => $e['applied'], $r['orders']));
$n2 = static fn($v): string => number_format((float)$v, 2);
$q = static fn($v): string => $v === null ? 'NULL' : rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.');
$cell = static fn(string $s): string => str_replace(['|', "\n"], ['¦', ' '], $s);

// ---- markdown report (a re-run on the applied state keeps the report of the run that changed the data)
$reportDir = $rootDir . '/docs/reports';
$reportFile = \MiPro\ApplyGuard::migrationReportFile($reportDir, 'migration035', $dbName, $dryRun); // a re-apply on mi_pro never overwrites the first apply report
if ($changedRows > 0 || !is_file($reportFile)) {
    $L = ['# Migration 035 — تعبئة «الكمية المخططة» و«كمية المستودع» من صور موازنة مواد UDS وبيان المستودع', '',
        '- القاعدة: `' . $dbName . '` — الوضع: **' . ($dryRun ? 'dry-run (اتطبق واتقاس واترجع بالكامل)' : 'تطبيق') . '** — ' . date('Y-m-d H:i'),
        '- السبب: «' . M035_REASON . '».',
        '- الحالة قبل التشغيل: ' . ($r['state'] === 'before' ? 'أول تشغيل' : 'متطبق من قبل (ولا تغيير)'),
        '- المصدر: نص الـ OCR المخزن لكل مستند مش محذوف (wo_ocr_results)، متقري تاني بنفس المحلل (OcrService::parseYsms0h9Screen / parseWarehouseReportScreen).',
        '- القاعدة: PLANNED بيتملى بس لو فاضي. ISSUED = «المستخدم بالموقع» من بيان المستودع بس؛ أي قيمة في ISSUED مصدرها مستند UDS (لقطة YSMS0H9 «المصروفة»، أو عمود uds_actual في ملف مراجعة المواد) بتتأرشف (wo_materials_archive، migration 035) وبعدين بتتبدل ببيان المستودع أو بتفضى. أي صف مدخل من مستخدم أو SAP حقيقي أو بيان مستودع ما بيتلمسش.',
        '- مستندات ملف مراجعة المواد اللي عمود الكمية فيها كان uds_actual: ' . (implode('، ', array_merge([], ...array_map(static fn(array $e): array => array_map(static fn($d, $how): string => "{$e['wo_number']} مستند #{$d} (" . ($how === 'header' ? 'من عناوين الملف' : 'من نوع / اسم المستند') . ')', array_keys($e['uds_docs']), $e['uds_docs']), array_merge($r['orders'], $r['refused'])))) ?: 'مفيش') . '.', ''];
    $L[] = '## الخلايا اللي اتغيرت (قبل ← بعد)';
    $L[] = '';
    $L[] = '| الأمر | الصف | الكود | الأصل / مصدر ISSUED | العمود | قبل | بعد | يأثر على القواعد | اتأرشف |';
    $L[] = '|---|---:|---|---|---|---:|---:|---|---|';
    $any = false;
    foreach ($r['orders'] as $e) {
        foreach ($e['plan']['updates'] as $u) {
            foreach (['planned_qty', 'disbursed_qty', 'net_qty'] as $col) {
                if (array_key_exists($col, $u['after'])) {
                    $any = true;
                    $L[] = "| {$e['wo_number']} (#{$e['id']}) | {$u['id']} | {$u['code']} | {$u['origin']} / " . ($u['source'] ?? '—') . " | {$col} | {$q($u['before'][$col] ?? null)} | {$q($u['after'][$col])} | " . ($u['rules'] ? 'نعم' : 'لا') . ' | ' . (empty($u['archive']) ? '' : 'نعم') . ' |';
                }
            }
            $L[] = "| | | | | notes (+) | | " . $cell($u['notes']) . ' | | |';
        }
    }
    if (!$any) {
        $L[] = '| — | | | | | | | | |';
    }
    $L[] = '';
    $L[] = '## صافي القواعد لكل كود (ExcelParserService::withPlannedEstimate) قبل ← بعد — الأوامر اللي اتغيرت';
    $L[] = '';
    $L[] = '| الأمر | الكود | قبل | بعد |';
    $L[] = '|---|---|---:|---:|';
    foreach ($r['orders'] as $e) {
        if ($e['applied'] === 0) {
            continue;
        }
        foreach (array_unique(array_merge(array_keys($e['net_before']), array_keys($e['net_after']))) as $code) {
            $b = $e['net_before'][$code] ?? null;
            $a = $e['net_after'][$code] ?? null;
            if ($b !== $a) {
                $L[] = "| {$e['wo_number']} | {$code} | {$q($b)} | {$q($a)} |";
            }
        }
    }
    $L[] = '';
    $L[] = '## إجماليات الأوامر (المقاول / الاستشاري)';
    $L[] = '';
    $L[] = '| الأمر | اتعاد الحساب (recalculateTotals) | المقاول قبل | المقاول بعد | الاستشاري قبل | الاستشاري بعد |';
    $L[] = '|---|---|---:|---:|---:|---:|';
    $shown = [];
    foreach ($r['orders'] as $e) {
        if ($e['applied'] === 0) {
            continue;
        }
        $shown[$e['id']] = true;
        $L[] = "| {$e['wo_number']} (#{$e['id']}) | " . ($e['rules'] ? 'نعم (كميات القواعد اتغيرت)' : 'لا (ما فيش كمية بتدخل القواعد اتغيرت)')
            . " | {$n2($e['totals_before']['contractor'])} | {$n2($e['totals_after']['contractor'])} | {$n2($e['totals_before']['consultant'])} | {$n2($e['totals_after']['consultant'])} |";
    }
    foreach ($r['watch'] as $w => $t) {
        if (!isset($shown[$w])) {
            $L[] = "| #{$w} (ما اتغيرش) | لا | {$n2($t['before']['contractor'])} | {$n2($t['after']['contractor'])} | {$n2($t['before']['consultant'])} | {$n2($t['after']['consultant'])} |";
        }
    }
    $L[] = '';
    $L[] = '## إجمالي أي أمر اتغير؟ (لازم يفضل زي ما هو)';
    $L[] = '';
    $L[] = $r['totals_changed'] === [] ? '- لا — إجمالي المقاول والاستشاري لكل أوامر القاعدة (' . count($allBefore) . ' أمر) زي ما هو.'
        : implode("\n", array_map(static fn($id, array $t): string => "- **#{$id}: المقاول {$n2($t['before'][0] ?? 0)} → {$n2($t['after'][0])} · الاستشاري {$n2($t['before'][1] ?? 0)} → {$n2($t['after'][1])}** — التطبيق مرفوض", array_keys($r['totals_changed']), $r['totals_changed']));
    $L[] = '';
    $L[] = '## القيم اللي اتأرشفت واتشالت من ISSUED (مصدرها UDS مش بيان مستودع)';
    $L[] = '';
    $L[] = '| الأمر | الصف | الكود | مصدر القيمة القديمة | ISSUED قبل | ISSUED بعد | PLANNED بعد | السبب في الأرشيف |';
    $L[] = '|---|---:|---|---|---:|---:|---:|---|';
    $arch = false;
    foreach ($r['orders'] as $e) {
        foreach ($e['plan']['updates'] as $u) {
            if (empty($u['archive'])) {
                continue;
            }
            $arch = true;
            $L[] = "| {$e['wo_number']} | {$u['id']} | {$u['code']} | {$u['source']} | {$q($u['before']['disbursed_qty'] ?? null)} | "
                . (abs((float)($u['after']['disbursed_qty'] ?? 0)) < 0.0005 ? '— (فاضي)' : $q($u['after']['disbursed_qty'])) . ' | '
                . $q(array_key_exists('planned_qty', $u['after']) ? $u['after']['planned_qty'] : ($u['planned_now'] ?? null)) . ' | ' . $cell((string)$u['archive']) . ' |';
        }
    }
    if (!$arch) {
        $L[] = '| — | | | | | | | |';
    }
    $L[] = '';
    $L[] = '## صفوف ما اتغيرتش (قيمة مدخلة من مصدر تاني)';
    $L[] = '';
    $kept = false;
    foreach (array_merge($r['orders'], $r['refused']) as $e) {
        foreach ($e['plan']['kept'] as $k) {
            $kept = true;
            $L[] = "- {$e['wo_number']} · صف {$k['id']} · {$k['code']}: " . $cell($k['why']);
        }
    }
    if (!$kept) {
        $L[] = '- مفيش.';
    }
    $L[] = '';
    $L[] = '## أكواد في الصور ملهاش صف على الأمر (ما اتضافتش هنا — «إعداد المقايسة» بيضيفها)';
    $L[] = '';
    $miss = false;
    foreach ($r['orders'] as $e) {
        foreach ($e['plan']['missing'] as $v) {
            $miss = true;
            $L[] = "- {$e['wo_number']} · {$v['code']}: الفعلية " . $q($v['planned']) . ' · المستودع ' . $q($v['issued']) . ($v['issued_src'] !== null ? " ({$v['issued_src']})" : '');
        }
    }
    if (!$miss) {
        $L[] = '- مفيش.';
    }
    $L[] = '';
    $L[] = '## قيم ما اتاخدتش (صورتين مختلفتين لنفس الكود — النسبة بين الأعمدة عمرها ما بترفض قراءة)';
    $L[] = '';
    $conf = false;
    foreach ($r['orders'] as $e) {
        foreach ($e['plan']['conflicts'] as $code => $lines) {
            foreach ($lines as $ln) {
                $conf = true;
                $L[] = "- {$e['wo_number']} · {$code}: " . $cell($ln);
            }
        }
    }
    if (!$conf) {
        $L[] = '- مفيش.';
    }
    $L[] = '';
    $L[] = '## أوامر اترفضت (معتمدة / مقفولة)';
    $L[] = '';
    $L[] = $r['refused'] === [] ? '- مفيش.' : implode("\n", array_map(static fn(array $e): string => "- {$e['wo_number']} (#{$e['id']}): " . count($e['plan']['updates']) . ' صف كان هيتغير — ما اتلمسش', $r['refused']));
    if (!is_dir($reportDir)) {
        mkdir($reportDir, 0775, true);
    }
    file_put_contents($reportFile, implode("\n", $L) . "\n");
}

echo ($dryRun ? 'DRY-RUN (rolled back)' : 'APPLIED') . " MIGRATION 035 on DB={$dbName}: state={$r['state']} rows_changed={$changedRows}"
    . ' orders_changed=' . count(array_filter($r['orders'], static fn(array $e): bool => $e['applied'] > 0)) . ' refused=' . count($r['refused']) . "\n";
foreach ($r['watch'] as $w => $t) {
    echo "  order #{$w}: contractor {$n2($t['before']['contractor'])} → {$n2($t['after']['contractor'])} · consultant {$n2($t['before']['consultant'])} → {$n2($t['after']['consultant'])}\n";
}
echo 'report: ' . $reportFile . "\n";
