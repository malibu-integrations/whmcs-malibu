<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly.');
}

use Malibu\WHMCS\Client;
use WHMCS\Database\Capsule;

require_once __DIR__ . '/lib/Client.php';

/**
 * Malibu AI WHMCS Reseller Provisioning Module.
 *
 * Setup:
 * - Place the reseller provisioning key (mp_prov1...) ONLY in the WHMCS Server
 *   "Access Hash" field.
 * - Create custom fields on each product (Admin Only):
 *     - "malibu_key_id" (Text Box)
 *     - "malibu_key_enc" (Text Box) — stores encrypt()'d child key (mp_subkey1...)
 * - Child keys are isolated to paid routed endpoints and spend strictly from the
 *   reseller account's settled crypto/wire balance.
 */
function malibu_MetaData(): array
{
    return [
        'DisplayName' => 'Malibu AI Reseller API',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '443',
        'DefaultSSLPort' => '443',
        'ServiceSingleSignOnLabel' => 'Open API Dashboard',
    ];
}

function malibu_ConfigOptions(): array
{
    return [
        'Initial Budget (USD)' => [
            'Type' => 'text',
            'Size' => '12',
            'Default' => '10.00',
            'Description' => 'Initial per-key spend ceiling in USD (1 USD = 1,000,000 credits).',
        ],
        'RPM Limit' => [
            'Type' => 'text',
            'Size' => '8',
            'Default' => '60',
            'Description' => 'Requests per minute allowed on this child key.',
        ],
        'Concurrency Limit' => [
            'Type' => 'text',
            'Size' => '8',
            'Default' => '5',
            'Description' => 'Max concurrent in-flight requests allowed on this child key.',
        ],
        'Allowed Models (CSV)' => [
            'Type' => 'text',
            'Size' => '40',
            'Default' => '',
            'Description' => 'Optional comma-separated model IDs. Blank allows all paid routed models.',
        ],
        'White-Label API Base URL' => [
            'Type' => 'text',
            'Size' => '40',
            'Default' => 'https://api.malibu.tech',
            'Description' => 'Shown to customers in setup snippets (e.g. your Cloudflare Worker URL).',
        ],
        'Key Name Prefix' => [
            'Type' => 'text',
            'Size' => '16',
            'Default' => 'whmcs',
            'Description' => 'Prefix for deterministic external_id values.',
        ],
    ];
}

function malibu_BuildClient(array $params): Client
{
    $provKey = (string) ($params['serveraccesshash'] ?? '');
    // Provisioning calls always target the canonical Malibu HTTPS API endpoint.
    return new Client($provKey, Client::DEFAULT_BASE_URL);
}

function malibu_UsdToCredits(string $usd): int
{
    $clean = trim($usd);
    if ($clean === '' || !is_numeric($clean)) {
        return 0;
    }
    return (int) round(((float) $clean) * 1_000_000);
}

function malibu_ParseAllowedModels(string $csv): array
{
    $out = [];
    foreach (explode(',', $csv) as $item) {
        $m = trim($item);
        if ($m !== '') {
            $out[] = $m;
        }
    }
    return array_values(array_unique($out));
}

function malibu_GetCustomFieldValue(int $serviceId, string $fieldName): string
{
    $row = Capsule::table('tblcustomfieldsvalues as v')
        ->join('tblcustomfields as f', 'f.id', '=', 'v.fieldid')
        ->where('v.relid', $serviceId)
        ->where('f.type', 'product')
        ->where('f.fieldname', $fieldName)
        ->select('v.value')
        ->first();
    return $row ? (string) $row->value : '';
}

function malibu_SetCustomFieldValue(int $serviceId, int $packageId, string $fieldName, string $value): void
{
    $field = Capsule::table('tblcustomfields')
        ->where('type', 'product')
        ->where('relid', $packageId)
        ->where('fieldname', $fieldName)
        ->select('id')
        ->first();
    if (!$field) {
        return;
    }
    $exists = Capsule::table('tblcustomfieldsvalues')
        ->where('fieldid', $field->id)
        ->where('relid', $serviceId)
        ->exists();
    if ($exists) {
        Capsule::table('tblcustomfieldsvalues')
            ->where('fieldid', $field->id)
            ->where('relid', $serviceId)
            ->update(['value' => $value]);
    } else {
        Capsule::table('tblcustomfieldsvalues')->insert([
            'fieldid' => $field->id,
            'relid' => $serviceId,
            'value' => $value,
        ]);
    }
}

function malibu_EncryptSecret(string $secret): string
{
    if ($secret === '') {
        return '';
    }
    if (function_exists('encrypt')) {
        return (string) encrypt($secret);
    }
    return '';
}

