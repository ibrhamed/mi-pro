<?php
declare(strict_types=1);

/**
 * Live drift report (plan PLAN_FINISH_2026-12-08 principle B-2) — READ-ONLY on both databases (writes only the markdown
 * report). Compares live `mi_pro` with the fixed test snapshot `mipro_golden` (tests/golden/GOLDEN.md):
 *   - every work order: contractor / consultant totals, status, deleted or not;
 *   - per order: number of BOQ lines (wo_boq_items) and of trench rows (wo_trench_rows: count + metres);
 * and, for every order that changed, its source: the audit_events of live written after the snapshot (id above the
 * snapshot's last audit id) — id, work_order_id, event_type, actor_id, actor_role, before_json, after_json, reason,
 * engine_version, created_at.
 * Not a test: a drift never fails it (exit 0); exit 1 only when it cannot read a database or write the report.
 *
 * Usage: php scripts/drift_report.php [--live=mi_pro] [--golden=mipro_golden] [--out=docs/reports/drift_<date>.md]
 */

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';

use MiPro\Database;

$opt = ['live' => 'mi_pro', 'golden' => 'mipro_golden', 'out' => ''];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--(live|golden|out)=(.+)$/', (string)$a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
foreach (['live', 'golden'] as $k) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $opt[$k])) {
        fwrite(STDERR, "Bad --{$k} database name.\n");
        exit(1);
    }
}
if ($opt['live'] === $opt['golden']) {
    fwrite(STDERR, "--live and --golden must be two databases.\n");
    exit(1);
}

$config = require $root . '/config/config.php';
date_default_timezone_set((string)($config['app']['timezone'] ?? 'Asia/Riyadh'));
$now = date('Y-m-d H:i:s');
$out = $opt['out'] !== '' ? $opt['out'] : $root . '/docs/reports/drift_' . date('Y-m-d') . '.md';
$L = $opt['live'];
$G = $opt['golden'];

$golden = is_file($root . '/tests/golden/golden.json') ? (json_decode((string)file_get_contents($root . '/tests/golden/golden.json'), true) ?: []) : [];

