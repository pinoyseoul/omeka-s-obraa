<?php
declare(strict_types=1);

namespace Obraa\Service;

/**
 * Resilient PHP 8.1+ client for dx.obraa.org Partner API with SSRF URL guard,
 * 409 IMMUTABLE_INITIAL_FINGERPRINT and 409 DUPLICATE_FINGERPRINT self-healing,
 * 429/5xx bounded retries honoring Retry-After, and masked token logging.
 */
class ObraaClient
{
    public const DEFAULT_API_URL = 'https://dx.obraa.org';

    private string $apiToken;
    private string $apiUrl;
    private int $timeoutSeconds;
    private int $maxRetries;
    /** @var int[] */
    private array $retryDelaysMs;
    /** @var callable */
    private $httpRequest;

    /**
     * @param callable|null $httpRequest Signature: fn(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array{status: int, body: string, headers: array<string, string>}
     * @param int[] $retryDelaysMs
     */
    public function __construct(
        string $apiToken = '',
        string $apiUrl = self::DEFAULT_API_URL,
        int $timeoutSeconds = 10,
        ?callable $httpRequest = null,
        int $maxRetries = 2,
        array $retryDelaysMs = [600, 1500]
    ) {
        $this->apiToken = trim($apiToken);
        $this->apiUrl = rtrim(trim($apiUrl) !== '' ? trim($apiUrl) : self::DEFAULT_API_URL, '/');
        $this->timeoutSeconds = max(2, min(30, $timeoutSeconds));
        $this->httpRequest = $httpRequest ?? [self::class, 'defaultHttpRequest'];
        $this->maxRetries = max(0, min(4, $maxRetries));
        $this->retryDelaysMs = !empty($retryDelaysMs) ? $retryDelaysMs : [600, 1500];
    }

    public function hasToken(): bool
    {
        return $this->apiToken !== '';
    }

    public static function maskToken(?string $token): string
    {
        $clean = trim((string) $token);
        if ($clean === '') {
            return '(none)';
        }
        if (strlen($clean) <= 8) {
            return '***';
        }
        $prefix = str_starts_with($clean, 'ob_partner_') ? 'ob_partner_' : substr($clean, 0, 4);
        return $prefix . '***' . substr($clean, -4);
    }

