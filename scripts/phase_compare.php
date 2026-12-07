<?php
declare(strict_types=1);

/**
 * Phase 1 step 9 helper for scripts/apply_phase1.ps1 (the one-time live apply runner).
 *
 *  backup [label] — BackupService::createBackup + verifyRestore on the DB in MIPRO_DB_NAME (default mi_pro), logged in
 *             audit_events («backup.phase1_step9», or «backup.before_apply» with the label of a batch — scripts/apply_batch.ps1).
 *             Prints BACKUP_FILE=/BACKUP_SHA256=/VERIFY_OK=/VERIFY_REPORT= lines. Exit 0 only if the restore test passed,
 *             2 if it failed, 1 on error.
 *  warnings <order id> — the order's stored findings (wo_warnings) of the DB in MIPRO_DB_NAME, one «code | severity |
 *             title | message» line each (read-only).
 *  rowcounts <db> — exact COUNT(*) per base table of <db>, one sorted JSON object (read-only; used by the runner's
 *             byte-exact mysqldump + restore check).
 *  compare  — reads two scripts/phase_snapshot.php markdown files (BEFORE / AFTER) and the runner's steps JSON, and
 *             writes the before/after report: every order that changed, summary totals, order 172, each step's exit
 *             code and its own report. Reads files only (no DB). Optional keys of the steps JSON: title (report title),
 *             focus_orders (order ids shown before / after, default [172]), notes (lines of a «ملاحظات» section).
 *
 * Usage: php scripts/phase_compare.php backup [label]
 *        php scripts/phase_compare.php warnings <order id>
 *        php scripts/phase_compare.php rowcounts <db>
 *        php scripts/phase_compare.php compare <before.md> <after.md> <steps.json> <out.md>
 */

$root = dirname(__DIR__);
$cmd = $argv[1] ?? '';

