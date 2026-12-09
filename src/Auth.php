<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * Authentication + Role-Based Access Control (RBAC — Principle 9).
 */
final class Auth
{
    public const ROLES = [
        'admin'      => 'مدير النظام',
        'rule_owner' => 'مالك سجل القواعد',
        'engineer'   => 'مهندس إعداد المقايسات',
        'reviewer'   => 'مراجع فني',
        'approver'   => 'صاحب صلاحية الاعتماد',
        'finance'    => 'المالية والمستخلصات والتحصيل',
        'viewer'     => 'عرض فقط',   // reads orders; public/index.php refuses every POST of this role
    ];

    /** @var array<string, array<int, string>> */
    private const PERMISSIONS = [
        'orders.view'      => ['admin', 'rule_owner', 'engineer', 'reviewer', 'approver', 'finance', 'viewer'],
        // owner decision G1 «الرفع مسموح، التجهيز لأ»: uploading through /orders/intake (every role but the read-only viewer)
        'documents.upload' => ['admin', 'rule_owner', 'engineer', 'reviewer', 'approver', 'finance'],
        'orders.create'    => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.edit'      => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.verify'    => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.ready'     => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.approve'   => ['admin', 'approver'],
        'orders.reopen'    => ['admin', 'approver'],
        'orders.delete'    => ['admin'],
        'catalog.edit'     => ['admin', 'approver', 'rule_owner'],
        'rules.manage'     => ['admin', 'rule_owner'],
        'lifecycle.edit'   => ['admin', 'approver', 'finance'],
        'admin.users'      => ['admin'],
        'admin.backup'     => ['admin'],
    ];

    /**
     * @return array{id:int,name:string,username:string,role:string}|null
     */
    public static function user(): ?array
    {
        $user = $_SESSION['user'] ?? null;
        if (!is_array($user) || !isset($user['id'], $user['name'], $user['username'])) {
            return null;
        }

        return [
            'id'                   => (int)$user['id'],
            'name'                 => (string)$user['name'],
            'username'             => (string)$user['username'],
            'role'                 => (string)($user['role'] ?? 'admin'),
            'must_change_password' => (bool)($user['must_change_password'] ?? false),
        ];
    }

