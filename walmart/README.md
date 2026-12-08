# Walmart Retail Product Import Module

Independent, modular Walmart USA retail product import integration for the Laravel 12 + Next.js multi-tenant e-commerce platform.

---

## 1. Architecture Overview

The module lives entirely at `zsi_ecommerce_backend/walmart/` under the PSR-4 namespace `Walmart\`, registered via `bootstrap/providers.php`:

- **Provider-Based API Abstraction**: `WalmartProviderInterface` decouples search, lookup, and authentication from import/sync business logic, supporting:
  1. `WalmartIoProvider` (`walmart_io`) — Official Walmart I/O Affiliate Product API v2 (RSA-SHA256 request signing).
  2. `WalmartMarketplaceProvider` (`walmart_marketplace`) — Official Walmart Marketplace Item Search API v3 (OAuth 2.0 Client Credentials).
  3. `AuthorizedPartnerProvider` (`authorized_partner`) — Generic HTTPS adapter for an approved commercial retail data provider.
- **Import-Only Scope**: Imports products, images, variants, pricing, and background availability updates into the local store catalog. No Walmart seller listing, DSV, or customer order forwarding is implemented.
- **Fail-Safe Synchronization**: Preserves existing stock and pricing when upstream requests fail or omit reliable availability data.

## 2. API Access Requirements

See [API_ACCESS_REQUIREMENTS.md](./API_ACCESS_REQUIREMENTS.md) for the complete breakdown of official API eligibility, field availability, commercial usage rules, and image licensing restrictions.

## 3. Official Documentation Links

- Walmart Developer Portal: https://developer.walmart.com/
- Walmart I/O Portal: https://www.walmart.io/
- Walmart Supplier Portal: https://supplier.walmart.com/

## 4. Registration & Approval Steps

1. **Walmart I/O Affiliate API (Recommended for Retail Catalog Import)**:
   - Register in the Walmart Affiliate Program and obtain Affiliate approval.
   - Generate an RSA-2048 key pair, upload the **public** key on `walmart.io`, and obtain your `Consumer ID` and `Key Version`.
   - Request elevated Search/Items/Feed permissions via `affilops@wal-mart.com` if required by your account tier.
2. **Walmart Marketplace API v3 (Only if Approved Marketplace Seller)**:
   - Complete Seller onboarding at `developer.walmart.com` and create API Client ID + Client Secret credentials.
3. **Authorized Commercial Data Partner (Alternative)**:
   - Provision an API key/Bearer token from an authorized Walmart catalog provider and configure its HTTPS base URL in Settings.

## 5. Credential Configuration

Configure per tenant in Admin Panel → **Settings → Walmart Retail API** (`/settings/walmart`):

- API Provider (`walmart_io` | `walmart_marketplace` | `authorized_partner`)
- Environment (`production` | `sandbox`)
- Client ID / Consumer ID
- RSA Private Key (PEM) for `walmart_io`, Client Secret for `walmart_marketplace`, or Bearer Token / API Key for `authorized_partner`
- API Base URL (HTTPS enforced, SSRF-validated)
- Rate limits (`walmart_max_requests_per_minute`, `walmart_rate_limit_delay_ms`), timeout, retry attempts
- Default markup (`percentage` / `fixed`), category, stock, product status (`draft` / `published`), and image mode

All secrets (`walmart_client_secret`, `walmart_access_token`, `walmart_private_key`, `walmart_api_key`) are encrypted at rest via Laravel `Crypt::encryptString()` in `site_settings` and never returned in plaintext to the frontend or logs.

## 6. Authentication Process

- **Walmart I/O (`walmart_io`)**: Signs `"{WM_CONSUMER.ID}\n{WM_CONSUMER.INTIMESTAMP}\n{WM_SEC.KEY_VERSION}\n"` per request using `SHA256withRSA` (`OPENSSL_ALGO_SHA256`) and attaches `WM_SEC.AUTH_SIGNATURE`.
- **Walmart Marketplace (`walmart_marketplace`)**: Exchanges Client ID + Client Secret at `POST /v3/token` (`grant_type=client_credentials`) and caches the `access_token` per tenant in Laravel Cache (`walmart_oauth_token:{tenant}:{env}:{hash}`) with a 60-second safety buffer before expiry.
- **Authorized Partner**: Attaches `Authorization: Bearer ...` and/or `X-API-Key`.

## 7. API Endpoint Documentation

All routes are protected by `AuthenticateAdmin` under `/api/admin/walmart`:

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/admin/walmart/settings` | Fetch sanitized tenant Walmart settings (secrets masked) |
| `POST` | `/api/admin/walmart/settings` | Save settings & encrypt secrets |
| `GET` | `/api/admin/walmart/status` | Connection/config/capability status |
| `POST` | `/api/admin/walmart/test-connection` | Live credential verification |
| `GET` | `/api/admin/walmart/search` | Search by `query`/`keyword`, `upc`, `gtin`, `ean`, `isbn`, `item_id`, `url` |
| `GET` | `/api/admin/walmart/preview` | Preview normalized item + missing data warnings |
| `GET` | `/api/admin/walmart/product/{itemId}` | Fetch normalized product detail |
| `POST` | `/api/admin/walmart/import` | Single product import / re-import |
| `POST` | `/api/admin/walmart/bulk-import` | Create background bulk import batch |
| `GET` | `/api/admin/walmart/bulk-import-batches` | List tenant bulk import batches |
| `GET` | `/api/admin/walmart/bulk-import-status/{batchId}` | Poll single batch progress |
| `POST` | `/api/admin/walmart/process-batch/{batchId}` | Trigger/resume batch processing |
| `POST` | `/api/admin/walmart/retry-batch/{batchId}` | Retry failed items in batch |
| `POST` | `/api/admin/walmart/sync-product/{productId}` | Manually sync one imported Walmart product |

