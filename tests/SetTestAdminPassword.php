<?php
declare(strict_types=1);

// Test fixture: give the CLONE's admin account the password the suites sign in with. Never runs on a live database.
// Usage: php tests/SetTestAdminPassword.php <mipro_test...>
$db = (string)($argv[1] ?? '');
// two checks, both before any write: the name (anchored, so no «mi_pro», no DSN injection) and what the server
// says the connection is actually on
$isTestDb = static fn(string $name): bool => preg_match('/\Amipro_test[a-z0-9_]*\z/', $name) === 1;
if (!$isTestDb($db)) {
    fwrite(STDERR, "Refused: '{$db}' is not a mipro_test database.\n");
    exit(1);
}
$pdo = new PDO('mysql:host=' . (getenv('MIPRO_DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('MIPRO_DB_PORT') ?: '3306') . ";dbname={$db};charset=utf8mb4",
    getenv('MIPRO_DB_USER') ?: 'root', getenv('MIPRO_DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$actual = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if (!$isTestDb(strtolower($actual))) {
    fwrite(STDERR, "Refused: the connection is on '{$actual}', not a mipro_test database.\n");
    exit(1);
}
// a lock the live site held when it was copied must not lock the suites out
if ($pdo->query("SHOW TABLES LIKE 'login_throttle'")->fetch()) {
    $pdo->exec('DELETE FROM login_throttle');
}
$stmt = $pdo->prepare("UPDATE users SET password_hash = :h, must_change_password = 0 WHERE username = 'admin'");
$stmt->execute([':h' => password_hash('admin123', PASSWORD_BCRYPT)]);
echo "Test admin password set on {$db} ({$stmt->rowCount()} row)\n";
