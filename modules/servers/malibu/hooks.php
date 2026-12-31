<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly.');
}

use Malibu\WHMCS\Client;
use WHMCS\Database\Capsule;

$malibuModuleDir = defined('ROOTDIR') ? ROOTDIR . '/modules/servers/malibu' : __DIR__;
require_once $malibuModuleDir . '/lib/Client.php';
require_once $malibuModuleDir . '/malibu.php';

/**
 * Optional InvoicePaid hook for credit top-up products/addons.
 *
 * Uses deterministic Idempotency-Key: whmcs-topup-inv-{invoiceid}-item-{itemid}
 * so webhook or cron retries never double-credit a child key's spend ceiling.
 *
 * Configure top-up product IDs in $TOPUP_PRODUCT_CREDITS below (product ID => micro-USD credits).
 */
add_hook('InvoicePaid', 1, function (array $vars): void {
    $TOPUP_PRODUCT_CREDITS = [
        // Example: 42 => 25_000_000, // $25 top-up
    ];
    if (empty($TOPUP_PRODUCT_CREDITS)) {
        return;
    }

    $invoiceId = (int) ($vars['invoiceid'] ?? 0);
    if ($invoiceId <= 0) {
        return;
    }

    $items = Capsule::table('tblinvoiceitems')
        ->where('invoiceid', $invoiceId)
        ->where('type', 'Hosting')
        ->get();

    foreach ($items as $item) {
        $serviceId = (int) $item->relid;
        $hosting = Capsule::table('tblhosting')
            ->join('tblservers', 'tblservers.id', '=', 'tblhosting.server')
            ->where('tblhosting.id', $serviceId)
            ->where('tblservers.type', 'malibu')
            ->select('tblhosting.packageid', 'tblservers.accesshash')
            ->first();
        if (!$hosting) {
            continue;
        }
        $delta = $TOPUP_PRODUCT_CREDITS[(int) $hosting->packageid] ?? 0;
        if ($delta <= 0) {
            continue;
        }
        $keyId = malibu_GetCustomFieldValue($serviceId, 'malibu_key_id');
        if ($keyId === '') {
            continue;
        }
        try {
            $provKey = function_exists('decrypt') ? (string) decrypt((string) $hosting->accesshash) : (string) $hosting->accesshash;
            $client = new Client($provKey, Client::DEFAULT_BASE_URL);
            $idemKey = 'whmcs-topup-inv-' . $invoiceId . '-item-' . (int) $item->id;
            $client->topUpChildKey($keyId, $delta, $idemKey);
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity('Malibu top-up failed for invoice ' . $invoiceId . ' item ' . (int) $item->id . ': ' . $e->getMessage());
            }
        }
    }
});