try {
    $pdo = Database::connect(['name' => $L] + $config['db']);
    // one consistent, read-only view of both databases
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

    $orders = static function (PDO $pdo, string $db): array {
        $r = [];
        foreach ($pdo->query("SELECT id, wo_number, status, contractor_total, consultant_total, deleted_at FROM `{$db}`.work_orders") as $o) {
            $r[(int)$o['id']] = $o;
        }
        return $r;
    };
    $perOrder = static function (PDO $pdo, string $sql): array {
        $r = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_NUM) as $row) {
            $r[(int)$row[0]] = array_slice($row, 1);
        }
        return $r;
    };
    $ordL = $orders($pdo, $L);
    $ordG = $orders($pdo, $G);
    $boqL = $perOrder($pdo, "SELECT work_order_id, COUNT(*) FROM `{$L}`.wo_boq_items GROUP BY work_order_id");
    $boqG = $perOrder($pdo, "SELECT work_order_id, COUNT(*) FROM `{$G}`.wo_boq_items GROUP BY work_order_id");
    $trL = $perOrder($pdo, "SELECT work_order_id, COUNT(*), COALESCE(SUM(length_m), 0) FROM `{$L}`.wo_trench_rows GROUP BY work_order_id");
    $trG = $perOrder($pdo, "SELECT work_order_id, COUNT(*), COALESCE(SUM(length_m), 0) FROM `{$G}`.wo_trench_rows GROUP BY work_order_id");
    $auditMaxG = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `{$G}`.audit_events")->fetchColumn();
    $auditMaxL = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `{$L}`.audit_events")->fetchColumn();
    $st = $pdo->prepare("SELECT id, work_order_id, event_type, actor_id, actor_role, before_json, after_json, reason, engine_version, created_at FROM `{$L}`.audit_events WHERE id > ? ORDER BY id");
    $st->execute([$auditMaxG]);
    $events = $st->fetchAll(PDO::FETCH_ASSOC);
    $pdo->exec('COMMIT');
} catch (Throwable $e) {
    fwrite(STDERR, 'DRIFT ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}

$money = static fn($v): string => $v === null ? '—' : number_format((float)$v, 2);
$signed = static fn(float $d): string => ($d > 0 ? '+' : ($d < 0 ? '−' : '')) . number_format(abs($d), 2);
$cell = static function ($v, int $max = 0): string {
    if ($v === null) {
        return '—';
    }
    $s = preg_replace('/\s+/u', ' ', (string)$v);
    if ($max > 0 && mb_strlen($s) > $max) {
        $s = mb_substr($s, 0, $max) . '…';
    }
    return str_replace('|', '\\|', $s);
};

// ---- which orders changed
$changed = [];
foreach (array_unique(array_merge(array_keys($ordL), array_keys($ordG))) as $id) {
    $l = $ordL[$id] ?? null;
    $g = $ordG[$id] ?? null;
    $what = [];
    if ($l === null || $g === null) {
        $what[] = $l === null ? 'مش موجود على الحي' : 'جديد على الحي';
    } else {
        if ((string)$l['contractor_total'] !== (string)$g['contractor_total']) {
            $what[] = 'إجمالي المقاول';
        }
        if ((string)$l['consultant_total'] !== (string)$g['consultant_total']) {
            $what[] = 'إجمالي الاستشاري';
        }
        if ((string)$l['status'] !== (string)$g['status']) {
            $what[] = 'الحالة';
        }
        if (($l['deleted_at'] === null) !== ($g['deleted_at'] === null)) {
            $what[] = 'الحذف';
        }
    }
    if ((int)($boqL[$id][0] ?? 0) !== (int)($boqG[$id][0] ?? 0)) {
        $what[] = 'سطور المقايسة';
    }
    if ((int)($trL[$id][0] ?? 0) !== (int)($trG[$id][0] ?? 0) || (string)($trL[$id][1] ?? '0') !== (string)($trG[$id][1] ?? '0')) {
        $what[] = 'صفوف الحفر';
    }
    if ($what !== []) {
        $changed[$id] = $what;
    }
}
ksort($changed);

$byOrder = [];
$noOrder = [];
foreach ($events as $ev) {
    if ($ev['work_order_id'] === null) {
        $noOrder[(string)$ev['event_type']] = ($noOrder[(string)$ev['event_type']] ?? 0) + 1;
    } else {
        $byOrder[(int)$ev['work_order_id']][] = $ev;
    }
}

// ---- report
$R = [];
$R[] = '# تقرير انحراف الحي عن اللقطة الثابتة';
$R[] = '';
$R[] = "- الوقت: {$now} — قراءة بس من القاعدتين (`{$L}` و`{$G}`)، **مش اختبار**: الانحراف ما بيوقّعش حاجة.";
$R[] = '- اللقطة: `' . $G . '`'
    . (isset($golden['as_of']) ? ' = الحي المعتمد لحد ' . $golden['as_of'] : '')
    . (isset($golden['built_at']) ? ' (اتعملت ' . $golden['built_at'] . '، بصمة `' . substr((string)($golden['signature_sha256'] ?? ''), 0, 16) . '…`)' : '')
    . ' — `tests/golden/GOLDEN.md`.';
$R[] = "- الأحداث الجديدة = `audit_events` على الحي بعد آخر حدث في اللقطة (id > {$auditMaxG}؛ آخر id على الحي {$auditMaxL}).";
$R[] = '';
$R[] = '## الملخص';
$R[] = '';
$R[] = '| البند | العدد |';
$R[] = '|---|---|';
$R[] = '| أوامر اتقارنت | ' . count(array_unique(array_merge(array_keys($ordL), array_keys($ordG)))) . ' |';
$R[] = '| **أوامر اتغيرت** | **' . count($changed) . '** |';
$R[] = '| أحداث جديدة على الحي | ' . count($events) . ' |';
$R[] = '';
$R[] = '## الأوامر اللي اتغيرت';
$R[] = '';
if ($changed === []) {
    $R[] = 'مفيش. الحي زي اللقطة في الإجماليات وسطور المقايسة وصفوف الحفر.';
} else {
    $R[] = '| # | رقم الأمر | إيه اللي اتغير | المقاول: اللقطة ← الحي (الفرق) | الاستشاري: اللقطة ← الحي (الفرق) | الحالة | سطور المقايسة | صفوف الحفر (عدد / م) |';
    $R[] = '|---|---|---|---|---|---|---|---|';
    foreach ($changed as $id => $what) {
        $l = $ordL[$id] ?? null;
        $g = $ordG[$id] ?? null;
        $c = $money($g['contractor_total'] ?? null) . ' ← ' . $money($l['contractor_total'] ?? null)
            . ' (' . $signed((float)($l['contractor_total'] ?? 0) - (float)($g['contractor_total'] ?? 0)) . ')';
        $k = $money($g['consultant_total'] ?? null) . ' ← ' . $money($l['consultant_total'] ?? null)
            . ' (' . $signed((float)($l['consultant_total'] ?? 0) - (float)($g['consultant_total'] ?? 0)) . ')';
        $s = ($g['status'] ?? '—') . ' ← ' . ($l['status'] ?? '—');
        $b = (int)($boqG[$id][0] ?? 0) . ' ← ' . (int)($boqL[$id][0] ?? 0);
        $t = (int)($trG[$id][0] ?? 0) . ' / ' . number_format((float)($trG[$id][1] ?? 0), 2) . ' ← '
            . (int)($trL[$id][0] ?? 0) . ' / ' . number_format((float)($trL[$id][1] ?? 0), 2);
        $R[] = "| {$id} | " . ($l['wo_number'] ?? $g['wo_number'] ?? '—') . ' | ' . implode('، ', $what) . " | {$c} | {$k} | {$s} | {$b} | {$t} |";
    }
}
$R[] = '';
$R[] = '## مصدر كل تغيير (`audit_events` على الحي بعد اللقطة)';
foreach ($changed as $id => $what) {
    $R[] = '';
    $R[] = "### أمر #{$id} (" . ($ordL[$id]['wo_number'] ?? $ordG[$id]['wo_number'] ?? '—') . ')';
    $R[] = '';
    if (empty($byOrder[$id])) {
        $R[] = 'مفيش حدث في `audit_events` على الأمر ده بعد اللقطة: **المصدر مش متسجل** (تعديل من غير تسجيل، راجعه).';
        continue;
    }
    $R[] = '| id | work_order_id | event_type | actor_id | actor_role | before_json | after_json | reason | engine_version | created_at |';
    $R[] = '|---|---|---|---|---|---|---|---|---|---|';
    foreach ($byOrder[$id] as $ev) {
        $R[] = '| ' . $ev['id'] . ' | ' . $ev['work_order_id'] . ' | ' . $cell($ev['event_type']) . ' | ' . $cell($ev['actor_id']) . ' | '
            . $cell($ev['actor_role']) . ' | ' . $cell($ev['before_json'], 300) . ' | ' . $cell($ev['after_json'], 300) . ' | '
            . $cell($ev['reason'], 300) . ' | ' . $cell($ev['engine_version']) . ' | ' . $cell($ev['created_at']) . ' |';
    }
}
if ($changed === []) {
    $R[] = '';
    $R[] = 'مفيش أوامر اتغيرت.';
}
$quiet = array_diff(array_keys($byOrder), array_keys($changed));
$R[] = '';
$R[] = '## أحداث جديدة على أوامر ما اتغيرتش أرقامها';
$R[] = '';
if ($quiet === []) {
    $R[] = 'مفيش.';
} else {
    $R[] = '| # | الأحداث (id: event_type) |';
    $R[] = '|---|---|';
    sort($quiet);
    foreach ($quiet as $id) {
        $R[] = "| {$id} | " . implode('، ', array_map(static fn($e) => $e['id'] . ': ' . $e['event_type'], $byOrder[$id])) . ' |';
    }
}
$R[] = '';
$R[] = '## أحداث جديدة من غير أمر';
$R[] = '';
if ($noOrder === []) {
    $R[] = 'مفيش.';
} else {
    $R[] = '| event_type | العدد |';
    $R[] = '|---|---|';
    ksort($noOrder);
    foreach ($noOrder as $type => $n) {
        $R[] = "| {$cell($type)} | {$n} |";
    }
}

$dir = dirname($out);
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "DRIFT ERROR: cannot create {$dir}\n");
    exit(1);
}
if (file_put_contents($out, implode("\n", $R) . "\n") === false) {
    fwrite(STDERR, "DRIFT ERROR: cannot write {$out}\n");
    exit(1);
}
foreach ($changed as $id => $what) {
    $d = (float)($ordL[$id]['contractor_total'] ?? 0) - (float)($ordG[$id]['contractor_total'] ?? 0);
    echo "CHANGED #{$id} contractor " . $signed($d) . ' events ' . implode(',', array_map(static fn($e) => (string)$e['id'], $byOrder[$id] ?? [])) . "\n";
}
echo 'DRIFT live=' . $L . ' golden=' . $G . ' orders_changed=' . count($changed) . ' new_events=' . count($events) . "\n";
echo 'report: ' . $out . "\n";
exit(0);
