<?php

declare(strict_types=1);

namespace App\Core\Sms\Drivers;

use App\Core\Sms\SmsDriverInterface;
use RuntimeException;

/**
 * Generic HTTP SMS Driver
 * 
 * Herhangi bir HTTP API'ye (REST/GET/POST) uyum sağlayabilen esnek sürücü.
 * Konfigürasyon içinde URL, Method, Headerlar ve Body şablonu verilir.
 * Şablon içindeki {{phone}} ve {{message}} placeholder'ları gerçek verilerle değiştirilir.
 */
class GenericHttpDriver implements SmsDriverInterface
{
    public function send(string $phone, string $message, array $config): bool
    {
        /*
         * Config Beklentisi:
         * url: "https://api.example.com/v1/sms"
         * method: "POST"
         * headers: "Authorization: Bearer {{api_key}}\nContent-Type: application/json"
         * body_template: "{\"to\": \"{{phone}}\", \"text\": \"{{message}}\", \"sender\": \"{{sender_name}}\"}"
         * ... ve diğer dinamik değişkenler
         */

        if (empty($config['url']) || empty($config['method'])) {
            throw new RuntimeException("Generic Driver: URL and Method required");
        }

        $url = $config['url'];
        $method = strtoupper($config['method']);
        $bodyTemplate = $config['body_template'] ?? '';
        $headersTemplate = $config['headers'] ?? '';

        // Template Değişkenlerini Hazırla
        // Standart değişkenler
        $vars = [
            '{{phone}}' => $phone,
            '{{message}}' => $message,
            // JSON karakterlerini escape et (eğer JSON içindeyse)
            '{{message_json}}' => json_encode($message, JSON_UNESCAPED_UNICODE), // Tırnak işaretli gelir: "Mesaj"
            '{{message_esc}}' => trim(json_encode($message, JSON_UNESCAPED_UNICODE), '"') // Tırnaksız escape edilmiş
        ];

        // Config içindeki diğer anahtarları da değişken olarak ekle (örn: username, password)
        foreach ($config as $k => $v) {
            if (is_string($v) || is_numeric($v)) {
                $vars['{{' . $k . '}}'] = $v;
            }
        }

        // 1. URL Replace + SSRF Koruması
        $finalUrl = strtr($url, $vars);
        $this->validateOutboundUrl($finalUrl, $url);

        // 2. Headers Hazırla
        $headers = [];

        // Check if headers is a JSON string (new Dynamic Key-Value structure)
        $kvHeaders = json_decode($headersTemplate, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($kvHeaders)) {
            foreach ($kvHeaders as $k => $v) {
                $finalKey = strtr((string) $k, $vars);
                $finalVal = strtr((string) $v, $vars);
                $headers[] = "$finalKey: $finalVal";
            }
        } else {
            // Fallback: Old newline separated format
            $finalHeadersRaw = strtr((string) $headersTemplate, $vars);
            foreach (explode("\n", $finalHeadersRaw) as $line) {
                $line = trim($line);
                if (!empty($line)) {
                    $headers[] = $line;
                }
            }
        }

        // 3. Body/Payload Hazırla
        // Eğer metod GET ise body olmaz, query string olur (URL'de halledilmeli)
        // Eğer POST/PUT ise body template işlenir.
        $finalBody = '';
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $finalBody = strtr($bodyTemplate, $vars);
        }

