<?php
declare(strict_types=1);

/**
 * MI PRO — pre-flight of tests\run_tests.ps1 (plan docs\PLAN_cycle_time_2026-12-12_pro.md item 5): every file from
 * outside the code that a run depends on is there, and every pinned one carries its recorded SHA-256. A missing
 * reference file stops the run in seconds instead of after ~40 minutes.
 *
 * Read only: nothing is written, no database is changed (one SELECT on mipro_golden, when it exists).
 *
 * Usage: php tests/preflight.php [--root=<checkout>] [--extra=<json>]
 *   --root   check another checkout's storage / config (default: this one)
 *   --extra  more entries for one run (tests\team\q_preflight.php): [{"path":..,"sha":..,"level":"required|warn","why":..}]
 * Exit 0 = every required item is OK (warnings allowed), 1 = stop.
 *
 * A new external path or a new SHA-256 constant in a suite / a pending migration that is not listed here is reported as
 * «PREFLIGHT WARN: not listed» — add it to $refs below.
 */

$started = microtime(true);
$root = dirname(__DIR__);
$extra = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--root=')) {
        $root = rtrim(substr($a, 7), '/\\');
    } elseif (str_starts_with($a, '--extra=')) {
        $extra = substr($a, 8);
    } else {
        fwrite(STDERR, "Usage: php tests/preflight.php [--root=<checkout>] [--extra=<json>]\n");
        exit(2);
    }
}

$fails = 0;
$warns = 0;
$count = 0;
$say = static function (string $level, string $msg) use (&$fails, &$warns): void {
    if ($level === 'MISSING') {
        $fails++;
    } elseif ($level === 'WARN') {
        $warns++;
    }
    echo "PREFLIGHT {$level}: {$msg}\n";
};
// one item: 'required' stops the run, 'warn' only reports (the run has a fallback or skips that check)
// $lf: hashed with CRLF -> LF, the way its reader hashes it (migration 083; a CRLF checkout is the same file)
$need = static function (string $path, ?string $sha, string $why, string $level = 'required', bool $lf = false) use (&$count, $say): bool {
    $count++;
    $bad = $level === 'required' ? 'MISSING' : 'WARN';
    if (!is_file($path)) {
        $say($bad, "{$path} is not there ({$why})");
        return false;
    }
    if ($sha !== null) {
        $have = $lf ? hash('sha256', str_replace("\r\n", "\n", (string)file_get_contents($path))) : (string)hash_file('sha256', $path);
        if ($have !== strtolower($sha)) {
            $say($bad, "{$path} SHA-256 {$have} is not the recorded {$sha} ({$why})");
            return false;
        }
    }
    return true;
};
// several copies of one file, any one with the recorded SHA-256 will do
$needAny = static function (array $paths, string $sha, string $why, string $level = 'required') use (&$count, $say): void {
    $count++;
    foreach ($paths as $p) {
        if (is_file($p) && hash_file('sha256', $p) === $sha) {
            return;
        }
    }
    $say($level === 'required' ? 'MISSING' : 'WARN', 'no copy with SHA-256 ' . $sha . ' at ' . implode(' | ', $paths) . " ({$why})");
};

// ------------------------------------------------------------------------------------------------ 1. tools and config
$php = 'C:\\laragon\\bin\\php\\php-8.3.37-Win32-vs16-x64\\php.exe';
$mysqlBin = 'C:\\laragon\\bin\\mysql\\mysql-8.4.3-winx64\\bin';
$python = 'C:\\Users\\ibrha\\AppData\\Local\\Programs\\Python\\Python312\\python.exe';
$apache = 'C:\\laragon\\etc\\apache2\\sites-enabled\\mi-pro.test.conf';
$need($php, null, 'the PHP of the runner');
$need("{$mysqlBin}\\mysql.exe", null, 'MySQL client');
$need("{$mysqlBin}\\mysqldump.exe", null, 'golden clone');
$need($apache, null, 'the suite asserts the Laragon vhost');
$need("{$root}\\config\\config.php", null, 'not in git: copy it from D:\\mi-pro\\config');
$need("{$root}\\storage\\reports\\daily_brief_latest.json", null, 'engineering suite U; not in git: copy it from D:\\mi-pro\\storage\\reports');
$need('C:\\Program Files\\Tesseract-OCR\\tesseract.exe', null, 'image OCR fallback', 'warn');
if ($need($python, null, 'the suite runs scripts\\extract_pdf.py with it')) {
    $out = [];
    $code = 0;
    exec(escapeshellarg($python) . ' -c "import fitz, PIL, numpy" 2>&1', $out, $code);
    if ($code !== 0) {
        $say('MISSING', "{$python} cannot import fitz / PIL / numpy: " . implode(' ', array_slice($out, -2)));
    }
}

