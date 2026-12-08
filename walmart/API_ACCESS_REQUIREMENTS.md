# Walmart API Access Requirements & Capability Matrix

This document details the official Walmart APIs investigated for **Walmart USA retail product import**, what each API permits, what fields are available or unavailable, and the external approval steps required before connecting live production credentials.

---

## 1. Investigated Official Walmart APIs

### Option A: Walmart I/O Affiliate Product API v2 (`walmart_io`)
- **Portal**: https://www.walmart.io/
- **Base URL**: `https://developer.api.walmart.com/api-proxy/service/affil/product/v2`
- **Authentication**: RSA-SHA256 per-request cryptographic signature (`WM_CONSUMER.ID`, `WM_CONSUMER.INTIMESTAMP`, `WM_SEC.KEY_VERSION`, `WM_SEC.AUTH_SIGNATURE`).
- **Eligibility & Approval**:
  - Requires approval in the **Walmart Affiliate Program**.
  - Requires uploading your RSA Public Key in the Walmart I/O Developer Portal to obtain your `Consumer ID`.
  - Advanced endpoints (e.g., category Feed API) and higher rate limits require explicit approval from Walmart Affiliate Operations (`affilops@wal-mart.com`).

### Option B: Walmart Marketplace Item Search API v3 (`walmart_marketplace`)
- **Portal**: https://developer.walmart.com/
- **Base URL**: `https://marketplace.walmartapis.com` (Sandbox: `https://sandbox.walmartapis.com`)
- **Authentication**: OAuth 2.0 Client Credentials (`POST /v3/token`) → `WM_SEC.ACCESS_TOKEN` (~15-minute TTL).
- **Eligibility & Approval**:
  - Restricted to **approved Walmart Marketplace Sellers** who have completed Walmart Seller Center onboarding.
  - Intended for **Offer Setup by Match (OSBM)** (matching items you intend to sell *on* Walmart Marketplace), **not** unrestricted retail catalog extraction for external dropshipping stores.

### Option C: Authorized Commercial Data Partner (`authorized_partner`)
- Connects to any commercially licensed retail catalog API you contract with, using HTTPS + Bearer Token or API Key without modifying the Walmart import/sync codebase.

---

## 2. Field Availability Matrix

| Field | Walmart I/O (`walmart_io`) | Walmart Marketplace v3 (`walmart_marketplace`) | Notes |
|---|---|---|---|
| Item ID (`itemId`) | Available | Available | Mapped to `walmart_item_id` |
| Product Title | Available | Available | Sanitized |
| Brand | Available (`brandName`) | Available (`brand`) | `null` if omitted |
| Description | Available (`shortDescription`/`longDescription`) | Partial (`description`) | HTML-sanitized |
| Main & Gallery Images | Available (`imageEntities`, `largeImage`) | Available (`images`) | URL references |
| Product URL | Available (`productUrl`) | Constructed (`walmart.com/ip/{id}`) | — |
| Retail Price | Available (`salePrice`, `msrp`) | Partial (`price`) | `null` if unavailable (never fabricated) |
| Currency | `USD` | `USD` (or payload currency) | — |
| Online Availability | Available (`availableOnline`, `stock` string) | **Unavailable** (`null`) | Marketplace Search v3 does not expose retail stock |
| Exact Warehouse Stock Qty | **Unavailable** (`null`) | **Unavailable** (`null`) | Configured `default_stock` used on import when available |
| UPC / GTIN / EAN / ISBN | `upc` (search/lookup), `gtin` | `upc`, `gtin`, `ean`, `isbn` search | — |
| Variants | Related variant IDs (`variants` array) | **Unavailable** in search | Resolved via `/items?ids=...` in `walmart_io` when provided |
| Specifications | Partial (`modelNumber`, `color`, `size`, etc.) | Partial (`productType`, `condition`) | — |

---

## 3. Commercial Usage & Image Storage Permissions

- **Walmart I/O Terms of Use**:
  - Data from the Affiliate API is licensed strictly for advertising/referring Walmart.com products. Competitors are prohibited from using the API for competitive price/availability scraping or non-affiliate commercial databases.
  - **Image Usage**: Permanent local mirroring/re-hosting of Walmart product images is restricted without express written permission. Therefore, `WalmartIoProvider::allowsImageStorage()` returns `false` by default and stores verified HTTPS CDN reference URLs (`image_mode = reference_url`).
- **Walmart Marketplace Terms of Use**:
  - Governed by Walmart Marketplace Seller Agreements; catalog insights may not be scraped or redistributed outside authorized seller workflows.
- **Rate Limits**:
  - Walmart I/O baseline caps are typically ~5,000 calls/day (HTTP `429` on bursts).
  - Marketplace APIs enforce strict per-minute/hourly throttling (`429`).
  - The module enforces configurable per-tenant per-minute caps (`walmart_max_requests_per_minute`) and bulk inter-request delays (`walmart_rate_limit_delay_ms`).

---

## 4. External Actions Required Before Live Production Use

1. **Apply & Obtain Approval**:
   - For retail catalog lookup via Walmart I/O: apply to the **Walmart Affiliate Program**, create an application on https://www.walmart.io/, generate an RSA-2048 key pair, upload the **public key**, and record your **Consumer ID** and **Key Version** (or contact `affilops@wal-mart.com` for Feed/higher rate-limit approval and written permission if your store model requires commercial re-hosting of images or retail catalog reselling).
   - OR, if using an approved third-party commercial Walmart data API, obtain an HTTPS endpoint URL and Bearer Token / API Key under a commercial license.
2. **Enter Credentials in Admin Panel**:
   - Open `/settings/walmart`, choose the provider, paste your credentials, enable the integration, and click **Test Connection**.
3. **Run Tenant Migrations**:
   - Execute `php artisan tenants:migrate --path=walmart/Migrations` across your production tenant databases.