    public static function mustChangePassword(): bool
    {
        return (bool)(self::user()['must_change_password'] ?? false);
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function role(): string
    {
        return self::user()['role'] ?? 'guest';
    }

    public static function roleLabel(string $role): string
    {
        return self::ROLES[$role] ?? $role;
    }

    public static function can(string $permission): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }
        $allowed = self::PERMISSIONS[$permission] ?? [];
        return in_array($user['role'], $allowed, true);
    }

    public static function requirePermission(string $permission): void
    {
        self::requireAuth();
        if (!self::can($permission)) {
            http_response_code(403);
            Helpers::render('errors/403', [
                'pageTitle'  => 'صلاحية غير كافية',
                'permission' => $permission,
                'roleLabel'  => self::roleLabel(self::role()),
            ]);
            exit;
        }
    }

    /** Wrong passwords before a username + IP pair is locked, and for how long. */
    public const LOGIN_MAX_FAILS = 5;
    public const LOGIN_LOCK_MINUTES = 15;

    /**
     * The caller's address. Behind a local tunnel (cloudflared connects from this machine) the real client is in
     * CF-Connecting-IP; the header is believed only when the connection itself is local. It is read by its exact name
     * from the raw header list: $_SERVER folds «CF_Connecting_IP» (underscores, which a visitor can send and the proxy
     * passes on) into the same key, which would let a visitor choose the address that gets locked.
     */
    public static function clientIp(): string
    {
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array($remote, ['127.0.0.1', '::1'], true) || !function_exists('getallheaders')) {
            return $remote;
        }
        $found = [];
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string)$name, 'CF-Connecting-IP') === 0) {
                $found[] = trim((string)$value);
            }
        }
        return count($found) === 1 && filter_var($found[0], FILTER_VALIDATE_IP) !== false ? $found[0] : $remote;
    }

    /** One lock key per username + address; an IPv6 visitor is counted by its /64 (one line owns the whole block). */
    private static function throttleKey(string $username, string $ip): array
    {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) !== str_repeat("\0", 10) . "\xff\xff" && $ip !== '::1') {
            $ip = inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
        return [':u' => mb_strtolower(mb_substr(trim($username), 0, 80)), ':ip' => substr($ip, 0, 45)];
    }

    /** Seconds left on the lock of this username + IP (0 = not locked). */
    public static function loginLockSeconds(PDO $pdo, string $username, string $ip): int
    {
        $stmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, NOW(), locked_until) FROM login_throttle WHERE username = :u AND ip = :ip');
        $stmt->execute(self::throttleKey($username, $ip));
        return max(0, (int)$stmt->fetchColumn());
    }

    /** Counts a wrong password; the count restarts 15 minutes after its first one, or after a lock ran out. True = locked. */
    public static function recordLoginFailure(PDO $pdo, string $username, string $ip): bool
    {
        $m = self::LOGIN_LOCK_MINUTES;
        $stmt = $pdo->prepare("
            INSERT INTO login_throttle (username, ip, fails, first_fail_at) VALUES (:u, :ip, 1, NOW())
            ON DUPLICATE KEY UPDATE
                fails = IF(first_fail_at <= NOW() - INTERVAL {$m} MINUTE OR (locked_until IS NOT NULL AND locked_until <= NOW()), 1, fails + 1),
                first_fail_at = IF(fails = 1, NOW(), first_fail_at),
                locked_until = IF(fails >= " . self::LOGIN_MAX_FAILS . ", NOW() + INTERVAL {$m} MINUTE, NULL)
        ");
        $stmt->execute(self::throttleKey($username, $ip));
        return self::loginLockSeconds($pdo, $username, $ip) > 0;
    }

    public static function clearLoginFailures(PDO $pdo, string $username, string $ip): void
    {
        $pdo->prepare('UPDATE login_throttle SET fails = 0, locked_until = NULL WHERE username = :u AND ip = :ip')
            ->execute(self::throttleKey($username, $ip));
    }

    /**
     * Every request: a disabled or removed account loses its session at once, and a role change applies without a new
     * sign-in. False = signed out.
     */
    public static function refreshSession(PDO $pdo): bool
    {
        $user = self::user();
        if ($user === null) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT username, role, disabled_at FROM users WHERE id = :id');
        $stmt->execute([':id' => $user['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // batch 9 review MED-2: the same id must be the same person (a session made on another database is never adopted)
        if (!is_array($row) || $row['disabled_at'] !== null || (string)$row['username'] !== (string)$user['username']) {
            self::logout();
            return false;
        }
        $_SESSION['user']['role'] = (string)$row['role'];
        return true;
    }

    public static function setDisabled(PDO $pdo, int $userId, bool $disabled): void
    {
        $pdo->prepare('UPDATE users SET disabled_at = ' . ($disabled ? 'NOW()' : 'NULL') . ' WHERE id = :id')->execute([':id' => $userId]);
    }

    public static function attempt(PDO $pdo, string $username, string $password): bool
    {
        $stmt = $pdo->prepare(
            'SELECT id, name, username, password_hash, role, must_change_password, disabled_at FROM users WHERE username = :username LIMIT 1'
        );
        $stmt->execute([':username' => $username]);
        $row = $stmt->fetch();

        if (!is_array($row) || !isset($row['password_hash']) || $row['disabled_at'] !== null) {
            return false;
        }

        $hash = (string)$row['password_hash'];
        if (!password_verify($password, $hash)) {
            return false;
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $update = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
            $update->execute([':hash' => $newHash, ':id' => (int)$row['id']]);
        }

        self::startUserSession($row);

        return true;
    }

    /** The signed-in session of a users row: new session id, new CSRF token. */
    private static function startUserSession(array $row): void
    {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'                   => (int)$row['id'],
            'name'                 => (string)$row['name'],
            'username'             => (string)$row['username'],
            'role'                 => (string)($row['role'] ?? 'engineer'),
            'must_change_password' => (int)($row['must_change_password'] ?? 0) === 1,
        ];

        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }

    /** The only addresses «دخول سريع للمالك» answers to: the live server (8085) and the tryout copy (8087, its own DB
     *  mipro_tryout - owner 2026-12-09 «اعمله زر دخول سريع للمالك/المطور») addressed directly on this machine. */
    public const QUICK_LOGIN_HOSTS = ['127.0.0.1:8085', 'localhost:8085', '127.0.0.1:8087', 'localhost:8087'];

    /**
     * The one condition of the owner's quick sign-in (B-006, owner 2026-12-07), used to draw the button and to serve it:
     * a loopback peer, Host exactly one of QUICK_LOGIN_HOSTS, and no header that a proxy or tunnel adds. The public
     * tunnel (cloudflared) connects from loopback too — the Host and these headers are what tell it apart. A plain port
     * forwarder adds none of them, so port 8085 must never be exposed through one.
     *
     * @param array<string, mixed> $server $_SERVER
     */
    public static function isOwnerQuickLoginAllowed(array $server): bool
    {
        if (!in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            || !in_array($server['HTTP_HOST'] ?? '', self::QUICK_LOGIN_HOSTS, true)) {
            return false;
        }
        foreach (array_keys($server) as $key) {
            if (preg_match('/^HTTP_(CF_|X_FORWARDED_|FORWARDED$|X_REAL_IP$|TRUE_CLIENT_IP$|VIA$)/', (string)$key) === 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Signs in the owner (the first admin account) without a password. The caller has checked isOwnerQuickLoginAllowed
     * and the CSRF token. False = no admin, or the owner account is disabled.
     */
    public static function signInOwner(PDO $pdo): bool
    {
        $row = $pdo->query("SELECT id, name, username, role, must_change_password, disabled_at FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['disabled_at'] !== null) {
            return false;
        }
        self::startUserSession($row);
        return true;
    }

    /**
     * Sets a new password. $mustChangeNext = true (an admin set it for another user): that user is sent to
     * /account/password at the next sign-in to choose their own.
     */
    public static function updatePassword(PDO $pdo, int $userId, string $newPassword, bool $mustChangeNext = false): void
    {
        $stmt = $pdo->prepare('UPDATE users SET password_hash = :hash, must_change_password = :mcp WHERE id = :id');
        $stmt->execute([
            ':hash' => password_hash($newPassword, PASSWORD_BCRYPT),
            ':mcp'  => $mustChangeNext ? 1 : 0,
            ':id'   => $userId,
        ]);
        if (isset($_SESSION['user']) && (int)($_SESSION['user']['id'] ?? 0) === $userId) {
            $_SESSION['user']['must_change_password'] = $mustChangeNext;
        }
    }

    /** Max length of users.name (schema VARCHAR(150)). */
    public const NAME_MAX = 150;

    /**
     * @return array{id:int,name:string,username:string,role:string}|null
     */
    public static function findUser(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, name, username, role FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'username' => (string)$row['username'], 'role' => (string)$row['role']];
    }

    /** The caller has trimmed and checked the name (non-empty, at most NAME_MAX characters). */
    public static function updateName(PDO $pdo, int $userId, string $name): void
    {
        $pdo->prepare('UPDATE users SET name = :name WHERE id = :id')->execute([':name' => $name, ':id' => $userId]);
        if (isset($_SESSION['user']) && (int)($_SESSION['user']['id'] ?? 0) === $userId) {
            $_SESSION['user']['name'] = $name;
        }
    }

    public static function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                (bool)$params['secure'],
                (bool)$params['httponly']
            );
        }

        session_destroy();
    }

    public static function requireAuth(): void
    {
        if (!self::check()) {
            Helpers::redirect('/login');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function listUsers(PDO $pdo): array
    {
        return $pdo->query('SELECT id, name, username, role, created_at, disabled_at FROM users ORDER BY id ASC')->fetchAll();
    }

    public static function createUser(PDO $pdo, string $name, string $username, string $password, string $role): int
    {
        if (!array_key_exists($role, self::ROLES)) {
            $role = 'engineer';
        }
        $stmt = $pdo->prepare("
            INSERT INTO users (name, username, password_hash, role)
            VALUES (:name, :username, :hash, :role)
        ");
        $stmt->execute([
            ':name'     => Helpers::strSub(trim($name), 0, 150),
            ':username' => Helpers::strSub(trim($username), 0, 80),
            ':hash'     => password_hash($password, PASSWORD_BCRYPT),
            ':role'     => $role,
        ]);
        return (int)$pdo->lastInsertId();
    }

    public static function updateRole(PDO $pdo, int $userId, string $role): void
    {
        if (!array_key_exists($role, self::ROLES)) {
            return;
        }
        $stmt = $pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
        $stmt->execute([':role' => $role, ':id' => $userId]);
    }
}
