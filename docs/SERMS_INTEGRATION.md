# CMS <-> SERMS Integration Guide

**Subsystems:** CMS (Contract Management System) <-> SERMS (Sales Expense & Reimbursement Management System)  
**Coverage:** Spec 1.1 (Active Contracts & Expense Attribution), Spec 1.1b (Vendor Reimbursement Sync), Spec 1.2 (Vendor Master Validation & Suggested Vendor Onboarding), Spec 1.3 (Recurring Expense -> Draft Contract Request)

---

## 1. Gateway, Environment & Authentication

All CMS <-> SERMS traffic routes through the centralized `auth_module` Nginx gateway in production, with direct service ports available for local Docker/port-forwarded testing:

| Direction | Production Gateway Base URL | Local Gateway (`:5173`) / Direct Service |
| :--- | :--- | :--- |
| **SERMS -> CMS (`contract-management`)** | `https://sbsi.tech/api/contract` | `http://localhost:5173/api/contract` or `http://127.0.0.1:8002/api` |
| **SERMS -> CMS (`vendor-management`)** | `https://sbsi.tech/api/vendor` | `http://localhost:5173/api/vendor` or `http://127.0.0.1:8001/api` |
| **CMS -> SERMS (`serms`)** | `https://sbsi.tech/api/serms` | `http://localhost:5173/api/serms` or tunnel/service URL |

### Shared Secret Header
- **Required Header:** `X-Internal-Secret: <SERMS_INTERNAL_SECRET>`
- **Accepted CMS Env Keys:** `SERMS_INTERNAL_SECRET` (primary cross-subsystem key, stored in `services/vendor-management/.env` locally and `secretref:serms-internal-secret` in Azure across `contract-management`, `vendor-management`, and `analytics-service`) or `INTERNAL_SERVICE_SECRET` (internal service fallback).
- **Failure Response:** Missing or invalid `X-Internal-Secret` returns `HTTP 401` (`{"message": "Unauthorized internal request."}`).
- **CMS Outbound Env Vars (Configured on Azure):**
  - `SERMS_SERVICE_URL=https://sbsi.tech/api/serms`
  - `SERMS_INTERNAL_SECRET=secretref:serms-internal-secret`

---

## 2. SERMS -> CMS Endpoints (Implemented in CMS)

### 2.1 Active Approved Contracts (`1.1`)

Used by SERMS for its searchable contract/client dropdown when attributing reimbursable expenses to an active contract.

- **Endpoint:** `GET /api/contract/active` *(alias: `GET /api/contract/internal/contracts/active`)*
- **Query Parameters:**
  - `search` *(optional, string)* — case-insensitive match against `contract_code`, `bp_name`, `item_code`, `sbu_number`
  - `limit` *(optional, integer, default `100`, clamped `1..200`)*
- **Response (`200 OK`):**
```json
{
  "data": [
    {
      "contract_id": 112,
      "contract_code": "CTR-6BO6CG",
      "client_name": "St. Luke's Medical Center",
      "category": "Supply Contract",
      "sbu_number": "SBU-117",
      "item_code": "ITM-1176",
      "contract_value": 1500000.0,
      "start_date": "2026-12-01",
      "end_date": "2027-12-01",
      "status": "Approved"
    }
  ]
}
```

---

### 2.2 Vendor Master Lookup (`1.2`)

Cross-validates OCR-extracted vendor TIN and name from SERMS against CMS accredited suppliers.

- **Endpoint:** `GET /api/vendor/vendor/lookup` *(alias: `GET /api/vendor/internal/vendors/lookup`)*
- **Query Parameters** *(at least one required; missing both returns `422`)*:
  - `tin` *(optional, string)* — exact TIN or digits-only normalized match (checked first)
  - `name` *(optional, string)* — exact case-insensitive match first, falling back to `LIKE %name%` *(Note: parameter is `name`, not `vendor_name`)*
- **Response (`200 OK`):**
  - `requires_audit` is `true` when the vendor is unmatched, flagged (`is_flagged`), inactive (`status !== 'Active'`), or not accredited (`!is_accredited`).
```json
{
  "data": {
    "matched": true,
    "match_type": "tin",
    "requires_audit": false,
    "is_accredited": true,
    "is_flagged": false,
    "status": "Active",
    "default_expense_category": "Equipment Maintenance",
    "supplier_id": 4,
    "supplier_name": "Metro Lab Supplies Inc.",
    "tin_number": "001-234-567-000"
  }
}
```
When no supplier matches, `matched` is `false`, `requires_audit` is `true`, and all supplier fields are `null`.

