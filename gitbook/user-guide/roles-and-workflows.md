# Roles & Contract Workflows

The Contract Management System organizes workspaces and permissions around three primary operational roles: **Admin**, **Manager**, and **Sales**.

---

## Role-Based Workspaces

| Role | Primary Route Scope | Core Capabilities |
| :--- | :--- | :--- |
| **Admin** | `/cms/admin/*` | Full system oversight: Dashboard, Contracts, Partners & Suppliers, AI Vendor Suggestions, System Analytics, Notifications, Users & Roles, System Configuration, and Audit Logs. |
| **Manager** | `/cms/manager/*` | Operational review & approvals: Dashboard, Contract Requests (approve/reject), Amendment Requests (approve/reject), Contracts Repository, Partners, AI Risk Assessment review, and Notifications. |
| **Sales** | `/cms/sales/*` | Contract initiation & tracking: Dashboard, Draft & Submit Contract Requests, Submit Contract Amendments, View Assigned Contracts, Business Partners, and Notifications. |

> **Segregation of Duties:** Sales users create and submit contract/amendment requests and can only access contracts within their authorized scope, while approval decisions (`Approved` / `Rejected`) are enforced for authorized approvers with full audit logging.

---

## Contract Lifecycle Workflow

```mermaid
flowchart LR
    Draft["1. Draft / Request Created (Sales or PRS Closing)"] --> Pending["2. Pending Approval"]
    Pending -->|Rejected| Rejected["Rejected (With Reason)"]
    Pending -->|Approved| Review["3. SBSI Review / Active Workflow"]
    Review --> Signed["4. Signed & Active"]
    Signed --> Amendment["Amendment Request (New Version)"]
    Amendment -->|Approved| Snapshot["Version Snapshot Created"]
    Snapshot --> Signed
    Signed --> Expiring["Expiring Soon / Renewal Alert"]
```

### Key Stages

1. **Creation & Drafting:**
   - Sales staff create contract requests via the guided **Contract Editor**, attaching business partner/supplier details, SBU numbers, product/equipment items (`products` catalog synced from PRS), start/end dates, and supporting documents.
   - Contracts can also be initiated automatically from **PRS Closing Outcomes** or **SERMS recurring expense alerts**.
2. **Approval Decision (`approval_status`):**
   - Managers review pending contract requests, inspect attached documents and AI risk scores, and either **Approve** or **Reject** (with a mandatory rejection reason).
3. **Execution Workflow (`workflow_status`):**
   - Approved contracts progress through configurable workflow stages (e.g., `SBSI Review` → `Signed`), tracked in the Workflow Tracker UI.
4. **Amendments & Versioning:**
   - Modifications to active contracts are submitted as **Contract Amendments** (`contract_amendments`).
   - Upon approval, the system preserves the prior state in `contract_version_snapshots` so every historical version and its attached MongoDB documents remain auditable.
5. **Expiry & Renewal Monitoring:**
   - The `notification` service monitors upcoming contract expiration dates and dispatches real-time in-app notifications (SSE) and email reminders according to `system_configurations` and user `email_preferences`.

---

## Vendor & Business Partner Management

The CMS distinguishes between two vendor entities managed in `vendor-management`:

- **Suppliers (`suppliers`):** Equipment, reagent, and consumable providers tracked with TIN numbers, accreditation status, industry, region, and SERMS reimbursement history.
- **Business Partners (`business_partners` & `partner_branches`):** Hospitals, clinical laboratories, and industrial clients classified by tier (`Class A`, `Class B`, `Class C`) with multi-branch locations (`location_uid`) synchronized with PRS and Technical Service (TS).
