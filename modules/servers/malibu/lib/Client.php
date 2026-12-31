<?php

declare(strict_types=1);

namespace Malibu\WHMCS;

use RuntimeException;

/**
 * Minimal hardened HTTP client for the Malibu AI Reseller Provisioning API.
 *
 * Security properties:
 * - Defaults strictly to https://api.malibu.tech.
 * - Enforces TLS peer/host verification, HTTPS-only protocol, no redirects, 15s timeout.
 * - Scrubs both provisioning and child API keys from WHMCS logModuleCall output.
 * - Never sends provisioning keys outside Authorization: Bearer.
 */
final class Client
{
    public const DEFAULT_BASE_URL = 'https://api.malibu.tech';
    public const TIMEOUT_SECONDS = 15;

    private string $baseUrl;
    private string $provisioningKey;

    public function __construct(string $provisioningKey, string $baseUrl = self::DEFAULT_BASE_URL)
    {
        $provisioningKey = trim($provisioningKey);
        if ($provisioningKey === '' || strpos($provisioningKey, 'mp_prov1') !== 0) {
            throw new RuntimeException('Server Access Hash must contain a valid Malibu provisioning key (mp_prov1...).');
        }

        $baseUrl = rtrim(trim($baseUrl), '/');
        if ($baseUrl === '') {
            $baseUrl = self::DEFAULT_BASE_URL;
        }
        $parts = parse_url($baseUrl);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new RuntimeException('Malibu API base URL must use HTTPS.');
        }

        $this->provisioningKey = $provisioningKey;
        $this->baseUrl = $baseUrl;
    }

    /**
     * Mint a new isolated child key (mp_subkey1...).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createChildKey(array $payload, string $idempotencyKey): array
    {
        $res = $this->request('POST', '/v1/keys', $payload, $idempotencyKey, 'CreateAccount');
        if (!in_array($res['status'], [200, 201], true)) {
            throw new RuntimeException($this->errorMessage('create key', $res));
        }
        $body = $res['body'];
        if (empty($body['key_id']) || !is_string($body['key_id'])) {
            throw new RuntimeException('Malibu API did not return a valid key_id.');
        }
        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    public function getKey(string $keyId): array
    {
        $res = $this->request('GET', '/v1/keys/' . rawurlencode($keyId), null, '', 'GetKey');
        if ($res['status'] !== 200) {
            throw new RuntimeException($this->errorMessage('get key', $res));
        }
        return $res['body'];
    }

    /**
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public function patchKey(string $keyId, array $patch, string $action = 'PatchKey'): array
    {
        $res = $this->request('PATCH', '/v1/keys/' . rawurlencode($keyId), $patch, '', $action);
        if ($res['status'] !== 200) {
            throw new RuntimeException($this->errorMessage('update key', $res));
        }
        return $res['body'];
    }

    /**
     * Atomically raise a child key's per-key spend ceiling (in micro-USD credits).
     *
     * @return array<string, mixed>
     */
    public function topUpChildKey(string $keyId, int $deltaCredits, string $idempotencyKey): array
    {
        if ($deltaCredits <= 0) {
            throw new RuntimeException('Top-up delta_credits must be a positive integer.');
        }
        $res = $this->request(
            'POST',
            '/v1/keys/' . rawurlencode($keyId) . '/topup',
            ['delta_credits' => $deltaCredits],
            $idempotencyKey,
            'TopUpCredits'
        );
        if ($res['status'] !== 200) {
            throw new RuntimeException($this->errorMessage('top up key', $res));
        }
        return $res['body'];
    }

    /**
     * Permanently revoke a child key.
     *
     * @return array<string, mixed>
     */
    public function revokeKey(string $keyId): array
    {
        $res = $this->request('POST', '/v1/keys/' . rawurlencode($keyId) . '/revoke', new \stdClass(), '', 'TerminateAccount');
        if (!in_array($res['status'], [200, 204], true)) {
            throw new RuntimeException($this->errorMessage('revoke key', $res));
        }
        return $res['body'];
    }

    /**
     * @return array<string, mixed>
     */
    public function getBalance(): array
    {
        $res = $this->request('GET', '/v1/balance', null, '', 'GetBalance');
        if ($res['status'] !== 200) {
            throw new RuntimeException($this->errorMessage('get balance', $res));
        }
        return $res['body'];
    }

    /**
     * @param array<string, mixed>|\stdClass|null $payload
     * @return array{status: int, body: array<string, mixed>, raw: string}
     */
    private function request(string $method, string $path, $payload, string $idempotencyKey, string $action): array
    {
        $url = $this->baseUrl . $path;
        $headers = [
            'Authorization: Bearer ' . $this->provisioningKey,
            'Accept: application/json',
        ];
        $encodedBody = null;
        if ($payload !== null) {
            $encodedBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
            if ($encodedBody === false) {
                throw new RuntimeException('Failed to encode request payload as JSON.');
            }
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== '') {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
        ]);
        if ($encodedBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encodedBody);
        }

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            $this->log($action, ['method' => $method, 'path' => $path], $curlErr, '');
            throw new RuntimeException('Malibu API connection failed: ' . $curlErr);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }

        $childKey = '';
        if (!empty($decoded['api_key']) && is_string($decoded['api_key'])) {
            $childKey = $decoded['api_key'];
        }
        $this->log(
            $action,
            ['method' => $method, 'path' => $path, 'idempotency_key' => $idempotencyKey, 'payload' => $payload],
            $raw,
            $childKey
        );

        return ['status' => $status, 'body' => $decoded, 'raw' => $raw];
    }

    /**
     * @param array<string, mixed> $requestData
     */
    private function log(string $action, array $requestData, string $rawResponse, string $childKey): void
    {
        if (!function_exists('logModuleCall')) {
            return;
        }
        $replaceVars = [$this->provisioningKey];
        if ($childKey !== '') {
            $replaceVars[] = $childKey;
        }
        logModuleCall('malibu', $action, $requestData, $rawResponse, '', $replaceVars);
    }

    /**
     * @param array{status: int, body: array<string, mixed>, raw: string} $res
     */
    private function errorMessage(string $op, array $res): string
    {
        $code = $res['body']['error']['code'] ?? '';
        $msg = $res['body']['error']['message'] ?? '';
        if ($msg !== '') {
            return sprintf('Malibu API %s failed (HTTP %d %s): %s', $op, $res['status'], $code, $msg);
        }
        return sprintf('Malibu API %s failed (HTTP %d)', $op, $res['status']);
    }
}
