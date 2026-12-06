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
        'admin'    => 'مدير النظام',
        'engineer' => 'مهندس إعداد المقايسات',
        'reviewer' => 'مراجع فني',
        'approver' => 'صاحب صلاحية الاعتماد',
        'finance'  => 'المالية والمستخلصات والتحصيل',
    ];

    /** @var array<string, array<int, string>> */
    private const PERMISSIONS = [
        'orders.view'      => ['admin', 'engineer', 'reviewer', 'approver', 'finance'],
        'orders.create'    => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.edit'      => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.verify'    => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.ready'     => ['admin', 'engineer', 'reviewer', 'approver'],
        'orders.approve'   => ['admin', 'approver'],
        'orders.reopen'    => ['admin', 'approver'],
        'orders.delete'    => ['admin'],
        'catalog.edit'     => ['admin', 'approver'],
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
            'id'       => (int)$user['id'],
            'name'     => (string)$user['name'],
            'username' => (string)$user['username'],
            'role'     => (string)($user['role'] ?? 'admin'),
        ];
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

    public static function attempt(PDO $pdo, string $username, string $password): bool
    {
        $stmt = $pdo->prepare(
            'SELECT id, name, username, password_hash, role FROM users WHERE username = :username LIMIT 1'
        );
        $stmt->execute([':username' => $username]);
        $row = $stmt->fetch();

        if (!is_array($row) || !isset($row['password_hash'])) {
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

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'       => (int)$row['id'],
            'name'     => (string)$row['name'],
            'username' => (string)$row['username'],
            'role'     => (string)($row['role'] ?? 'engineer'),
        ];

        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));

        return true;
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
        return $pdo->query('SELECT id, name, username, role, created_at FROM users ORDER BY id ASC')->fetchAll();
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
