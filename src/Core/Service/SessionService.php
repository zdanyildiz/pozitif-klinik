<?php

declare(strict_types=1);

namespace App\Core\Service;

/**
 * SessionService - Oturum Yönetimi Soyutlaması
 * 
 * $_SESSION süper globaline doğrudan erişimi engellemek için kullanılır.
 * Unit test ve güvenlik standartları için gereklidir.
 */
class SessionService
{
    public function __construct()
    {
        $this->start();
    }

    /**
     * İsteğin HTTPS üzerinden gelip gelmediğini tespit eder
     */
    public static function isHttpsRequest(?array $server = null): bool
    {
        $server ??= $_SERVER;

        if (!empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off') {
            return true;
        }

        if (isset($server['SERVER_PORT']) && (int) $server['SERVER_PORT'] === 443) {
            return true;
        }

        $forwardedProto = (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '');
        if ($forwardedProto !== '') {
            $firstProto = strtolower(trim(explode(',', $forwardedProto)[0]));
            if ($firstProto === 'https') {
                return true;
            }
        }

        $cfVisitor = (string) ($server['HTTP_CF_VISITOR'] ?? '');
        if ($cfVisitor !== '' && str_contains(strtolower($cfVisitor), '"scheme":"https"')) {
            return true;
        }

        return false;
    }

    /**
     * Sertleştirilmiş oturum çerezi parametrelerini döner
     */
    public static function getCookieParams(?array $server = null): array
    {
        return [
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => self::isHttpsRequest($server),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /**
     * Oturumu güvenli çerez ayarları ve strict mode ile başlatır
     */
    public static function startSecureSession(): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.use_only_cookies', '1');
            @ini_set('session.cookie_httponly', '1');
            @ini_set('session.cookie_samesite', 'Lax');

            if (!headers_sent()) {
                session_set_cookie_params(self::getCookieParams());
            }

            return session_start();
        }
        return true;
    }

    /**
     * Oturumu başlatır (eğer henüz başlamamışsa)
     */
    public function start(): bool
    {
        return self::startSecureSession();
    }

    /**
     * Oturuma veri yazar
     */
    public function set(string $key, $value): void
    {
        $_SESSION[$key] = $value;
    }

    /**
     * Oturumdan veri okur
     */
    public function get(string $key, $default = null)
    {
        return $_SESSION[$key] ?? $default;
    }

    /**
     * Verinin oturumda olup olmadığını kontrol eder
     */
    public function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    /**
     * Belirli bir veriyi oturumdan siler
     */
    public function remove(string $key): void
    {
        if ($this->has($key)) {
            unset($_SESSION[$key]);
        }
    }

    /**
     * Tüm oturum verilerini temizler
     */
    public function clear(): void
    {
        $_SESSION = [];
    }

    /**
     * Oturumu tamamen yok eder
     */
    public function destroy(): bool
    {
        $this->clear();

        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 42000,
                    'path' => $params['path'] ?: '/',
                    'domain' => $params['domain'] ?? '',
                    'secure' => (bool) ($params['secure'] ?? false),
                    'httponly' => (bool) ($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]
            );
        }

        return session_destroy();
    }

    /**
     * Session ID'sini yeniler (Session Fixation koruması)
     */
    public function regenerate(bool $deleteOldSession = true): bool
    {
        return session_regenerate_id($deleteOldSession);
    }
}
