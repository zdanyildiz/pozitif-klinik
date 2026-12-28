<?php

declare(strict_types=1);

namespace App\Core\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use App\Core\Database;
use Slim\Psr7\Response as SlimResponse;

class RateLimitMiddleware implements MiddlewareInterface
{
    private const CLOUDFLARE_CIDRS = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    private Database $db;
    private int $limit;
    private int $window;
    /** @var string[] */
    private array $trustedProxies;

    public function __construct(Database $db, int $limit = 10, int $window = 60, ?array $trustedProxies = null)
    {
        $this->db = $db;
        $this->limit = $limit;
        $this->window = $window;
        $this->trustedProxies = $trustedProxies !== null
            ? array_values(array_filter(array_map('trim', $trustedProxies)))
            : $this->loadTrustedProxiesFromEnv();
    }

    public function process(Request $request, Handler $handler): Response
    {
        $ip = $this->getClientIp($request);

        try {
            $routeContext = \Slim\Routing\RouteContext::fromRequest($request);
            $route = $routeContext->getRoute();
        } catch (\RuntimeException $e) {
            $route = null;
        }
        $routeName = $route ? $route->getName() : $request->getUri()->getPath();
        $routeHash = md5($routeName ?? $request->getUri()->getPath());

        $pdo = $this->db->getConnection();

        // Mevcut kaydı bul
        $stmt = $pdo->prepare("SELECT request_count, reset_at FROM sys_rate_limits WHERE ip_address = :ip AND route_hash = :hash");
        $stmt->execute(['ip' => $ip, 'hash' => $routeHash]);
        $rateLimit = $stmt->fetch();

        $now = time();

        if ($rateLimit) {
            $resetAt = strtotime($rateLimit['reset_at']);

            if ($now > $resetAt) {
                // Süre dolmuş, sıfırla
                $stmt = $pdo->prepare("UPDATE sys_rate_limits SET request_count = 1, reset_at = FROM_UNIXTIME(:reset) WHERE ip_address = :ip AND route_hash = :hash");
                $stmt->execute([
                    'reset' => $now + $this->window,
                    'ip' => $ip,
                    'hash' => $routeHash
                ]);
            } else {
                if ($rateLimit['request_count'] >= $this->limit) {
                    $response = new SlimResponse();
                    $response->getBody()->write(json_encode([
                        'error' => 'Too Many Requests',
                        'message' => 'Hız sınırını aştınız. Lütfen daha sonra tekrar deneyin.'
                    ], JSON_UNESCAPED_UNICODE));
                    return $response
                        ->withStatus(429)
                        ->withHeader('Content-Type', 'application/json')
                        ->withHeader('X-RateLimit-Limit', (string) $this->limit)
                        ->withHeader('X-RateLimit-Reset', (string) $resetAt);
                }

                // Sayacı artır
                $stmt = $pdo->prepare("UPDATE sys_rate_limits SET request_count = request_count + 1 WHERE ip_address = :ip AND route_hash = :hash");
                $stmt->execute(['ip' => $ip, 'hash' => $routeHash]);
            }
        } else {
            // Yeni kayıt oluştur
            $stmt = $pdo->prepare("INSERT INTO sys_rate_limits (ip_address, route_hash, request_count, reset_at) VALUES (:ip, :hash, 1, FROM_UNIXTIME(:reset))");
            $stmt->execute([
                'ip' => $ip,
                'hash' => $routeHash,
                'reset' => $now + $this->window
            ]);
        }

        return $handler->handle($request);
    }

    public function getClientIp(Request $request): string
    {
        $serverParams = $request->getServerParams();
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));

        if ($remoteAddr === '' || filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return '0.0.0.0';
        }

        $isCloudflare = $this->matchesAnyCidr($remoteAddr, self::CLOUDFLARE_CIDRS);
        $isTrustedProxy = $isCloudflare || $this->matchesAnyCidr($remoteAddr, $this->trustedProxies);

        if (!$isTrustedProxy) {
            return $remoteAddr;
        }

        $cfIp = trim((string) ($serverParams['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
            return $cfIp;
        }

        $xff = trim((string) ($serverParams['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($xff !== '') {
            $allTrusted = array_merge(self::CLOUDFLARE_CIDRS, $this->trustedProxies);
            $candidates = array_reverse(array_map('trim', explode(',', $xff)));
            foreach ($candidates as $candidate) {
                if ($candidate === '' || filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                if (!$this->matchesAnyCidr($candidate, $allTrusted)) {
                    return $candidate;
                }
            }
        }

        return $remoteAddr;
    }

    /**
     * @return string[]
     */
    private function loadTrustedProxiesFromEnv(): array
    {
        $raw = (string) ($_ENV['TRUSTED_PROXIES'] ?? (getenv('TRUSTED_PROXIES') !== false ? getenv('TRUSTED_PROXIES') : ''));
        if (trim($raw) === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /**
     * @param string[] $cidrs
     */
    private function matchesAnyCidr(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $entry) {
            if ($this->ipMatchesEntry($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    private function ipMatchesEntry(string $ip, string $entry): bool
    {
        if (!str_contains($entry, '/')) {
            return $ip === $entry;
        }

        [$subnet, $prefixStr] = explode('/', $entry, 2);
        if (!is_numeric($prefixStr)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $prefix = (int) $prefixStr;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits > 0) {
            $mask = (~((1 << (8 - $remainingBits)) - 1)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