if ($cmd === 'backup') {
    require_once $root . '/src/bootstrap.php';
    $config = require $root . '/config/config.php';
    date_default_timezone_set((string)($config['app']['timezone'] ?? 'Asia/Riyadh'));
    try {
        $pdo = \MiPro\Database::connect($config['db']);
        $adminId = (int)($pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
        $svc = new \MiPro\BackupService($pdo, $config['db'], $root);
        $run = $svc->createBackup($adminId);
        $path = $svc->getBackupPath((string)$run['filename']);
        echo "BACKUP_DB={$config['db']['name']}\n";
        echo "BACKUP_FILE={$path}\n";
        echo "BACKUP_SHA256={$run['sha256']}\n";
        echo "BACKUP_TABLES={$run['tables_count']} BACKUP_BYTES={$run['file_size']}\n";
        $verify = $svc->verifyRestore((int)$run['id']);
        $label = trim((string)($argv[2] ?? ''));
        (new \MiPro\AuditLogger($pdo))->log(null, $label === '' ? 'backup.phase1_step9' : 'backup.before_apply', $adminId, 'admin', null, [
            'backup_id' => $run['id'],
            'filename' => $run['filename'],
            'sha256' => $run['sha256'],
            'restore_ok' => $verify['ok'],
            'db' => $config['db']['name'],
        ], ($label === '' ? 'نسخة احتياطية قبل تطبيق المرحلة 1 (الخطوة 9): ' : 'نسخة احتياطية قبل تطبيق ' . $label . ': ') . $verify['report']);
        echo 'VERIFY_OK=' . ($verify['ok'] ? '1' : '0') . "\n";
        echo 'VERIFY_REPORT=' . $verify['report'] . "\n";
        exit($verify['ok'] ? 0 : 2);
    } catch (Throwable $e) {
        fwrite(STDERR, 'BACKUP ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($cmd === 'warnings') {
    // the order's stored findings, read-only (batch report: the actual warnings of an order after the run)
    $oid = (int)($argv[2] ?? 0);
    require_once $root . '/src/bootstrap.php';
    $config = require $root . '/config/config.php';
    try {
        $pdo = \MiPro\Database::connect($config['db']);
        $st = $pdo->prepare("SELECT rule_code, severity, title, message FROM wo_warnings WHERE work_order_id = :id ORDER BY FIELD(severity, 'error', 'warning', 'info'), rule_code");
        $st->execute([':id' => $oid]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $w) {
            echo 'WARNING_ROW=' . implode(' | ', array_map(static fn($v): string => str_replace(['|', "\n", "\r"], ['/', ' ', ' '], (string)$v), $w)) . "\n";
        }
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'WARNINGS ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($cmd === 'rowcounts') {
    // exact COUNT(*) of every base table of <db> (read-only), as one JSON object sorted by table name
    $db = (string)($argv[2] ?? '');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $db)) {
        fwrite(STDERR, "Usage: php scripts/phase_compare.php rowcounts <db>\n");
        exit(1);
    }
    $config = require $root . '/config/config.php';
    $c = $config['db'];
    try {
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $db, $c['charset']), $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
        $counts = [];
        foreach ($tables as $t) {
            $counts[(string)$t] = (int)$pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', (string)$t) . '`')->fetchColumn();
        }
        ksort($counts, SORT_STRING);
        echo json_encode((object)$counts, JSON_UNESCAPED_UNICODE) . "\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ROWCOUNTS ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($cmd !== 'compare' || count($argv) < 6) {
    fwrite(STDERR, "Usage: php scripts/phase_compare.php backup\n       php scripts/phase_compare.php rowcounts <db>\n       php scripts/phase_compare.php compare <before.md> <after.md> <steps.json> <out.md>\n");
    exit(1);
}
[, , $beforeFile, $afterFile, $stepsFile, $outFile] = $argv;

/**
 * Parses a phase_snapshot.php table into rows keyed by order id.
 * @return array{rows: array<int, array<string, mixed>>, db: string, time: string, summary: string}
 */
$parse = static function (string $file): array {
    $text = @file_get_contents($file);
    if ($text === false) {
        fwrite(STDERR, "Cannot read snapshot {$file}\n");
        exit(1);
    }
    $out = ['rows' => [], 'db' => '?', 'time' => '?', 'summary' => ''];
    foreach (preg_split('/\R/u', $text) as $line) {
        if (preg_match('/^- الوقت: (.+?) — قاعدة `([^`]+)`/u', $line, $m)) {
            $out['time'] = $m[1];
            $out['db'] = $m[2];
        }
        if (str_starts_with($line, '**الملخص:**')) {
            $out['summary'] = trim(substr($line, strlen('**الملخص:**')));
        }
        if (!preg_match('/^\|\s*(\d+)\s*\|/', $line)) {
            continue;
        }
        $c = array_map('trim', explode('|', trim(trim($line), '|')));
        if (count($c) < 10) {
            continue;
        }
        // "type / contract / year": split from the right so a type label containing " / " stays whole
        $tcy = explode(' / ', $c[2]);
        $year = array_pop($tcy);
        $contract = array_pop($tcy);
        $olap = $c[3];
        $out['rows'][(int)$c[0]] = [
            'id' => (int)$c[0],
            'wo_number' => $c[1],
            'type' => implode(' / ', $tcy),
            'contract' => (string)$contract,
            'year' => (string)$year,
            'olap' => $olap,
            'olap_state' => str_ends_with($olap, '✓') ? '✓' : (str_starts_with($olap, 'غامض') ? 'غامض' : ($olap === 'غير موجود' ? 'غير موجود' : '✗')),
            'total' => (float)str_replace(',', '', $c[4]),
            'total_txt' => $c[4],
            'errors' => (int)$c[5],
            'unverified' => (int)$c[6],
            'questions' => (int)$c[7],
            'blockers' => (int)trim($c[8], '* '),
            'rules' => $c[9],
            'raw' => '| ' . implode(' | ', $c) . ' |',
        ];
    }
    return $out;
};

$before = $parse($beforeFile);
$after = $parse($afterFile);
$steps = json_decode((string)@file_get_contents($stepsFile), true);
if (!is_array($steps) || !isset($steps['mode'])) {
    fwrite(STDERR, "Cannot read steps JSON {$stepsFile}\n");
    exit(1);
}
$mode = (string)$steps['mode'];

$fmt = static fn(float $v): string => number_format($v, 2);
$arrow = static fn($a, $b): string => (string)$a === (string)$b ? (string)$a : "{$a} → **{$b}**";
$totals = static function (array $rows): array {
    $t = ['orders' => count($rows), 'blockers' => 0, 'errors' => 0, 'unverified' => 0, 'questions' => 0, 'olap_mismatch' => 0, 'd12b' => 0, 'v31' => 0, 'total' => 0.0];
    foreach ($rows as $r) {
        $t['blockers'] += $r['blockers'];
        $t['errors'] += $r['errors'];
        $t['unverified'] += $r['unverified'];
        $t['questions'] += $r['questions'];
        $t['olap_mismatch'] += (int)($r['olap_state'] !== '✓');
        $t['d12b'] += (int)str_contains($r['rules'], 'D-12B');
        $t['v31'] += (int)str_contains($r['rules'], 'V-31');
        $t['total'] += $r['total'];
    }
    return $t;
};
$tb = $totals($before['rows']);
$ta = $totals($after['rows']);

// changed orders: any compared field differs (plus orders present on one side only)
$fields = ['wo_number', 'type', 'contract', 'year', 'olap', 'total_txt', 'errors', 'unverified', 'questions', 'blockers', 'rules'];
$ids = array_unique(array_merge(array_keys($before['rows']), array_keys($after['rows'])));
sort($ids);
$changed = [];
$onlyBefore = [];
$onlyAfter = [];
foreach ($ids as $id) {
    $b = $before['rows'][$id] ?? null;
    $a = $after['rows'][$id] ?? null;
    if ($b === null) {
        $onlyAfter[] = $a;
        continue;
    }
    if ($a === null) {
        $onlyBefore[] = $b;
        continue;
    }
    foreach ($fields as $f) {
        if ((string)$b[$f] !== (string)$a[$f]) {
            $changed[] = [$b, $a];
            break;
        }
    }
}

$title = isset($steps['title']) && is_string($steps['title']) && $steps['title'] !== '' ? $steps['title']
    : ($mode === 'apply' ? 'تطبيق المرحلة 1 (الخطوة 9) على قاعدة البيانات الحقيقية' : 'بروفة المرحلة 1 (الخطوة 9) على نسخة من قاعدة البيانات الحقيقية');
$focus = isset($steps['focus_orders']) && is_array($steps['focus_orders']) && $steps['focus_orders'] !== [] ? array_map('intval', $steps['focus_orders']) : [172];
$L = ['# ' . $title, ''];
$L[] = '- القاعدة: `' . ($steps['db'] ?? $after['db']) . '`' . (in_array($mode, ['rehearsal', 'dryrun'], true) ? ' (نسخة من `' . ($steps['source_db'] ?? 'mi_pro') . '` اتعملت ' . ($steps['cloned_at'] ?? '?') . ')' : '');
$L[] = '- البداية: ' . ($steps['started_at'] ?? '?') . ' — النهاية: ' . ($steps['finished_at'] ?? '?') . ' — النتيجة: **' . ($steps['result'] ?? '?') . '**';
$L[] = isset($steps['steps_source']) && is_string($steps['steps_source']) ? '- ' . $steps['steps_source'] : '- ترتيب الخطوات مقروء من `$pendingSteps` في `tests/run_tests.ps1` (من غير خطوات الاختبار ونسخ `--dry-run`).';
$L[] = '- لقطة قبل: `' . $beforeFile . '` (' . $before['time'] . ') — لقطة بعد: `' . $afterFile . '` (' . $after['time'] . ')';
$L[] = '- السجل الكامل: `' . ($steps['log'] ?? '?') . '`';
if ($mode === 'apply') {
    $bk = $steps['backup'] ?? [];
    $L[] = '- **النسخة الاحتياطية (BackupService):** `' . ($bk['file'] ?? '?') . '` — SHA-256 `' . ($bk['sha256'] ?? '?') . '` — اختبار الاسترجاع: ' . ($bk['verify_report'] ?? '?');
}
if (!empty($steps['dump'])) {
    $dp = $steps['dump'];
    $L[] = '- **نسخة mysqldump (بايت بايت، فيها routines وtriggers):** `' . ($dp['file'] ?? '?') . '` — SHA-256 `' . ($dp['sha256'] ?? '?') . '` — '
        . 'اتسترجعت في `' . ($dp['check_db'] ?? '?') . '` وعدد الصفوف اتقارن جدول جدول: **' . (($dp['ok'] ?? false) ? 'مطابق' : 'غير مطابق') . '** (' . ($dp['detail'] ?? '') . ')';
}
$L[] = '';

$L[] = '## الملخص';
$L[] = '';
$L[] = '| البند | قبل | بعد | الفرق |';
$L[] = '|---|---|---|---|';
$rowsSum = [
    'orders' => 'عدد الأوامر (المقايسات)',
    'blockers' => '**إجمالي الموانع**',
    'errors' => 'أخطاء قواعد',
    'unverified' => 'بنود غير مراجعة',
    'questions' => 'أسئلة مانعة بلا إجابة',
    'olap_mismatch' => 'أوامر مختلفة عن أولاب',
    'd12b' => 'أوامر عليها D-12B',
    'v31' => 'أوامر عليها V-31',
];
foreach ($rowsSum as $k => $label) {
    $d = $ta[$k] - $tb[$k];
    $L[] = "| {$label} | {$tb[$k]} | {$ta[$k]} | " . ($d === 0 ? '0' : sprintf('%+d', $d)) . ' |';
}
$d = $ta['total'] - $tb['total'];
$L[] = '| مجموع إجمالي المقاول | ' . $fmt($tb['total']) . ' | ' . $fmt($ta['total']) . ' | ' . ($d >= 0 ? '+' : '') . $fmt($d) . ' |';
$L[] = '| أوامر اتغيرت | | ' . count($changed) . ' | |';
$L[] = '';
$L[] = '- ملخص اللقطة قبل: ' . ($before['summary'] ?: '—');
$L[] = '- ملخص اللقطة بعد: ' . ($after['summary'] ?: '—');
$L[] = '';

foreach ($focus as $fid) {
    $L[] = '## أمر ' . ($fid === 172 ? '172' : ($before['rows'][$fid]['wo_number'] ?? $after['rows'][$fid]['wo_number'] ?? '') . ' (#' . $fid . ')');
    $L[] = '';
    $L[] = '| | # | رقم الأمر | النظام: نوع / عقد / سنة | أولاب | إجمالي المقاول | أخطاء قواعد | غير مراجع | أسئلة مانعة | **الموانع** | D-12B / V-31 |';
    $L[] = '|---|---|---|---|---|---|---|---|---|---|---|';
    $L[] = '| قبل ' . substr($before['rows'][$fid]['raw'] ?? '| غير موجود |', 1);
    $L[] = '| بعد ' . substr($after['rows'][$fid]['raw'] ?? '| غير موجود |', 1);
    $L[] = '';
}
if (isset($steps['notes']) && is_array($steps['notes']) && $steps['notes'] !== []) {
    $L[] = '## ملاحظات';
    $L[] = '';
    foreach ($steps['notes'] as $note) {
        $L[] = (string)$note;
    }
    $L[] = '';
}

$L[] = '## الخطوات';
$L[] = '';
$L[] = '| # | الخطوة | كود الخروج | الوقت (ث) | سطر النتيجة | تقرير الخطوة |';
$L[] = '|---|---|---|---|---|---|';
foreach (($steps['steps'] ?? []) as $i => $s) {
    $L[] = sprintf('| %d | `%s` | %s | %s | %s | %s |', $i + 1, $s['step'], $s['exit'] ?? '—', $s['seconds'] ?? '—',
        str_replace('|', '/', (string)($s['summary'] ?? '')) ?: '—', ($s['report'] ?? '') !== '' ? '`' . $s['report'] . '`' : 'stdout بس (في السجل)');
}
$L[] = '';

$L[] = '## الأوامر اللي اتغيرت (' . count($changed) . ')';
$L[] = '';
if ($changed === []) {
    $L[] = 'ولا أمر اتغير.';
} else {
    $L[] = '| # | رقم الأمر | النوع | العقد | السنة | أولاب | إجمالي المقاول | أخطاء قواعد | غير مراجع | أسئلة مانعة | **الموانع** | D-12B / V-31 |';
    $L[] = '|---|---|---|---|---|---|---|---|---|---|---|---|';
    foreach ($changed as [$b, $a]) {
        $L[] = sprintf('| %d | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s |', $a['id'], $arrow($b['wo_number'], $a['wo_number']),
            $arrow($b['type'], $a['type']), $arrow($b['contract'], $a['contract']), $arrow($b['year'], $a['year']), $arrow($b['olap_state'], $a['olap_state']),
            $arrow($b['total_txt'], $a['total_txt']), $arrow($b['errors'], $a['errors']), $arrow($b['unverified'], $a['unverified']),
            $arrow($b['questions'], $a['questions']), $arrow($b['blockers'], $a['blockers']), $arrow($b['rules'], $a['rules']));
    }
}
$L[] = '';
foreach (['أوامر في اللقطة قبل بس' => $onlyBefore, 'أوامر في اللقطة بعد بس' => $onlyAfter] as $label => $list) {
    if ($list !== []) {
        $L[] = "## {$label} (" . count($list) . ')';
        $L[] = '';
        foreach ($list as $r) {
            $L[] = '- ' . $r['raw'];
        }
        $L[] = '';
    }
}

if (!is_dir(dirname($outFile))) {
    mkdir(dirname($outFile), 0775, true);
}
file_put_contents($outFile, implode("\n", $L) . "\n");
echo 'written ' . $outFile . ' changed_orders=' . count($changed) . ' blockers ' . $tb['blockers'] . ' -> ' . $ta['blockers']
    . ' olap_mismatch ' . $tb['olap_mismatch'] . ' -> ' . $ta['olap_mismatch'] . "\n";
