# SERMS, PRS & TS Integrations

CMS is designed as a core pillar of SBSI's 4-subsystem enterprise suite, maintaining structured, authenticated REST and webhook integrations with **SERMS**, **PRS**, and **Technical Service (TS)**.

---

## Integration Overview Diagram

```mermaid
flowchart LR
    PRS["PRS (Productivity Reports)"] <-->|"Products, Institutions, Closing Outcomes"| CMS["CMS (Contract Management)"]
    SERMS["SERMS (Sales Expense & Reimbursement)"] <-->|"Active Contracts, Vendor Lookup, Reimbursements"| CMS
    CMS <-->|"Approved Equipment, Customer Feed & Events"| TS["TS (Technical Service)"]
```

---

## 1. CMS ↔ SERMS (Sales Expense & Reimbursement Management)

- **Authentication:** `X-Internal-Secret: <SERMS_INTERNAL_SECRET>`
- **Base URLs:** Production `https://sbsi.tech/api/{contract,vendor,serms}`

| Spec | Direction | Endpoint | Purpose |
| :--- | :--- | :--- | :--- |
| **1.1** | SERMS → CMS | `GET /api/contract/active` | Populates SERMS's searchable dropdown of active approved contracts for expense attribution. |
| **1.1b** | SERMS ↔ CMS | Vendor Reimbursement Sync | Syncs SERMS vendor reimbursement records into `vendor_reimbursements`. |
| **1.2** | SERMS → CMS | `GET /api/vendor/vendor/lookup?tin=...&name=...` | Cross-validates OCR-extracted receipt vendors against accredited CMS suppliers; flags unaccredited/inactive vendors with `requires_audit: true`. |
| **1.3** | SERMS → CMS | Recurring Expense Trigger | Converts recurring vendor expenses into draft contract onboarding requests. |

---

## 2. CMS ↔ PRS (Productivity Reports System)

- **Authentication:** `Authorization: Bearer <PRS_TO_CMS_INTEGRATION_KEY>` or `X-Integration-Secret`
- **Source of Truth:**
  - **Products (`products`):** PRS → CMS (synced hourly via `prs:sync-products` and real-time push webhooks; broadcasts SSE `prs_products_synced`).
  - **Institutions & Locations (`business_partners` + `partner_branches`):** CMS → PRS (canonical keys `bp_code` + `location_uid`; PRS handles geocoding).
  - **Contract Status:** Replay-safe bi-directional sync using `(prs_activity_id, revision)` + `event_id` UUID (`prs_closing_events`).

| Spec | Method & Path | Purpose |
| :--- | :--- | :--- |
| **Health** | `GET /api/contract/integrations/v1/prs/ping` | Connectivity & secret verification. |
| **2.1** | `GET /api/contract/integrations/v1/prs/products` & `POST .../products/sync` | Paginated product catalog and webhook push from PRS. |
| **2.2** | `GET /api/contract/integrations/v1/prs/institutions` & `/locations` | Paginated client institutions and branch locations. |
| **2.3** | `POST /api/contract/integrations/v1/prs/closing-outcomes` | Receives PRS closing outcomes (`Won`/`Approved` → `SBSI Review`, `Signed` → `Signed`, `Lost`/`Rejected` → `Rejected`). |

---

## 3. CMS ↔ TS (Technical Service)

- **Source of Truth:** CMS (`contract-management` + decrypted vendor details from `vendor-management`)
- **Authentication:** `X-Internal-Secret` or `Authorization: Bearer <TS_TO_CMS_INTEGRATION_KEY>`
- **Canonical Identifiers:** Equipment UID (`EQP-{contract_id}` or `EQP-{contract_id}-{index}` for multi-item contracts) and Customer UID (`bp_code` / `BP-{id}` / `SUP-{id}`).

| Purpose | Endpoint |
| :--- | :--- |
| **Unified Equipment + Customer Sync** | `GET /api/contract/integrations/v1/ts/sync` |
| **Equipment Feed** | `GET /api/contract/integrations/v1/ts/equipment` |
| **Customers / Vendors Feed** | `GET /api/contract/integrations/v1/ts/customers` |
| **TS Event Webhook (TS → CMS)** | `POST /api/contract/integrations/v1/ts/webhook` |
| **Outbound Contract Updates (CMS → TS)** | `NotifyTsOfContractUpdateJob` → `${TS_BASE_URL}/integrations/cms/contracts-updated` |

Supported query filters include `include_expired`, `sbsi_branch`, `serial_number`, `updated_since`, `search`, `customer_type`, and `per_page`.