---

### 2.3 Suggest Unlisted Vendor for Onboarding (`1.2`)

Allows SERMS to submit a verified unaccredited merchant into CMS's suggested vendor review queue.

- **Endpoint:** `POST /api/vendor/internal/vendors/suggest`
- **Request Body:**
  - `vendor_name` *(required, string, max 255)*
  - `tin_number` *(optional, string, max 100)*
  - `industry`, `region`, `default_expense_category` *(optional, string, max 100)*
  - `contact_person` *(optional, string, max 255)*
  - `contact_number` *(optional, string, max 100)*
  - `email` *(optional, valid email, max 255)*
  - `address` *(optional, string)*
  - `source_receipt_id` *(optional, string, max 100)*
  - `submitted_by` *(optional, integer)*
- **Responses:**
  - `201 Created` — new `SuggestedVendor` record created (`source_system: "SERMS"`, `status: "Pending"`)
  - `200 OK` — returns existing `Pending` `SuggestedVendor` with matching `tin_number`
  - `409 Conflict` — vendor already exists in CMS `suppliers` master list (includes `supplier_id`)
  - `422 Unprocessable Entity` — validation errors

```json
{
  "vendor_name": "New Field Service Co.",
  "tin_number": "555-666-777-000",
  "industry": "Field Engineering",
  "contact_person": "Juan Dela Cruz",
  "contact_number": "09171234567",
  "email": "billing@newfield.ph",
  "address": "Makati City",
  "region": "Luzon",
  "default_expense_category": "Field Service",
  "source_receipt_id": "RCP-9001",
  "submitted_by": 42
}
```

> CMS reviewers approve/reject queued suggestions via authenticated CMS routes: `GET /api/vendor/suggested-vendors`, `POST /api/vendor/suggested-vendors/{id}/approve`, and `POST /api/vendor/suggested-vendors/{id}/reject`.

---

### 2.4 Forward Recurring Expense History -> Draft Contract (`1.3`)

Converts a recurring SERMS purchase summary into an editable `Draft` contract in `contract-management` with attached supporting expense history.

- **Endpoint:** `POST /api/contract/internal/contract-requests/from-serms`
- **Request Body:**
  - `vendor_name` *(required, string, max 255)*
  - `service_description` *(required, string, max 2000)*
  - `occurrence_count` *(required, integer >= 1)*
  - `total_spend` *(required, numeric >= 0)*
  - `period_start`, `period_end` *(required, date)*
  - `tin_number` *(optional, string, max 100)*
  - `category` *(optional, string, max 255 — defaults to `Service Agreement`)*
  - `region` *(optional, string, max 100 — defaults to `Luzon`)*
  - `source_reference_id` *(optional, string, max 100)*
  - `forwarded_by` *(optional, integer)*
  - `forwarded_by_name` *(optional, string, max 255)*
  - `expense_items` *(optional, array)*
- **Example Request & Response (`201 Created`):**
  Creates a `Draft` contract (`source_system: "SERMS"`, `item_code: "SERMS-REC"`, `sbu_number: "SERMS"`, `execution_required: true`, `supporting_expense_summary` populated):
```json
{
  "data": {
    "contract_id": 88,
    "contract_code": "CTR-X9K2M1",
    "client_name": "Metro Calibration Services",
    "contract_value": 80000.0,
    "source_system": "SERMS",
    "source_reference_id": "SERMS-REC-42",
    "supporting_expense_summary": {
      "vendor_name": "Metro Calibration Services",
      "tin_number": "111-222-333-000",
      "occurrence_count": 4,
      "total_spend": 80000.0,
      "period_start": "2026-01-01",
      "period_end": "2026-10-31",
      "forwarded_by_name": null,
      "expense_items": [
        { "date": "2026-02-10", "amount": 20000.0, "reference": "RMB-101" },
        { "date": "2026-05-12", "amount": 20000.0, "reference": "RMB-204" }
      ]
    },
    "approval_status": "Draft",
    "workflow_status": null
  }
}
```

### 2.5 Reimbursement Push Webhook (Optional Instant Sync — `1.1b`)

Instead of waiting for CMS's pull-on-demand sync or 20s open-tab poll, SERMS can push created or updated reimbursements immediately:

