<?php

declare(strict_types=1);

namespace App\Core\Security;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Cookie tabanlı oturumlarda durum değiştiren istekler için
 * aynı-köken (Origin / Referer) doğrulama yardımcısı.
 */
final class SameOriginGuard
{
    public static function isStateChanging(ServerRequestInterface $request): bool
    {
        return in_array(strtoupper($request->getMethod()), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    public static function hasValidSameOrigin(ServerRequestInterface $request): bool
    {
        $expectedHost = strtolower($request->getUri()->getHost());
        if ($expectedHost === '') {
            $hostHeader = trim($request->getHeaderLine('Host'));
            if ($hostHeader !== '') {
                $expectedHost = strtolower(explode(':', $hostHeader)[0]);
            }
        }
        if ($expectedHost === '') {
            return false;
        }

        $origin = trim($request->getHeaderLine('Origin'));
        $source = $origin !== '' ? $origin : trim($request->getHeaderLine('Referer'));
        if ($source === '') {
            return false;
        }

        $sourceHost = parse_url($source, PHP_URL_HOST);
        if (!is_string($sourceHost) || $sourceHost === '') {
            return false;
        }

        return strtolower($sourceHost) === $expectedHost;
    }
}