// ------------------------------------------------------------------------------------------------ 2. database dumps
// read from the runner itself, so there is one copy of each path and SHA-256
$runner = (string)file_get_contents(__DIR__ . '/run_tests.ps1');
if (preg_match("/\\\$preApplyDump\s*=\s*Join-Path \\\$root '([^']+)'/", $runner, $m1) && preg_match("/\\\$preApplySha256\s*=\s*'([0-9a-f]{64})'/", $runner, $m2)) {
    $need("{$root}\\{$m1[1]}", $m2[1], 'run_tests step 2c (pre-apply dry runs)');
} else {
    $say('MISSING', 'cannot read $preApplyDump / $preApplySha256 from tests\\run_tests.ps1');
}
if (preg_match('/^\$notYetLive\s*=\s*@\(\s*\'/m', $runner) === 1) { // step 2e runs only then
    if (preg_match("/\\\$liveStateDump\s*=\s*Join-Path \\\$root '([^']+)'/", $runner, $m1) && preg_match("/\\\$liveStateSha256\s*=\s*'([0-9a-f]{64})'/", $runner, $m2)) {
        $need("{$root}\\{$m1[1]}", $m2[1], 'run_tests step 2e (live-state steps)');
    } else {
        $say('MISSING', 'cannot read $liveStateDump / $liveStateSha256 from tests\\run_tests.ps1');
    }
}
$golden = json_decode((string)@file_get_contents("{$root}\\tests\\golden\\golden.json"), true);
if (is_array($golden) && isset($golden['golden_dump']['file'], $golden['golden_dump']['sha256'])) {
    $need((string)$golden['golden_dump']['file'], (string)$golden['golden_dump']['sha256'], 'the recorded golden dump (mipro_golden is reloaded from it)');
} else {
    $say('MISSING', 'tests\\golden\\golden.json has no golden_dump');
}

