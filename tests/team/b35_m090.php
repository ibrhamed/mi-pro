<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35, migration 090 (wo_trench_rows.paver_source / paver_confirmed_by / paver_confirmed_at) on a PRIVATE
 * copy without the columns (it changes the schema of that copy):
 *  M1 --dry-run (the default) adds no column and writes nothing
 *  M2 --apply adds the 3 columns; backfill: the old note mark → user, the readers' rows → reader, owner_doc paver rows →
 *     template, the rest NULL; every notes text, BOQ line and order total unchanged; one audit event
 *  M3 a second --apply / --dry-run: state=already, no new event, nothing changes (idempotent)
 *  M4 database/schema.sql carries the same 3 columns
 * Usage: MIPRO_B35_M090=1 MIPRO_DB_NAME=mipro_test_<copy> php tests/team/b35_m090.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\TrenchCalcEngine as T;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$schema = (string)file_get_contents($root . '/database/schema.sql');
$check(str_contains($schema, "paver_source    ENUM('reader','drawing','template','user') NULL") && str_contains($schema, 'paver_confirmed_by INT')
    && str_contains($schema, 'paver_confirmed_at DATETIME'), 'M4 schema.sql carries paver_source / paver_confirmed_by / paver_confirmed_at');

$db = (string)getenv('MIPRO_DB_NAME');
if (getenv('MIPRO_B35_M090') !== '1' || preg_match('/\Amipro_test_[a-z0-9_]+\z/', $db) !== 1) {
    echo "SKIP: M1-M3 need MIPRO_B35_M090=1 and MIPRO_DB_NAME = a private mipro_test_<copy> without migration 090\n";
    echo $fails === 0 ? "ALL B35 M090 CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
    exit($fails === 0 ? 0 : 1);
}
$pdo = new PDO('mysql:host=127.0.0.1;dbname=' . $db . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('SET SESSION group_concat_max_len = 1073741824');
$hasCols = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wo_trench_rows' AND COLUMN_NAME IN ('paver_source', 'paver_confirmed_by', 'paver_confirmed_at')")->fetchColumn();
if ($hasCols() !== 0) {
    echo "FAIL: {$db} already has the 090 columns — use a fresh copy\n";
    exit(1);
}
// one row carrying the old note mark (the wip build c6c5e05e), on a reader row of an open order
$wo = (int)$pdo->query("SELECT id FROM work_orders WHERE deleted_at IS NULL AND status <> 'approved' ORDER BY id LIMIT 1")->fetchColumn();
$markNotes = T::AUTO_NOTE_PREFIX . ' (AS) — b35 m090 ' . T::LEGACY_PAVER_NOTE_MARK;
$pdo->prepare("INSERT INTO wo_trench_rows (work_order_id, street_layer, soil_type, mv_cables, length_m, use_paver, notes) VALUES (:wo, 'إسفلتي رئيسي / فرعي', 'عاديه', 4, 10, 1, :n)")
    ->execute([':wo' => $wo, ':n' => $markNotes]);
$markId = (int)$pdo->lastInsertId();
$sig = static fn(): array => [
    (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, IFNULL(notes, ''), use_paver, street_layer) ORDER BY id SEPARATOR '|')) FROM wo_trench_rows")->fetchColumn(),
    (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, contractor_total, consultant_total, status, readiness_score) ORDER BY id SEPARATOR '|')) FROM work_orders")->fetchColumn(),
    (string)$pdo->query("SELECT MD5(GROUP_CONCAT(CONCAT_WS(':', id, item_code, quantity, contractor_line_total) ORDER BY id SEPARATOR '|')) FROM wo_boq_items")->fetchColumn(),
];
$events = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'data.migration_090'")->fetchColumn();
$want = [
    'reader'   => (int)$pdo->query("SELECT COUNT(*) FROM wo_trench_rows WHERE (TRIM(COALESCE(notes, '')) LIKE " . $pdo->quote(T::AUTO_NOTE_PREFIX . '%') . " OR source_ref LIKE 'horus:%') AND id <> {$markId}")->fetchColumn(),
    'template' => (int)$pdo->query("SELECT COUNT(*) FROM wo_trench_rows WHERE source_ref LIKE 'owner_doc:%' AND use_paver = 1")->fetchColumn(),
];
$run = static function (string $mode) use ($root, $db): array {
    $out = [];
    putenv('MIPRO_DB_NAME=' . $db);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/database/migrations/090_trench_paver_source.php') . ' ' . $mode . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};

$s0 = $sig();
[$rc1, $o1] = $run('--dry-run');
$check($rc1 === 0 && $hasCols() === 0 && $events() === 0 && $sig() === $s0 && str_contains($o1, 'state=before columns=planned'),
    'M1 --dry-run: no column, no event, nothing changed (' . strtok($o1, "\n") . ')');

[$rc2, $o2] = $run('--apply');
$by = $pdo->query('SELECT IFNULL(paver_source, \'NULL\') s, COUNT(*) n FROM wo_trench_rows GROUP BY s')->fetchAll(PDO::FETCH_KEY_PAIR);
$markRow = $pdo->query("SELECT * FROM wo_trench_rows WHERE id = {$markId}")->fetch();
$check($rc2 === 0 && $hasCols() === 3 && $events() === 1 && $sig() === $s0 && $markRow['paver_source'] === 'user' && $markRow['notes'] === $markNotes
    && (int)($by['user'] ?? 0) === 1 && (int)($by['reader'] ?? 0) === $want['reader'] && (int)($by['template'] ?? 0) === $want['template']
    && !isset($by['drawing']),
    'M2 --apply: 3 columns, backfill ' . json_encode($by) . ' (want reader ' . $want['reader'] . ', template ' . $want['template'] . ', user 1), notes / BOQ / totals unchanged, 1 event');

[$rc3, $o3] = $run('--apply');
[$rc4, $o4] = $run('--dry-run');
$by2 = $pdo->query('SELECT IFNULL(paver_source, \'NULL\') s, COUNT(*) n FROM wo_trench_rows GROUP BY s')->fetchAll(PDO::FETCH_KEY_PAIR);
$check($rc3 === 0 && $rc4 === 0 && str_contains($o3, 'state=already') && str_contains($o4, 'state=already') && $events() === 1 && $by2 == $by && $sig() === $s0,
    'M3 idempotent: a second --apply / --dry-run = state=already, no event, nothing changes');

echo "backfill on {$db}: " . json_encode($by) . "\n";
echo $fails === 0 ? "ALL B35 M090 CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
