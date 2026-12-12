<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 item 0 (docs/design_b35_integration_spec_2026-12-11.md): the owner's integration pack is stored once,
 * byte for byte, and equals what MI PRO already keeps (no mipro_* table, nothing loaded).
 *  K1 docs/data/owner_integration_pack_2026-12-11.json sha256 = the owner's mipro_integration_pack.json (a8988da7…)
 *  K2 scripts/check_integration_pack.php on this DB (SELECT only): 0 differences (schedule_c = 083 CSV = ref_region_prices,
 *     جدة = contract_items, regions / stages / stations / order types / qty rules = the existing files and the engine)
 *  K3 no CREATE TABLE mipro_* anywhere in src / database / scripts
 * Usage: MIPRO_DB_NAME=mipro_test_b35m php tests/team/b35_pack.php
 */

$root = dirname(__DIR__, 2);
$php = PHP_BINARY;
$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$db = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($db, 'mipro_test')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test* database.\n");
    exit(2);
}

$sha = hash_file('sha256', $root . '/docs/data/owner_integration_pack_2026-12-11.json');
$check($sha === 'a8988da7c04a95ab7741c394c92768fe8bf5410db25349ec44e5e315027ed2a3', "K1 the stored pack = the owner's file ({$sha})");
$out = [];
exec(escapeshellarg($php) . ' ' . escapeshellarg($root . '/scripts/check_integration_pack.php') . ' --db=' . escapeshellarg($db) . ' 2>&1', $out, $rc);
$last = (string)end($out);
$check($rc === 0 && $last === 'PACK_CHECK diffs=0', "K2 the pack check on {$db}: {$last} (exit {$rc})");
$hits = [];
foreach (['src', 'database', 'scripts'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (preg_match('/\.(php|sql)$/', (string)$f) && preg_match('/CREATE TABLE[^;]*\bmipro_(order_types|trench_rules|official_lists|schedule_c)\b/i', (string)file_get_contents((string)$f))) {
            $hits[] = (string)$f;
        }
    }
}
$check($hits === [], 'K3 no mipro_* table is created (لا تكرار): ' . json_encode($hits));

echo $fails === 0 ? "ALL B35 PACK CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
