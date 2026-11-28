<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Minimal cURL JSON HTTP client with injectable transport for testing.
 */
final class HttpClient
{
    /** @var callable|null */
    private $mockHandler;

    public function __construct(?callable $mockHandler = null)
    {
        $this->mockHandler = $mockHandler;
    }

    public function postJson(string $url, array $payload, array $headers = []): array
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $allHeaders = array_merge(['Content-Type: application/json'], $headers);

        if ($this->mockHandler !== null) {
            return ($this->mockHandler)('POST', $url, $payload, $allHeaders);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $encoded,
            CURLOPT_HTTPHEADER => $allHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new PublishException("HTTP transport error: {$err}", true);
        }

        $decoded = json_decode((string) $raw, true);
        if ($status === 429 || $status >= 500) {
            throw new PublishException("Upstream HTTP {$status}: {$raw}", true, $status);
        }
        if ($status >= 400) {
            throw new PublishException("API error HTTP {$status}: {$raw}", false, $status);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