    /**
     * Guards against localhost, .local/.internal, and private RFC1918/loopback IPs.
     */
    public static function isPublicHttpUrl(?string $rawUrl): bool
    {
        $clean = trim((string) $rawUrl);
        if ($clean === '') {
            return false;
        }
        $parts = parse_url($clean);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || $host === '0.0.0.0' || $host === '::1') {
            return false;
        }
        if (str_ends_with($host, '.local') || str_ends_with($host, '.internal') || str_ends_with($host, '.localhost')) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        return true;
    }

    private function sanitizeMessage(string $msg): string
    {
        if ($this->apiToken === '') {
            return $msg;
        }
        return str_replace($this->apiToken, self::maskToken($this->apiToken), $msg);
    }

    /**
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public static function defaultHttpRequest(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeoutSeconds
    ): array {
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'header' => implode("\r\n", $headerLines) . "\r\n",
                'content' => $body ?? '',
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $rawBody = @file_get_contents($url, false, $context);
        if ($rawBody === false) {
            return ['status' => 0, 'body' => '', 'headers' => []];
        }

        $status = 0;
        $respHeaders = [];
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) {
                    $status = (int) $m[1];
                } elseif (str_contains($line, ':')) {
                    [$hk, $hv] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($hk))] = trim($hv);
                }
            }
        }

        return ['status' => $status, 'body' => $rawBody, 'headers' => $respHeaders];
    }

    /**
     * @return array{status: int, body: string, headers: array<string, string>, retries: int}
     */
    private function requestWithRetry(string $method, string $path, ?array $jsonPayload = null): array
    {
        $url = $this->apiUrl . $path;
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $this->apiToken,
            'User-Agent' => 'omeka-s-obraa/0.1.0',
        ];
        $encodedBody = null;
        if ($jsonPayload !== null) {
            $headers['Content-Type'] = 'application/json';
            $encodedBody = (string) json_encode($jsonPayload);
        }

        $attempt = 0;
        while (true) {
            $res = ($this->httpRequest)($method, $url, $headers, $encodedBody, $this->timeoutSeconds);
            $status = (int) ($res['status'] ?? 0);
            $respHeaders = array_change_key_case((array) ($res['headers'] ?? []), CASE_LOWER);
            $retryable = $status === 0 || $status === 429 || ($status >= 500 && $status <= 599);

            if (!$retryable || $attempt >= $this->maxRetries) {
                return [
                    'status' => $status,
                    'body' => (string) ($res['body'] ?? ''),
                    'headers' => $respHeaders,
                    'retries' => $attempt,
                ];
            }

            $delayMs = $this->retryDelaysMs[$attempt] ?? $this->retryDelaysMs[count($this->retryDelaysMs) - 1] ?? 1000;
            if (isset($respHeaders['retry-after']) && is_numeric($respHeaders['retry-after'])) {
                $delayMs = min(15000, max(0, ((int) $respHeaders['retry-after']) * 1000));
            }
            $attempt++;
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }
    }

    /**
     * Verifies partner API token via GET /api/partner/whoami.
     *
     * @return array{ok: bool, status: int, data: ?array, error: ?string}
     */
    public function whoami(): array
    {
        if (!$this->hasToken()) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Missing OBRAA API token'];
        }
        $res = $this->requestWithRetry('GET', '/api/partner/whoami');
        $decoded = json_decode($res['body'], true);
        if ($res['status'] >= 200 && $res['status'] < 300 && is_array($decoded)) {
            return ['ok' => true, 'status' => $res['status'], 'data' => $decoded, 'error' => null];
        }
        return [
            'ok' => false,
            'status' => $res['status'],
            'data' => is_array($decoded) ? $decoded : null,
            'error' => $this->sanitizeMessage('HTTP ' . $res['status']),
        ];
    }

    /**
     * Creates or updates an item record in OBRAA via POST /api/link/upsert.
     * Self-heals 409 IMMUTABLE_INITIAL_FINGERPRINT (retries without sha256) and
     * 409 DUPLICATE_FINGERPRINT (returns existingSlug).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function upsert(array $payload, bool $dryRun = false): array
    {
        if (!$this->hasToken()) {
            return ['ok' => false, 'action' => 'error', 'error' => 'Missing OBRAA API token'];
        }

        if (!self::isPublicHttpUrl((string) ($payload['url'] ?? ''))) {
            return ['ok' => true, 'action' => 'skipped', 'error' => 'Skipped private or non-public destination URL.'];
        }

        $path = '/api/link/upsert' . ($dryRun ? '?dryRun=true' : '');
        $res = $this->requestWithRetry('POST', $path, $payload);
        $retries = $res['retries'];
        $body = json_decode($res['body'], true);
        if (!is_array($body)) {
            $body = [];
        }

        $errCode = (string) ($body['data']['code'] ?? $body['code'] ?? $body['statusMessage'] ?? $body['message'] ?? '');
        $healedImmutable = false;

        // Self-healing #1: initial v1 sha256 is immutable; retry v2+ metadata update without sha256
        if ($res['status'] === 409 && !empty($payload['sha256']) && str_contains($errCode, 'IMMUTABLE_INITIAL_FINGERPRINT')) {
            $retryPayload = $payload;
            unset($retryPayload['sha256']);
            $res = $this->requestWithRetry('POST', $path, $retryPayload);
            $retries += $res['retries'];
            $body = json_decode($res['body'], true);
            if (!is_array($body)) {
                $body = [];
            }
            $healedImmutable = ($res['status'] >= 200 && $res['status'] < 300);
        }

        // Self-healing #2: duplicate fingerprint already sealed under existingSlug
        if ($res['status'] === 409 && str_contains($errCode, 'DUPLICATE_FINGERPRINT') && !empty($body['data']['existingSlug'])) {
            return [
                'ok' => true,
                'action' => 'unchanged',
                'status' => 409,
                'retries' => $retries,
                'healedDuplicateFingerprint' => true,
                'pid' => (string) $body['data']['existingSlug'],
                'response' => $body,
            ];
        }

        if ($res['status'] < 200 || $res['status'] >= 300) {
            return [
                'ok' => false,
                'action' => 'error',
                'status' => $res['status'],
                'retries' => $retries,
                'error' => $this->sanitizeMessage((string) ($body['statusMessage'] ?? $body['message'] ?? ('HTTP ' . $res['status']))),
                'response' => $body,
            ];
        }

        $serverStatus = (string) ($body['status'] ?? $body['action'] ?? 'created');
        $action = $dryRun
            ? 'dry_run'
            : ($serverStatus === 'updated' ? 'updated' : ($serverStatus === 'unchanged' ? 'unchanged' : 'created'));

        $pid = (string) ($body['link']['pid'] ?? $body['link']['slug'] ?? $body['normalizedSlug'] ?? $payload['pid'] ?? '');

        return [
            'ok' => true,
            'action' => $action,
            'status' => $res['status'],
            'retries' => $retries,
            'healedImmutableSha256' => $healedImmutable,
            'pid' => $pid,
            'response' => $body,
        ];
    }

    /**
     * Marks a deleted or withdrawn item as tombstoned via POST /api/link/tombstone.
     *
     * @return array<string, mixed>
     */
    public function tombstone(string $rawPid, string $reason = 'Removed from Omeka S collection'): array
    {
        if (!$this->hasToken()) {
            return ['ok' => false, 'error' => 'Missing OBRAA API token'];
        }
        $parsed = ItemPayloadMapper::canonicalizePid($rawPid);
        $pid = $parsed !== null ? $parsed['pid'] : trim($rawPid);
        if ($pid === '') {
            return ['ok' => false, 'error' => 'Empty PID'];
        }
        $cleanReason = strlen(trim($reason)) >= 3 ? substr(trim($reason), 0, 2048) : 'Removed from Omeka S collection';

        $res = $this->requestWithRetry('POST', '/api/link/tombstone', [
            'pid' => $pid,
            'reason' => $cleanReason,
        ]);
        $body = json_decode($res['body'], true);
        if (!is_array($body)) {
            $body = [];
        }

        if ($res['status'] >= 200 && $res['status'] < 300) {
            return [
                'ok' => true,
                'pid' => $pid,
                'status' => $res['status'],
                'response' => $body,
            ];
        }

        return [
            'ok' => false,
            'pid' => $pid,
            'status' => $res['status'],
            'error' => $this->sanitizeMessage((string) ($body['statusMessage'] ?? $body['message'] ?? ('HTTP ' . $res['status']))),
        ];
    }
}
