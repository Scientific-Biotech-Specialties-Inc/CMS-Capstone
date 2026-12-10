# Microservices & API Reference

All six CMS backend microservices are independent **Laravel** applications exposing versioned JSON REST APIs through the shared Nginx gateway (`/api/<service>/*`).

---

## Standard Laravel Response Shapes

All services follow consistent JSON response conventions:

- **Single Resource:** `{ "data": { ... } }`
- **Paginated Collection:** `{ "data": [...], "links": { ... }, "meta": { "current_page": 1, "per_page": 15, "total": ... } }`
- **Validation Error (`422`):** `{ "message": "...", "errors": { "field": ["..."] } }`
- **Unauthorized / Forbidden (`401` / `403`):** `{ "message": "Unauthenticated." }` or `{ "message": "Forbidden." }`

---

## Service Gateway Routing Map

| Service | Production Prefix (`https://sbsi.tech`) | Local Gateway (`http://localhost:5173`) | Direct Local Port |
| :--- | :--- | :--- | :--- |
| **Vendor Management** | `/api/vendor` | `/api/vendor` | `8001` |
| **Contract Management** | `/api/contract` | `/api/contract` | `8002` |
| **Search** | `/api/search` | `/api/search` | `8003` |
| **Notification** | `/api/notification` | `/api/notification` | `8004` |
| **Analytics** | `/api/analytics` | `/api/analytics` | `8005` |
| **AI Service** | `/api/ai` | `/api/ai` | `8006` |

---

## Microservice Endpoint Groups

### 1. Contract Management (`/api/contract`)
- **Contracts:** CRUD, role-scoped listing, filtering by status/category/region/SBU, renewal tracking, and workflow transitions.
- **Approvals:** Approve/reject contract requests with mandatory rejection reason and Segregation of Duties checks.
- **Amendments & Snapshots:** Create/review amendment requests (`contract_amendments`) and inspect historical versions (`contract_version_snapshots`).
- **Documents:** Upload, ClamAV malware scan status, MongoDB metadata storage, and authorized download / presigned URL streaming.
- **Lookups & Audit Logs:** Categories, regions, statuses, SBSI branches, and immutable audit log queries.
- **Subsystem Integrations:** PRS (`/integrations/v1/prs/*`), TS (`/integrations/v1/ts/*`), and SERMS (`/active`, recurring expense draft creation).

### 2. Vendor Management (`/api/vendor`)
- **Suppliers:** Accredited supplier master CRUD, TIN lookup, and status management.
- **Business Partners & Branches:** Partner profiles (`Class A / B / C`), multi-branch locations (`partner_branches`), and encrypted contact/address handling.
- **Associations & Reimbursements:** Vendor-to-contract associations (`vendor_contract_associations`) and synced SERMS vendor reimbursements (`vendor_reimbursements`).
- **Integration Endpoints:** SERMS vendor lookup (`/vendor/lookup`), PRS institution/location sync, and internal decrypted customer feeds (`/integration/customers`).

### 3. Search Service (`/api/search`)
- **Global Search:** Unified Meilisearch-backed query endpoint across contracts, business partners, and suppliers with instant typo-tolerant matching.
- **Index Synchronization:** Internal indexing hooks triggered when contract or vendor records are created or updated.

### 4. Notification Service (`/api/notification`)
- **In-App Notifications:** Per-user notification feed, read/archive/favorite state (`notification_reads`), and real-time Server-Sent Events (SSE) streaming via Redis Pub/Sub.
- **Configuration & Preferences:** Admin system-wide alert toggles (`system_configurations`) and per-user email/alert preferences (`email_preferences`).
- **Email Delivery:** Brevo SMTP integration with delivery tracking in `email_send_logs`.

### 5. Analytics Service (`/api/analytics`)
- **Descriptive Metrics:** Aggregated contract, vendor, and regional KPIs from `cms-analytics-db`.
- **Diagnostic & Predictive:** Health diagnostics, Gemini-generated executive narratives, and 30-day renewal/expiry forecasts.
- **Reports:** Asynchronous report generation (`reports`) and export tracking.

### 6. AI Service (`/api/ai`)
- **Risk Assessment:** Trigger and retrieve contract clause risk scans (`risk_assessment_results`).
- **OCR Extraction:** Extract structured fields and confidence scores from uploaded documents (`ocr_extractions`).
- **Vendor Suggestions:** Generate, list, accept, or dismiss AI-ranked vendor matches (`vendor_suggestions`) backed by `pgvector` embeddings.
- **Health Verification:** Schema and service readiness check (`GET /health/schema`).