function malibu_DecryptSecret(string $ciphertext): string
{
    if ($ciphertext === '') {
        return '';
    }
    if (function_exists('decrypt')) {
        return (string) decrypt($ciphertext);
    }
    return '';
}

function malibu_CreateAccount(array $params): string
{
    try {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $packageId = (int) ($params['pid'] ?? 0);
        if ($serviceId <= 0) {
            return 'Invalid service ID.';
        }

        $client = malibu_BuildClient($params);
        $budgetCredits = malibu_UsdToCredits((string) ($params['configoption1'] ?? '10.00'));
        if ($budgetCredits <= 0) {
            return 'Initial Budget (USD) must be greater than zero.';
        }
        $rpm = max(1, (int) ($params['configoption2'] ?? 60));
        $conc = max(1, (int) ($params['configoption3'] ?? 5));
        $allowedModels = malibu_ParseAllowedModels((string) ($params['configoption4'] ?? ''));
        $prefix = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($params['configoption6'] ?? 'whmcs')) ?: 'whmcs';

        $payload = [
            'external_id' => $prefix . '-svc-' . $serviceId,
            'budget_credits' => $budgetCredits,
            'rpm_limit' => $rpm,
            'concurrency_limit' => $conc,
        ];
        if (!empty($allowedModels)) {
            $payload['allowed_models'] = $allowedModels;
        }

        $res = $client->createChildKey($payload, 'whmcs-create-' . $serviceId);
        $keyId = (string) $res['key_id'];
        malibu_SetCustomFieldValue($serviceId, $packageId, 'malibu_key_id', $keyId);

        if (!empty($res['api_key']) && is_string($res['api_key'])) {
            $enc = malibu_EncryptSecret($res['api_key']);
            if ($enc !== '') {
                malibu_SetCustomFieldValue($serviceId, $packageId, 'malibu_key_enc', $enc);
            }
        }

        return 'success';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function malibu_SuspendAccount(array $params): string
{
    try {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $keyId = malibu_GetCustomFieldValue($serviceId, 'malibu_key_id');
        if ($keyId === '') {
            return 'No Malibu key_id stored for this service.';
        }
        malibu_BuildClient($params)->patchKey($keyId, ['suspended' => true], 'SuspendAccount');
        return 'success';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function malibu_UnsuspendAccount(array $params): string
{
    try {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $keyId = malibu_GetCustomFieldValue($serviceId, 'malibu_key_id');
        if ($keyId === '') {
            return 'No Malibu key_id stored for this service.';
        }
        malibu_BuildClient($params)->patchKey($keyId, ['suspended' => false], 'UnsuspendAccount');
        return 'success';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function malibu_TerminateAccount(array $params): string
{
    try {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $packageId = (int) ($params['pid'] ?? 0);
        $keyId = malibu_GetCustomFieldValue($serviceId, 'malibu_key_id');
        if ($keyId === '') {
            return 'success';
        }
        malibu_BuildClient($params)->revokeKey($keyId);
        malibu_SetCustomFieldValue($serviceId, $packageId, 'malibu_key_enc', '');
        return 'success';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function malibu_ChangePackage(array $params): string
{
    try {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $keyId = malibu_GetCustomFieldValue($serviceId, 'malibu_key_id');
        if ($keyId === '') {
            return 'No Malibu key_id stored for this service.';
        }
        $budgetCredits = malibu_UsdToCredits((string) ($params['configoption1'] ?? ''));
        $allowedModels = malibu_ParseAllowedModels((string) ($params['configoption4'] ?? ''));
        $patch = ['allowed_models' => $allowedModels];
        if ($budgetCredits > 0) {
            $patch['budget_credits'] = $budgetCredits;
        }
        malibu_BuildClient($params)->patchKey($keyId, $patch, 'ChangePackage');
        return 'success';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function malibu_AdminCustomButtonArray(): array
{
    return [
        'Rotate API Key' => 'RotateKey',
    ];
}

function malibu_ClientAreaCustomButtonArray(): array
{
    return [
        'Rotate API Key' => 'RotateKey',
    ];
}

/**
 * Rotate a service's child key: mint a new key with a fresh external_id, then
 * revoke the old key only after the new key is stored.
 */
function malibu_RotateKey(array $params): string
{
    try {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $packageId = (int) ($params['pid'] ?? 0);
        $oldKeyId = malibu_GetCustomFieldValue($serviceId, 'malibu_key_id');
        $client = malibu_BuildClient($params);

        $budgetCredits = malibu_UsdToCredits((string) ($params['configoption1'] ?? '10.00'));
        $rpm = max(1, (int) ($params['configoption2'] ?? 60));
        $conc = max(1, (int) ($params['configoption3'] ?? 5));
        $allowedModels = malibu_ParseAllowedModels((string) ($params['configoption4'] ?? ''));
        $prefix = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($params['configoption6'] ?? 'whmcs')) ?: 'whmcs';

        if ($oldKeyId !== '') {
            $current = $client->getKey($oldKeyId);
            if (isset($current['budget_credits']) && is_int($current['budget_credits'])) {
                $spent = (int) ($current['spent_credits'] ?? 0);
                $remaining = max(0, $current['budget_credits'] - $spent);
                $budgetCredits = $remaining;
            }
        }

        $nonce = bin2hex(random_bytes(6));
        $payload = [
            'external_id' => $prefix . '-svc-' . $serviceId . '-r-' . $nonce,
            'budget_credits' => max(0, $budgetCredits),
            'rpm_limit' => $rpm,
            'concurrency_limit' => $conc,
        ];
        if (!empty($allowedModels)) {
            $payload['allowed_models'] = $allowedModels;
        }

        $res = $client->createChildKey($payload, 'whmcs-rotate-' . $serviceId . '-' . $nonce);
        malibu_SetCustomFieldValue($serviceId, $packageId, 'malibu_key_id', (string) $res['key_id']);
        if (!empty($res['api_key']) && is_string($res['api_key'])) {
            malibu_SetCustomFieldValue($serviceId, $packageId, 'malibu_key_enc', malibu_EncryptSecret($res['api_key']));
        }
        if ($oldKeyId !== '') {
            $client->revokeKey($oldKeyId);
        }
        return 'success';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function malibu_ClientArea(array $params): array
{
    $serviceId = (int) ($params['serviceid'] ?? 0);
    $sessionUid = (int) ($_SESSION['uid'] ?? 0);
    if ($sessionUid <= 0 || $serviceId <= 0) {
        return [
            'tabOverviewReplacementTemplate' => 'templates/clientarea.tpl',
            'templateVariables' => ['error' => 'Please sign in to manage your API key.'],
        ];
    }

    // Bind key lookup strictly to the authenticated client and active service.
    $owned = Capsule::table('tblhosting')
        ->where('id', $serviceId)
        ->where('userid', $sessionUid)
        ->whereIn('domainstatus', ['Active', 'Suspended'])
        ->exists();
    if (!$owned) {
        return [
            'tabOverviewReplacementTemplate' => 'templates/clientarea.tpl',
            'templateVariables' => ['error' => 'Service not found or inactive.'],
        ];
    }

    $actionError = '';
    $actionSuccess = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['malibu_action'] ?? '') === 'rotate') {
        if (function_exists('check_token')) {
            check_token('WHMCS.default');
        }
        $rotResult = malibu_RotateKey($params);
        if ($rotResult === 'success') {
            $actionSuccess = 'API key rotated. Copy your updated key below.';
        } else {
            $actionError = $rotResult;
        }
    }

    $keyId = malibu_GetCustomFieldValue($serviceId, 'malibu_key_id');
    $encKey = malibu_GetCustomFieldValue($serviceId, 'malibu_key_enc');
    $plainKey = $encKey !== '' ? malibu_DecryptSecret($encKey) : '';
    $baseUrl = rtrim(trim((string) ($params['configoption5'] ?? Client::DEFAULT_BASE_URL)), '/');
    if ($baseUrl === '' || strpos($baseUrl, 'https://') !== 0) {
        $baseUrl = Client::DEFAULT_BASE_URL;
    }

    $usage = [];
    if ($keyId !== '') {
        try {
            $usage = malibu_BuildClient($params)->getKey($keyId);
        } catch (\Throwable $e) {
            $actionError = $actionError !== '' ? $actionError : 'Usage is temporarily unavailable.';
        }
    }

    $budgetUsd = isset($usage['budget_credits']) ? number_format(((float) $usage['budget_credits']) / 1_000_000, 2) : '0.00';
    $spentUsd = isset($usage['spent_credits']) ? number_format(((float) $usage['spent_credits']) / 1_000_000, 2) : '0.00';
    $remainingUsd = number_format(max(0, ((float) ($usage['budget_credits'] ?? 0) - (float) ($usage['spent_credits'] ?? 0)) / 1_000_000), 2);
    $keyStatus = (string) ($usage['status'] ?? 'unknown');

    $csrfToken = function_exists('generate_token') ? (string) generate_token('plain') : '';

    return [
        'tabOverviewReplacementTemplate' => 'templates/clientarea.tpl',
        'templateVariables' => [
            'serviceId' => $serviceId,
            'keyId' => $keyId,
            'apiKey' => $plainKey,
            'keyStatus' => $keyStatus,
            'baseUrl' => $baseUrl,
            'budgetUsd' => $budgetUsd,
            'spentUsd' => $spentUsd,
            'remainingUsd' => $remainingUsd,
            'csrfToken' => $csrfToken,
            'actionError' => $actionError,
            'actionSuccess' => $actionSuccess,
        ],
    ];
}
