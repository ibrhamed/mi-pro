<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 item 4: the 23-stage closure matrix (spec §5.4) on /dashboard — ONE partial
 * (templates/partials/engine_stages_card.php) for /contracts?tab=calc and /dashboard, labelled with its source, read only,
 * in no counter.
 *  S1 engineStages() = 23 = the pack's engine_stages (same file as before)
 *  S2 the card markup lives in the partial only; both pages require it (no copy)
 *  S3 the source label: «مرجع سجل HORUS — ملف المالك v3، قراءة بس» for the owner (canSeeTech), «مرجع ملف المالك — قراءة بس»
 *     for an employee; no form / link that writes
 *  S4 DashboardController passes engineStages; no counter (DashboardRepository, RulesEngine, /today) reads it
 *  S6 (owner's rule «اخفي الباك إند عن المستخدم») the card rendered for an employee (engineer) has 0 «HORUS» and no v3 file
 *     name; rendered for the owner (admin) it has both (the label + «تفاصيل فنية»)
 *  S5 (review LOW) the parsed stages are cached by the v3 file's mtime + size: the 2nd call reads the cache without decoding
 *     the 471 KB file; the cache dir is git-ignored (a throw-away temp dir here)
 * Static + the reference file, no DB.
 * Usage: php tests/team/b35_stages.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\ContractsHubRepository as Hub;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$pack = json_decode((string)file_get_contents($root . '/docs/data/owner_integration_pack_2026-12-11.json'), true);
$st = (new ReflectionClass(Hub::class))->newInstanceWithoutConstructor()->engineStages(); // reads the v3 file only (no PDO)
$check(count($st) === 23 && array_column($st, 'engine') === array_column($pack['engine_stages'], 'engine')
    && array_column($st, 'count') === array_map('intval', array_column($pack['engine_stages'], 'count')), 'S1 23 stages = the pack (engine / count)');
$part = (string)file_get_contents($root . '/templates/partials/engine_stages_card.php');
$hub = (string)file_get_contents($root . '/templates/contracts/index.php');
$dash = (string)file_get_contents($root . '/templates/dashboard/index.php');
$req = "require __DIR__ . '/../partials/engine_stages_card.php';";
$check(str_contains($part, 'id="hub-engine-stages"') && !str_contains($hub, 'id="hub-engine-stages"') && !str_contains($dash, 'id="hub-engine-stages"')
    && str_contains($hub, $req) && str_contains($dash, $req), 'S2 one partial, required by the calc tab and the dashboard (no copied markup)');
$check(str_contains($part, 'مرجع سجل HORUS — ملف المالك v3، قراءة بس') && str_contains($part, 'مرجع ملف المالك — قراءة بس') && !preg_match('#<form|method="post"|href=#i', $part),
    'S3 the source label is on the card, nothing on it writes or links out');
$ctl = (string)file_get_contents($root . '/src/Http/DashboardController.php');
$readers = [];
foreach (['src/DashboardRepository.php', 'src/RulesEngine.php', 'src/RadarService.php', 'templates/today/index.php'] as $f) {
    if (preg_match('/engineStages|engine_stages/', (string)file_get_contents($root . '/' . $f)) === 1) {
        $readers[] = $f;
    }
}
$check(preg_match("/'engineStages'\s*=>\s*\(new \\\\MiPro\\\\ContractsHubRepository\(\\\$pdo\)\)->engineStages\(\)/", $ctl) === 1 && $readers === [],
    'S4 /dashboard gets engineStages from the hub; no counter / blocker / «عملي اليوم» reads it (' . json_encode($readers) . ')');

$tmpDir = sys_get_temp_dir() . '/mipro_b35_stages_' . getmypid() . '_' . bin2hex(random_bytes(3));
$regs = new ReflectionProperty(Hub::class, 'ownerRegisters');
$regs->setValue(null, null);
$first = Hub::cachedEngineStages($tmpDir);
$files = glob($tmpDir . '/engine_stages_*.json') ?: [];
$stat = stat($root . '/' . Hub::OWNER_REGISTERS_FILE);
$regs->setValue(null, null); // a new request: nothing parsed yet
$second = Hub::cachedEngineStages($tmpDir);
$check($first === $st && $second === $st && count($files) === 1
    && basename($files[0]) === 'engine_stages_' . $stat['mtime'] . '_' . $stat['size'] . '.json'
    && $regs->getValue() === null && in_array('storage/cache/', array_map('trim', file($root . '/.gitignore')), true)
    && str_contains((string)file_get_contents($root . '/src/ContractsHubRepository.php'), "return self::cachedEngineStages();"),
    'S5 cached by mtime + size: 2nd call = same 23 stages without decoding the v3 file; storage/cache/ is git-ignored');

$render = static function (string $role) use ($root, $st): string {
    $_SESSION['user'] = ['id' => 1, 'name' => 't', 'username' => 't', 'role' => $role];
    $engineStages = $st;
    ob_start();
    require $root . '/templates/partials/engine_stages_card.php';
    return (string)ob_get_clean();
};
$emp = $render('engineer');
$own = $render('admin');
unset($_SESSION['user']);
$check(substr_count($emp, 'HORUS') === 0 && !str_contains($emp, 'v3') && !str_contains($emp, Hub::OWNER_REGISTERS_FILE) && str_contains($emp, 'مرجع ملف المالك — قراءة بس')
    && substr_count($own, 'HORUS') >= 2 && str_contains($own, 'مرجع سجل HORUS — ملف المالك v3، قراءة بس') && str_contains($own, Hub::OWNER_REGISTERS_FILE),
    'S6 employee card: 0 «HORUS» (got ' . substr_count($emp, 'HORUS') . '), no v3 file; owner card: HORUS + the file (got ' . substr_count($own, 'HORUS') . ')');

echo $fails === 0 ? "ALL B35 STAGES CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