        // 4. İsteği Gönder (cURL)
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $finalUrl);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);

        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        if (!empty($finalBody)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $finalBody);
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        // Debug Log - Kimlik bilgileri/query/token/body sızdırmadan yalnızca güvenli uç bilgisi yazılır
        $safeEndpoint = $this->sanitizeUrlForLog($finalUrl);
        $debugInfo = date('[Y-m-d H:i:s]') . " SMS DEBUG: Endpoint: $safeEndpoint | HTTP: $httpCode | Error: " . ($error ?: 'none') . PHP_EOL;
        @file_put_contents(__DIR__ . '/../../../../var/logs/sms_debug.log', $debugInfo, FILE_APPEND);

        if ($error) {
            throw new RuntimeException("Generic HTTP Error: " . $error);
        }

        if ($httpCode >= 200 && $httpCode < 300) {
            // Özel Durum: Bazı Türk SMS sağlayıcıları (BizimSMS gibi) HTTP 200 dönüp 
            // body içinde "87", "01" gibi hata kodları verebilir.
            $trimmedResponse = trim((string) $response);
            if (ctype_digit($trimmedResponse) && strlen($trimmedResponse) <= 3) {
                $errorCode = (int) $trimmedResponse;
                $errorMessage = match ($errorCode) {
                    87 => "Kullanıcı adı veya şifre hatalı (BizimSMS)",
                    01 => "Hatalı Giriş Bilgileri",
                    02 => "Numara Tanımlanmamış",
                    04 => "Yetersiz Kredi",
                    default => "SMS Sağlayıcı Hatası (Kod: $errorCode)"
                };
                throw new RuntimeException($errorMessage);
            }
            return true;
        }

        throw new RuntimeException("API returned HTTP $httpCode");
    }

    /**
     * Dışa giden SMS webhook/API URL'sini SSRF'ye karşı doğrular:
     * Yalnızca HTTPS ve genel (public) IP'lere çözümlenen hedeflere izin verir.
     */
    private function validateOutboundUrl(string $finalUrl, string $templateUrl): void
    {
        $parts = parse_url($finalUrl);
        if (!is_array($parts)) {
            throw new RuntimeException("Generic Driver: Geçersiz hedef URL.");
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new RuntimeException("Generic Driver: Yalnızca HTTPS URL'lere izin verilir.");
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw new RuntimeException("Generic Driver: Geçersiz hedef alan adı.");
        }

        // Şablon URL'si sabit bir host tanımlıyorsa, değişken enjeksiyonuyla host değiştirilemez
        $templateParts = parse_url($templateUrl);
        $templateHost = is_array($templateParts) ? strtolower(trim((string) ($templateParts['host'] ?? ''), '[]')) : '';
        if ($templateHost !== '' && !str_contains($templateHost, '{{') && $host !== $templateHost) {
            throw new RuntimeException("Generic Driver: Hedef alan adı şablon ile uyuşmuyor.");
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            throw new RuntimeException("Generic Driver: Yerel hedeflere erişim engellendi.");
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips[] = $host;
        } else {
            $ipv4s = @gethostbynamel($host);
            if (is_array($ipv4s)) {
                $ips = array_merge($ips, $ipv4s);
            }
            if (function_exists('dns_get_record')) {
                $aaaaRecords = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaaRecords)) {
                    foreach ($aaaaRecords as $rec) {
                        if (!empty($rec['ipv6'])) {
                            $ips[] = $rec['ipv6'];
                        }
                    }
                }
            }
        }

        $ips = array_values(array_unique($ips));
        if (empty($ips)) {
            throw new RuntimeException("Generic Driver: Hedef alan adı çözümlenemedi.");
        }

        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                throw new RuntimeException("Generic Driver: Özel veya dahili ağ adreslerine erişim engellendi.");
            }
        }
    }

    /**
     * IP adresinin halka açık (public) yönlendirilebilir bir adres olduğunu doğrular.
     */
    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // CGNAT 100.64.0.0/10 kontrolü
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            $cgnatStart = ip2long('100.64.0.0');
            $cgnatEnd = ip2long('100.127.255.255');
            if ($long >= $cgnatStart && $long <= $cgnatEnd) {
                return false;
            }
        }

        // IPv4-mapped IPv6 (::ffff:x.x.x.x) kontrolü
        if (stripos($ip, '::ffff:') === 0) {
            $mappedV4 = substr($ip, 7);
            if (filter_var($mappedV4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $this->isPublicIp($mappedV4);
            }
            return false;
        }

        return true;
    }

    /**
     * Log çıktısı için URL'den kullanıcı bilgisi ve query parametrelerini temizler.
     */
    private function sanitizeUrlForLog(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '[redacted]';
        }

        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'];
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = $parts['path'] ?? '/';

        return "{$scheme}://{$host}{$port}{$path}";
    }
}