- **Endpoint:** `POST /api/vendor/internal/reimbursements/webhook` *(alias: `POST /api/vendor/internal/reimbursements/sync`)*
- **Header:** `X-Internal-Secret: <SERMS_INTERNAL_SECRET>`
- **Request Body:** A single reimbursement object or `{ "data": [ ... ] }` / `{ "reimbursements": [ ... ] }` using the same fields as Section 3.1 (`reimbursement_id`, `reference_no`, `tin_number` / `tin_id`, `vendor_name`, `category`, `description`, `amount`, `status`, `employee_name`, `contract_id`, `expense_date`, `created_at`).
- **Behavior:** Matches Suppliers (`tin_number` / `supplier_name`) and Business Partners (`tin_id` / `partner_name`), upserts idempotently into CMS, and broadcasts an SSE `serms_reimbursement_synced` event so open Partner/Supplier detail pages refresh immediately without a manual page reload.

---

## 3. CMS -> SERMS Endpoints (Consumed by CMS)

All outbound calls include `Accept: application/json`, `X-Internal-Secret: <SERMS_INTERNAL_SECRET>`, `connectTimeout(5)`, and `timeout(10)`, degrading gracefully to cached/zero values if SERMS is offline.

### 3.1 Vendor Reimbursement Sync (`1.1b` — `vendor-management`)

Called by `SermsReimbursementService::syncForVendor(...)` when opening vendor reimbursement history (`GET /api/vendor/suppliers/{id}/reimbursements` or `/partners/{id}/reimbursements`).  
*(Note: CMS queries `tin` and `vendor_name` in two separate GET requests and deduplicates locally by `serms_reimbursement_id`.)*

- **Expected SERMS Endpoint:** `GET https://sbsi.tech/api/serms/internal/reimbursements/by-vendor`
- **Query Params:** `?tin=...` or `?vendor_name=...`
- **Expected Response (`200 OK`):**
```json
{
  "data": [
    {
      "reimbursement_id": 501,
      "reference_no": "RMB-2026-0501",
      "tin_number": "001-234-567-000",
      "vendor_name": "Metro Lab Supplies Inc.",
      "category": "Spare Parts",
      "description": "Replacement reagent pump",
      "amount": 12500.0,
      "status": "Approved",
      "employee_name": "Juan Dela Cruz",
      "contract_id": 112,
      "expense_date": "2026-11-20",
      "created_at": "2026-11-21T08:30:00Z"
    }
  ]
}
```
Rows without a positive integer `reimbursement_id` are ignored during sync.

---

### 3.2 Contract Expense Attribution (`analytics-service`)

Called by `MetricsClient::sermsExpensesByContract()` for `ContractMarginService`, `DescriptiveAggregationService`, and `GET /api/analytics/analytics/contract-margins` to compute burn rate and True Net Contract Margin.

- **Expected SERMS Endpoint:** `GET https://sbsi.tech/api/serms/internal/expenses/by-contract`
- **Optional Helper:** `GET https://sbsi.tech/api/serms/internal/contracts/{contractId}/expenses` *(defined on `MetricsClient::sermsContractExpenses()`, not required by `/analytics/contract-margins`)*
- **Expected Response (`200 OK`):**
```json
{
  "data": [
    {
      "contract_id": 112,
      "total_expenses": 48500.0,
      "breakdown": {
        "travel": 12000.0,
        "spare_parts": 25000.0,
        "field_service": 11500.0,
        "other": 0.0
      }
    }
  ]
}
```

---

## 4. Quick Smoke Test (PowerShell)

Run with `$env:SERMS_SECRET` loaded from `services/vendor-management/.env` (`SERMS_INTERNAL_SECRET`):

```powershell
$headers = @{
  'X-Internal-Secret' = $env:SERMS_SECRET
  'Accept'            = 'application/json'
}

# 1. SERMS -> CMS (inbound)
Invoke-RestMethod -Uri 'https://sbsi.tech/api/contract/active' -Headers $headers
Invoke-RestMethod -Uri 'https://sbsi.tech/api/vendor/vendor/lookup?name=St' -Headers $headers

# 2. CMS -> SERMS (outbound)
Invoke-RestMethod -Uri 'https://sbsi.tech/api/serms/internal/reimbursements/by-vendor?vendor_name=St' -Headers $headers
Invoke-RestMethod -Uri 'https://sbsi.tech/api/serms/internal/expenses/by-contract' -Headers $headers
```
