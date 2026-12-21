# CMS <-> PRS Integration Guide (Port-Forwarding Ready)

**Subsystems:** CMS (Contract Management System) <-> PRS (Productivity Reports System)  
**Coverage:** Spec 2.1 (Products), Spec 2.2 (Institutions & Locations), Spec 2.3 (Contract Status)

---

## 1. Source of Truth & Identifiers

| Domain | Source of Truth | Canonical Key | Notes |
| :--- | :--- | :--- | :--- |
| **Products (`product_list`)** | **PRS** (synced into CMS `products`) | `prs_product_id` / `product_code` + `serial_number` | Integer `sbu` (`tinyint UN`) maps bidirectionally to `SBU-###`. Blank `product_code` auto-generates `ITM-####`. |
| **Institutions (`institution_list`)** | **CMS** (`business_partners` + `partner_branches`) | `bp_code` (`institution_uid`) + `location_uid` | `address` is required; `class_tier` is `Class A` / `Class B` / `Class C`. CMS omits `latitude`/`longitude` (PRS geocodes). |
| **Contract Status** | **PRS -> CMS** on Closing Activity; **CMS -> PRS** on terminal decision | `(prs_activity_id, revision)` + `event_id` UUID | Replay-safe; inbound PRS updates never echo back to PRS. |

---

## 2. Gateway, Port-Forwarding & Shared Secret Setup

- **Centralized Production Gateway (`auth_module`):**
  - **CMS Base URL (for PRS inbound calls):** `https://sbsi.tech/api/contract/integrations/v1/prs` (plus `https://sbsi.tech/api/vendor/integrations/v1/prs` if calling `vendor-management` directly)
  - **Outbound PRS Base URL (configured on CMS):** `PRS_BASE_URL=https://sbsi.tech/api/prs` (resolves `/integrations/cms/products`, `/integrations/cms/institutions`, `/integrations/cms/contract-outcome` cleanly without duplicating `/api/`)
- **Local Dev / Port-Forwarding:** You can expose **either** the Nginx gateway (`:5173`, prefix `/api/contract`) **or** `contract-management` directly (`:8002`, prefix `/api`) — **all PRS endpoints (including Institutions & Locations)** are available on `:8002` so only one forwarded port is needed.

### Shared Secret (Configured in `.env` / Azure Container App Secrets)
- **Env vars:** `PRS_TO_CMS_INTEGRATION_KEY` (inbound from PRS) and `PRS_INTEGRATION_KEY` (outbound to PRS)
- **Test key:** `<PRS_TO_CMS_INTEGRATION_KEY>` (stored in `services/contract-management/.env` and Azure `secretref:prs-to-cms-key`)
- **Accepted headers:** `Authorization: Bearer <key>` **or** `X-Integration-Secret: <key>` **or** `X-Internal-Secret: <key>`
- **Outbound PRS URLs (production uses `https://sbsi.tech/api/prs`; override per-endpoint only when using separate forwarded URLs):**
  - `PRS_BASE_URL=https://sbsi.tech/api/prs`
  - `PRS_WEBHOOK_URL=https://<prs-forwarded-url>/api/integrations/cms/contract-outcome` *(local tunnel override)*
  - `PRS_PRODUCTS_URL=https://<prs-forwarded-url>/api/integrations/cms/products` *(local tunnel override)*
  - `PRS_INSTITUTIONS_URL=https://<prs-forwarded-url>/api/integrations/cms/institutions` *(local tunnel override)*

---

## 3. Endpoints (Prod `https://sbsi.tech/api/contract` / Direct `:8002` / Gateway `:5173/api/contract`)

| Spec | Method & Path | Purpose |
| :--- | :--- | :--- |
| Health | `GET /api/integrations/v1/prs/ping` | Connectivity & secret handshake check |
| **2.1** | `GET /api/integrations/v1/prs/products` | Paginated products in PRS `product_list` schema (`?per_page=100&sbu=1&updated_since=...&search=...`) |
| **2.1** | `POST /api/integrations/v1/prs/products/sync` | Webhook push from PRS (`{ ... }` or `{ "products": [...], "replace": true }`; `product_code` = `ITM-####`, `serial_number` = `SN-YYYY-xxxx`, `sbu_number` = `SBU-###` or `sbu`); broadcasts SSE `prs_products_synced` |
| **2.1** | `GET /api/integrations/v1/products` | Legacy cursor-paginated catalog feed (`per_page <= 100`) |
| **2.2** | `GET /api/integrations/v1/prs/institutions` | Paginated institutions (`institution_uid`, `institution_name`, `address`, `class_tier`, `is_active`, `locations`) |
| **2.2** | `GET /api/integrations/v1/prs/locations` | Paginated branch locations (`location_uid`, `institution_uid`, `branch_name`, `address`, `sbsi_branch`) |
| **2.2** | `POST /api/integrations/v1/prs/institutions/sync` | Link `prs_institution_id` / `prs_branch_id` or upsert institutions & branches |
| **2.3** | `POST /api/integrations/v1/prs/closing-outcomes` (alias `/prs/contract-status`) | Receive Closing Activity completion & contract status updates from PRS (supports single `product` or multi-item `products[]` / `equipment_items[]` into Draft `equipment_items`) |

> **Automatic Fetch & Outbound Hooks:** Production containers run `schedule:work` (hourly `prs:sync-products`) and `queue:work` (`NotifyPrsOfContractUpdateJob` + `NotifyPrsOfInstitutionUpdateJob` to `PRS_BASE_URL/integrations/cms/{contract-outcome,institutions}`). Opening the CMS product picker also triggers a cooldown-guarded on-demand pull if no active products are synced yet. For browser handoff links, `?product_ids=1,2` prefills multiple products cleanly.

---

## 4. PRS -> CMS Contract Status Mapping (2.3)

| Incoming `prs_status` / `outcome` | CMS `approval_status` | CMS `workflow_status` |
| :--- | :--- | :--- |
| `Pending`, `Closing Completed`, `Follow-up` | `Pending` | `null` |
| `Won`, `Approved`, `Active`, `Closed Won` | `Approved` | `SBSI Review` |
| `Signed` | `Approved` | `Signed` |
| `Loss`, `Lost`, `Rejected`, `Cancelled` | `Rejected` | `null` |

---

## 5. Quick Smoke Test (PowerShell / cURL)

```bash
curl -sS -H "Authorization: Bearer cms-prs-c348dc239f2b7d387c8a1f1e62b5185c663961227c929ec7" \
  "http://127.0.0.1:8002/api/integrations/v1/prs/ping"

curl -sS -H "Authorization: Bearer cms-prs-c348dc239f2b7d387c8a1f1e62b5185c663961227c929ec7" \
  "http://127.0.0.1:8002/api/integrations/v1/prs/institutions"
```

To pull products from PRS once `PRS_BASE_URL` / `PRS_PRODUCTS_URL` is set:
```bash
docker compose exec contract-management php artisan prs:sync-products
```
