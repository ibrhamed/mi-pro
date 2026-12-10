<?php
declare(strict_types=1);

/**
 * MI PRO — catalog «الحالة» between the 2021 and 2026 contracts (2026-12-10): the /catalog status filter, its counts, the
 * «كود 2021» / «الحالة» columns and the CSV export query. Read-only; needs only a contract_items table (copy of mi_pro's).
 * Usage: MIPRO_DB_NAME=mipro_wt_catalog php tests/team/catalog_status.php
 */

$root = dirname(__DIR__, 2);
$dbEnv = (string)getenv('MIPRO_DB_NAME');
if (preg_match('/^mipro_(test|wt)_[a-z0-9_]+$/', $dbEnv) !== 1) {
    fwrite(STDERR, "ABORT: set MIPRO_DB_NAME to a mipro_test_* / mipro_wt_* database (got '" . ($dbEnv !== '' ? $dbEnv : '?') . "').\n");
    exit(2);
}

require_once $root . '/src/bootstrap.php';

use MiPro\CatalogRepository;
use MiPro\Database;

$config = require $root . '/config/config.php';
if ((string)$config['db']['name'] !== $dbEnv) {
    fwrite(STDERR, "ABORT: config DB '{$config['db']['name']}' is not MIPRO_DB_NAME '{$dbEnv}'.\n");
    exit(2);
}
$pdo = Database::connect($config['db']);
$repo = new CatalogRepository($pdo);

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$active = (int)$pdo->query('SELECT COUNT(*) FROM contract_items WHERE is_active = 1')->fetchColumn();
$counts = $repo->catalogStatusCounts();
check(array_keys($counts) === array_keys(CatalogRepository::CATALOG_STATUSES) && array_sum($counts) === $active,
    "C-1 the 4 statuses split every active item once (" . json_encode($counts) . " = {$active})");

$all = $pdo->query('SELECT * FROM contract_items WHERE is_active = 1')->fetchAll();
$byRow = array_fill_keys(array_keys(CatalogRepository::CATALOG_STATUSES), 0);
foreach ($all as $r) {
    $byRow[CatalogRepository::catalogStatus($r)]++;
}
check($byRow === $counts, 'C-2 the row badge (catalogStatus) and the SQL filter agree on every item');

$cancelled = $repo->listFiltered('', '', 'cancelled');
$flagged = (int)$pdo->query('SELECT COUNT(*) FROM contract_items WHERE is_active = 1 AND cancelled_in_2026 = 1')->fetchColumn();
check(count($cancelled) === $flagged && $flagged > 0 && array_filter($cancelled, static fn($r) => (int)$r['cancelled_in_2026'] !== 1) === [],
    "C-3 «ملغي في 2026» = exactly the items flagged cancelled_in_2026 ({$flagged})");

$new = $repo->listFiltered('', '', 'new2026');
check(array_filter($new, static fn($r) => trim((string)($r['code_2021'] ?? '')) !== '' || str_starts_with((string)$r['item_code'], '21/')) === [],
    'C-4 «جديد في 2026» has no 2021 code and no «21/» row');

$page = $repo->listPaginated('', '', 1, 50, 'cancelled');
check($page['total'] === $flagged && count($page['items']) === min(50, $flagged), 'C-5 the page list takes the status filter (total and rows)');

$bogus = $repo->listPaginated('', '', 1, 50, 'drop table');
check($bogus['total'] === $active, 'C-6 an unknown status is ignored (whole active catalog)');

$x = $repo->listFiltered('309010515', '', '');
check(count($x) >= 1 && in_array('308010515', array_column($x, 'item_code'), true), 'C-7 a 2021 code still finds its 2026 item (309010515 → 308010515)');

$c = $repo->catalogStatusCounts('309010515', '');
check(array_sum($c) === count($x), 'C-8 the status counts follow the search');

$withPrice21 = array_filter($repo->listFiltered('', '', 'new2026'), static fn($r) => $r['price_2021'] !== null);
check($withPrice21 === [], 'C-9 no «جديد في 2026» item carries a 2021 price (blank stays blank)');

echo "ALL PASS\n";