// ------------------------------------------------------------------------------------------------ 3. reference files
$vault = 'D:\\HORUS ACOS\\HORUS_ASSETS_VAULT\\02_CONTRACT_PRICES_BOQ\\contract-sources\\';
$csv = 'C:\\Users\\ibrha\\OneDrive\\horus-maqawelona-fresh\\csv_export\\';
$raw = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\لتجهيز المعاملات\\252065378';
$uds = 'Alsahly_SEC_Bot_BACKUP_20260826\\horus_status_fix\\references\\knowledge_2026_08_23\\UDSMtrlMnl2026D.xlsx';
$refs = [ // [path, sha256 or null, why, level]
    [$vault . '2021_عقد الكهرباء.xlsx', '7017f65bd0cad641488de60793b6fdeba09d5ff0709205436e1775a458d50df8', 'BM-3, migrations 006/008/037/038/064', 'required'],
    [$vault . '2026_حساب كميات عقد 2026 النهائي.xlsx', 'ea083baae6dd279860fed8b9a952d65647f1b7b6a0d884aa9789eaf05db02d73', 'migrations 038/061/064/075', 'required'],
    [$vault . 'حساب كميات 2027.xlsx', '41e5003dd0a7aeb97474e25134f76d332860a29b89b59fa8fe67bca03d680dba', 'migration 038', 'required'],
    [$csv . 'PriceList212.csv', '3866beea46b65d43f4c5154abd307ec01fa608d89a799b298f507a31fcc8485a', 'BM-3, migrations 037/038', 'required'],
    [$csv . 'Cnslt26.csv', '3aeaf9b71c2144c94368ccb3ebbbf5102bf92c716442da84e5564658f055e0c1', 'migration 038', 'required'],
    ['D:\\Deskt\\mq-whsource\\data\\uds_cancelled_items.json', 'a57c4cc11d2048826e96ba2f0f763094f94bb4063b5e140f8a872fc86474caa0', 'migration 061, team prices', 'required'],
    [$vault . '2021_الملحق التفصيلي لشرح بنود العقد الموحد.xlsx', null, 'team prices T2 (skipped without it)', 'warn'],
    [$raw . '\\252065378 مقايسة uds.xlsx', null, 'engineering + acceptance (real UDS file)', 'required'],
    [$raw . '\\نتائج المختبر 252065378    460 (2).pdf', null, 'engineering (lab certificate reading)', 'required'],
    [$raw . '\\252065378 x.jpeg', null, 'engineering (YSMS screen reading)', 'required'],
    [$raw . '\\252065378.jpeg', null, 'engineering (warehouse screen reading)', 'required'],
    ["{$root}\\docs\\data\\owner_integration_pack_2026-12-11.json", 'a8988da7c04a95ab7741c394c92768fe8bf5410db25349ec44e5e315027ed2a3', 'team b35_pack (line endings count)', 'required'],
];
foreach ($refs as [$p, $sha, $why, $level]) {
    $need($p, $sha, $why, $level);
}
$need("{$root}\\database\\migrations\\data\\083_region_prices_v3.csv", 'f4e3c6ff28da21cb6896263f21f46f035eb4ead096b99c59296409487b92ea4b', 'migration 083', 'required', true);
$needAny(['D:\\HORUS ACOS\\Contracts.xlsx', 'D:\\مجلد التنزيلات\\38833FF26BA1D.UnigramPreview_g9c9v27vpyspw!App\\Contracts.xlsx'],
    '3a56b3b5221184dc23b65ecb771432a6d77b3157446a02b1aee6d379ea675868', 'migration 077');
$needAny(['G:\\ملفاتي\\' . $uds, 'G:\\My Drive\\' . $uds,
    'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\مجمع ارشادات وشروحات نظام العقد الموحد\\02_الأعمال_والمواد_والأسعار\\UDSMtrlMnl2026D.xlsx'],
    'd1f95a6f2db6e5fecfc0ccb15771f2c0dc141dd66b3d2d780988f30595fa9b20', 'migration 061 (falls back to the JSON)', 'warn');
if ($extra !== null) {
    foreach ((array)json_decode((string)@file_get_contents($extra), true) as $e) {
        $need((string)$e['path'], $e['sha'] ?? null, (string)($e['why'] ?? 'extra'), (string)($e['level'] ?? 'required'));
    }
}

// ------------------------------------------------------------------------------------------------ 4. attachments
// uploads is not in git. Documents #6 (#46 drawing, migration 082) and #173 (#172, migration 079) are read by steps the
// runner first-applies; the other active documents of the snapshot only warn.
if (!is_dir("{$root}\\storage\\uploads")) {
    $say('WARN', "{$root}\\storage\\uploads is not there (attachments folder)");
}
$sql = 'SELECT id, work_order_id, stored_name FROM wo_documents WHERE deleted_at IS NULL ORDER BY id';
$rows = [];
$code = 1;
exec('"' . $mysqlBin . '\\mysql.exe" -u ' . (getenv('MIPRO_DB_USER') ?: 'root') . (getenv('MIPRO_DB_PASS') ? ' -p' . escapeshellarg((string)getenv('MIPRO_DB_PASS')) : '')
    . ' -N -B -e "' . $sql . '" mipro_golden 2>&1', $rows, $code);
