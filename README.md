# Malibu AI WHMCS Module & White-Label Proxy

Provision, suspend, rotate, top up, and display usage for isolated Malibu AI reseller child keys (`mp_subkey1...`) inside WHMCS. Includes a 55-line Cloudflare Worker template so your customers call your own API domain.

## Requirements

- Approved Malibu AI reseller account (crypto/wire balance only) and provisioning key (`mp_prov1...`).
- WHMCS 8.x with PHP 8.1+ and cURL/OpenSSL enabled.
- Optional: Cloudflare account for the white-label Worker domain.

## Install the WHMCS Module

1. Copy `modules/servers/malibu/` into `<whmcs-root>/modules/servers/malibu/`.
2. In WHMCS Admin under **System Settings → Servers → Add New Server**:
   - **Type:** `Malibu AI Reseller API`
   - **Hostname:** `api.malibu.tech`
   - **Access Hash:** paste your provisioning key (`mp_prov1...`) here and nowhere else.
3. Add two **Admin Only** text custom fields to each API product:
   - `malibu_key_id`
   - `malibu_key_enc` (stores the child key encrypted with WHMCS `encrypt()`/`decrypt()`)
4. Configure the product options:
   - **Initial Budget (USD):** starting per-key spend ceiling (`1 USD = 1,000,000` micro-USD credits).
   - **RPM Limit / Concurrency Limit:** per-key safety caps.
   - **Allowed Models (CSV):** optional comma-separated list (blank allows all paid routed models).
   - **White-Label API Base URL:** shown only in customer copy-paste snippets. Provisioning calls always go to `https://api.malibu.tech`.
5. Optional automatic invoice top-ups: edit `$TOPUP_PRODUCT_CREDITS` in `modules/servers/malibu/hooks.php` and register it under `<whmcs-root>/includes/hooks/malibu_topup.php`. Each invoice line uses the deterministic idempotency key `whmcs-topup-inv-{invoiceid}-item-{itemid}`.

## Deploy the White-Label Cloudflare Worker

```bash
cd cloudflare-worker
cp wrangler.toml.example wrangler.toml
# Edit wrangler.toml to bind your custom domain, then:
npx wrangler deploy
```

The Worker allows only `POST /v1/chat/completions`, `POST /v1/messages`, `POST /v1/responses`, and `GET /v1/models` (returning `404` for everything else), forwards only `Authorization`, `x-api-key`, `Content-Type`, `Accept`, and `anthropic-version`, strips `Cookie`, `X-Demo-Token`, `X-Malibu-*`, and `X-MacProvider-*`, streams bodies directly, and logs nothing. Never place your `mp_prov1...` provisioning key inside the Worker.

## Security Defaults

- `lib/Client.php` enforces `CURLOPT_SSL_VERIFYPEER => true`, `CURLOPT_SSL_VERIFYHOST => 2`, `CURLOPT_PROTOCOLS => CURLPROTO_HTTPS`, `CURLOPT_FOLLOWLOCATION => false`, and a 15-second timeout.
- Every `logModuleCall()` call passes both the provisioning key and any returned child key in `$replaceVars`.
- `ClientArea` verifies `check_token()` on key rotation and binds `key_id` to `$_SESSION['uid']` and an active/suspended `serviceid`.
- Provisioning and top-up calls send deterministic `Idempotency-Key` headers (`whmcs-create-{serviceid}`, `whmcs-topup-inv-{invoiceid}-item-{itemid}`) and validate HTTP `200`/`201` plus `key_id` before reporting `success`.

## License

MIT. See [LICENSE](LICENSE).