## 8. Single Import Workflow

1. Validate identifier & acquire per-tenant concurrency lock (`walmart_import_item:{tenant}:{hash}`).
2. Fetch fresh `WalmartProductDTO` from active provider.
3. Validate required fields (`productId`, `title`).
4. Detect duplicate via `products.walmart_item_id` (supports skip or re-import).
5. Calculate retail price (`percentage` or `fixed`). If supplier price is unavailable (`null`), forces `draft` status on new imports or preserves existing price on re-imports.
6. Persist inside `DB::transaction()` with `import_source = 'walmart'`, `is_walmart_product = true`, preserving `slug` and `category_id` on re-import.
7. Sync ordered, deduplicated images (`WalmartImageService`) and real variants (`WalmartVariantService`).

## 9. Bulk Import Workflow

- `POST /api/admin/walmart/bulk-import` creates `storage/app/private/walmart_imports/{batchId}.json` tagged with the current tenant `database` and spawns a detached background CLI process:
  `php artisan walmart:process-bulk-import {batchId}` (with `ProcessWalmartBulkImportJob` fallback if process spawning is disabled).
- Progress is written after **every product**, supporting `pending`, `processing`, `completed`, `partially_completed`, and `failed` statuses, plus automatic stale-batch recovery via the Laravel scheduler.

## 10. Inventory Synchronization

- Integrated into `InventorySyncService` (`channel = walmart` or `all`) and standalone command:
  `php artisan walmart:sync-inventory --all-tenants`
- Respects `walmart_api_enabled`, `walmart_auto_sync_enabled`, `walmart_sync_frequency_hours`, and `walmart_sync_batch_size`.
- Logs all runs to `inventory_sync_logs` (`supplier = 'walmart'`).

## 11. Cron Configuration

Production server cron (already required for Laravel Scheduler):
```cron
* * * * * cd /path/to/zsi_ecommerce_backend && php artisan schedule:run >> /dev/null 2>&1
```
Registered schedules in `routes/console.php`:
- Pending/stale `walmart_imports` batch recovery (`everyMinute`)
- `walmart:sync-inventory --all-tenants` (`hourly`, `withoutOverlapping`)

## 12. Multi-Tenant Behavior

- Credentials are read from the active tenant's `site_settings` table.
- OAuth tokens and rate-limit counters are namespaced by `TenantDatabaseManager::currentDatabase()`.
- Bulk import batch JSON files store `database` and are filtered per tenant on listing/status/retry.
- `walmart:sync-inventory --all-tenants` iterates whitelisted tenant DBs safely and restores the original connection in `finally`.

## 13. Troubleshooting

- **401 / 403 on Walmart I/O**: Verify system clock NTP sync (signatures expire within ~3 minutes), `WM_SEC.KEY_VERSION`, and that your public key matches the PEM private key.
- **401 / 403 on Marketplace**: Verify Client ID/Secret belong to the matching environment (`production` vs `sandbox`).
- **429 Too Many Requests**: Lower `walmart_max_requests_per_minute` or increase `walmart_rate_limit_delay_ms`.
- **No price / stock returned**: Check provider capability matrix in `API_ACCESS_REQUIREMENTS.md`; missing values remain `null` and force `draft` on new imports.

## 14. Known API Limitations

- Walmart I/O exposes online availability (`availableOnline` / `stock` text) rather than exact warehouse counts, and prohibits unauthorized image mirroring.
- Walmart Marketplace Item Search v3 is for Seller OSBM matching and does not return retail warehouse stock quantities.
- Neither official API offers unrestricted scraping; unauthorized scraping is intentionally not implemented.

## 15. Production Deployment Checklist

1. Run `composer dump-autoload --optimize`.
2. Run tenant migrations: `php artisan tenants:migrate --path=walmart/Migrations`.
3. Verify routes & commands: `php artisan route:list --path=api/admin/walmart` and `php artisan list walmart`.
4. Ensure `storage/app/private/walmart_imports` and `storage/logs` are writable by PHP/web user.
5. Configure Walmart credentials per tenant at `/settings/walmart` and click **Test Connection**.
6. Verify server cron runs `php artisan schedule:run` every minute.
