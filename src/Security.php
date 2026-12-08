<?php
declare(strict_types=1);

namespace MiPro;

final class Security
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $isHttps = self::isHttpsRequest($_SERVER);

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        // batch 9 review MED-2: the tryout copy (MIPRO_ENV_LABEL, 8087) has its own session cookie and its own session
        // files — a sign-in there is never a sign-in on the live site (both run on 127.0.0.1 with the same php.exe)
        $tryout = trim(Env::get('MIPRO_ENV_LABEL')) !== '';
        session_name($tryout ? 'mipro_tryout_session' : 'mipro_session');
        if ($tryout) {
            $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tryout_sessions';
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            if (is_dir($dir)) {
                session_save_path($dir);
            }
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    /**
     * HTTPS directly, or through a local reverse proxy / tunnel that terminates TLS
     * (cloudflared connects from loopback and sends X-Forwarded-Proto).
     * The header is ignored from any other address.
     */
    public static function isHttpsRequest(array $server): bool
    {
        if ((!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') || (int)($server['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }

        return in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            && strtolower((string)($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public static function sendHeaders(): void
    {
        header_remove('X-Powered-By');
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
    }

    public static function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf_token'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf_token" value="' . self::e(self::csrfToken()) . '">';
    }

    public static function verifyCsrf(?string $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }

        $sessionToken = $_SESSION['_csrf_token'] ?? null;
        if (!is_string($sessionToken) || $sessionToken === '') {
            return false;
        }

        return hash_equals($sessionToken, $token);
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flashes'][] = [
            'type'    => $type,
            'message' => $message,
        ];
    }

    /**
     * @return array<int, array{type:string,message:string}>
     */
    public static function pullFlashes(): array
    {
        $flashes = $_SESSION['_flashes'] ?? [];
        unset($_SESSION['_flashes']);

        return is_array($flashes) ? $flashes : [];
    }
}