if ($code !== 0) {
    $alive = [];
    exec('"' . $mysqlBin . '\\mysql.exe" -u ' . (getenv('MIPRO_DB_USER') ?: 'root') . (getenv('MIPRO_DB_PASS') ? ' -p' . escapeshellarg((string)getenv('MIPRO_DB_PASS')) : '') . ' -N -B -e "SELECT 1" 2>&1', $alive, $aliveCode);
    if ($aliveCode !== 0) {
        $say('MISSING', 'MySQL does not answer: ' . implode(' ', array_slice($alive, -2)));
    } else {
        $say('WARN', 'mipro_golden not readable (the runner reloads it); attachments not checked');
    }
} else {
    $gone = [];
    foreach ($rows as $line) {
        [$id, $wo, $name] = array_pad(explode("\t", trim($line)), 3, '');
        $count++;
        if (!is_file("{$root}\\storage\\uploads\\wo_{$wo}\\{$name}")) {
            if ($id === '6' || $id === '173') {
                $say('MISSING', "attachment #{$id} of order #{$wo} (storage\\uploads\\wo_{$wo}\\{$name}) is not there");
            } else {
                $gone[] = "#{$id}";
            }
        }
    }
    if ($gone !== []) {
        $say('WARN', count($gone) . ' active attachment(s) of the snapshot missing in storage\\uploads: ' . implode(' ', array_slice($gone, 0, 15)));
    }
}

// ------------------------------------------------------------------------------------------------ 5. G-2 inputs (SKIP, not a failure)
$count++;
if ((glob('G:/My Drive/HORUS ACOS  MAQAWELONA/tests/golden/*.json') ?: []) === []) {
    $say('WARN', 'no golden packages in G:\\My Drive\\HORUS ACOS  MAQAWELONA\\tests\\golden (G-2 prints SKIP without them)');
}
$need("{$root}\\docs\\reviewer\\team\\held_out_proposed.csv", null, 'G-2 held-out list, not in git (G-2 prints SKIP without it)', 'warn');

// ------------------------------------------------------------------------------------------------ 6. not listed above?
$norm = static fn(string $p): string => mb_strtolower(rtrim(str_replace(['\\\\', '\\'], '/', $p), '/'), 'UTF-8');
$me = (string)file_get_contents(__FILE__);
$listed = array_map($norm, array_merge(array_column($refs, 0), [$php, $python, $apache, $raw, $vault,
    'D:\\HORUS ACOS\\Contracts.xlsx', 'D:\\مجلد التنزيلات\\38833FF26BA1D.UnigramPreview_g9c9v27vpyspw!App\\Contracts.xlsx',
    'G:\\ملفاتي\\' . $uds, 'G:\\My Drive\\' . $uds,
    'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\مجمع ارشادات وشروحات نظام العقد الموحد\\02_الأعمال_والمواد_والأسعار\\UDSMtrlMnl2026D.xlsx']));
$scan = [__DIR__ . '/EngineeringTestSuite.php', __DIR__ . '/AcceptanceTestSuite.php'];
preg_match_all("/'(database\\\\[^'\s]+\.php)/", $runner, $steps);
foreach (array_unique($steps[1]) as $s) {
    $scan[] = dirname(__DIR__) . '/' . str_replace('\\', '/', $s);
}
$unlisted = [];
foreach ($scan as $f) {
    $src = (string)@file_get_contents($f);
    preg_match_all("/'([A-Za-z]:(?:\\\\\\\\|\/)[^']*)'/u", $src, $paths);
    foreach ($paths[1] as $p) {
        if (str_ends_with($p, 'Users/')) { // a text the UI must not show, not a file
            continue;
        }
        if (!in_array($norm($p), $listed, true)) {
            $unlisted[basename($f) . ': ' . $p] = true;
        }
    }
    preg_match_all("/const\s+M\d+_[A-Z0-9_]*SHA[0-9A-Z_]*\s*=\s*'([0-9a-f]{64})'/", $src, $shas);
    foreach ($shas[1] as $sha) {
        if (!str_contains($me, $sha) && !in_array($sha, ['4ed2118bbf3c640459a7523ba38e8fd6d9bc7b62994d57e1674058f27122e8b5', // 082: the drawing of #46 (document #6)
            '437620c202523d65b0d9d8ea444f54e17f679f25e56101d8da6114323edcfdd6'], true)) {                                   // 083: the owner's html, only its CSV is read
            $unlisted[basename($f) . ": SHA-256 {$sha}"] = true;
        }
    }
}
foreach (array_keys($unlisted) as $u) {
    $say('WARN', "not listed in tests\\preflight.php — {$u}");
}

printf("PREFLIGHT %s: %d item(s), %d missing, %d warning(s), %.1f s\n", $fails === 0 ? 'PASS' : 'STOP', $count, $fails, $warns, microtime(true) - $started);
exit($fails === 0 ? 0 : 1);
