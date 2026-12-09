<?php
declare(strict_types=1);

/**
 * MI PRO — team suite «قواعد المحرك» (rules engine): stageable tier C, the as-built source of 304 / 305 (ADR-154 / ADR-020,
 * rules V-48 / V-49), the equipment questions on 802 / 804.
 * Standalone: php tests/team/rules.php with MIPRO_DB_NAME=mipro_test_<x> (any other DB is refused). Writes nothing it
 * does not roll back. Prints PASS / FAIL lines; exit 1 on any failure.
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if (!str_starts_with($dbName, 'mipro_test_')) {
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\BoqPreparationService;
use MiPro\Database;

$config = require (is_file($root . '/config/config.php') ? $root . '/config/config.php' : $root . '/config/config.example.php');
$pdo = Database::connect($config['db']);
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
    fwrite(STDERR, "ABORT: connected to another database.\n");
    exit(2);
}

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};

// ---------------------------------------------------------------------------------------------------------------------
// R-1 stageable(): a tier-C card is never auto-staged (golden exam: S-04 historical cards on 21 of 23 orders), except a
//     rule that keeps its staging on purpose (P2 on 402 / 430 / 441 / 460: rule_id set, not suggest_only)
// ---------------------------------------------------------------------------------------------------------------------
$card = static fn(string $code, string $tier, array $extra = []): array => $extra + ['item_code' => $code, 'quantity' => 1.0, 'confidence_tier' => $tier,
    'suggest_only' => false, 'link_unconfirmed' => false, 'rule_id' => null];
$stage = array_column(BoqPreparationService::stageable([
    $card('307030001', 'C'),                                            // S-04 historical learning
    $card('501010005', 'C'),
    $card('309010515', 'C', ['rule_id' => 'P2']),                       // P2 permits read from the documents (stageable rule)
    $card('307010005', 'C', ['rule_id' => 'L1', 'suggest_only' => true]), // derived rule: suggestion only
    $card('304010102', 'B'),
    $card('301010107', 'A'),
    $card('305020405', 'B', ['quantity' => 0.0]),
]), 'item_code');
$check($stage === ['309010515', '304010102', '301010107'],
    'R-1 stageable: tier C (S-04) never staged, P2 (rule_id, not suggest_only) still staged, tiers A / B staged, blank never (' . json_encode($stage) . ')');

echo $fails === 0 ? "ALL PASS (rules)\n" : "FAILED: {$fails}\n";
exit($fails === 0 ? 0 : 1);
