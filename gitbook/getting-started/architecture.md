# System Architecture

The Contract Management System (CMS) uses a **microservices architecture** composed of a Vue 3 Single-Page Application (SPA), six independent Laravel backend services, and specialized relational, vector, document, cache, and search stores. All services communicate over a shared Docker network (`shared-capstone-network`) behind a unified Nginx reverse proxy.

---

## High-Level Architecture Diagram

```mermaid
flowchart TD
    User["Browser / Client"] --> Gateway["Shared Nginx Gateway (localhost:5173 / https://sbsi.tech)"]

    subgraph Frontend ["Frontend Layer"]
        Gateway -- "/cms/" --> CMSWeb["Vue 3 SPA (cms-web :5001)"]
        Gateway -- "/" --> AuthUI["Auth Portal UI (:5000)"]
    end

    subgraph CoreServices ["CMS Microservices (Laravel)"]
        Gateway -- "/api/auth" --> AuthAPI["Auth Service (:8000)"]
        Gateway -- "/api/vendor" --> VendorSvc["vendor-management (:8001)"]
        Gateway -- "/api/contract" --> ContractSvc["contract-management (:8002)"]
        Gateway -- "/api/search" --> SearchSvc["search (:8003)"]
        Gateway -- "/api/notification" --> NotifSvc["notification (:8004)"]
        Gateway -- "/api/analytics" --> AnalyticsSvc["analytics-service (:8005)"]
        Gateway -- "/api/ai" --> AISvc["ai-service (:8006)"]
    end

    subgraph DataStores ["Data & Infrastructure Layer"]
        MySQL[("MySQL 8: crms-db & cms-analytics-db")]
        Postgres[("PostgreSQL 16 + pgvector: cms-ai-db")]
        Mongo[("MongoDB Atlas: Document Metadata")]
        Redis[("Redis: Cache, Queues & SSE Pub/Sub")]
        Meili[("Meilisearch: Global Search Index")]
        ClamAV["ClamAV (Optional Antivirus Sidecar)"]
    end

    VendorSvc --> MySQL
    ContractSvc --> MySQL
    ContractSvc --> Mongo
    ContractSvc --> ClamAV
    NotifSvc --> MySQL
    NotifSvc --> Redis
    SearchSvc --> Meili
    AnalyticsSvc --> MySQL
    AnalyticsSvc --> Mongo
    AISvc --> Postgres
```

---

## Service Responsibilities

| Service | Container / Port | Database / Store | Core Responsibility |
| :--- | :--- | :--- | :--- |
| **Web Frontend (`web`)** | `cms-web` (`5001`) | None (API-backed) | Vue 3 + Vite SPA served under `/cms/` implementing the ONE UI Design System. |
| **Vendor Management** | `vendor-management` (`8001`) | MySQL (`crms-db`) | Suppliers, business partners, branch locations, vendor-contract links, and SERMS vendor reimbursements. |
| **Contract Management** | `contract-management` (`8002`) | MySQL (`crms-db`), MongoDB Atlas, ClamAV | Contract CRUD, document uploads & versioning, amendments, approval & workflow engine, audit logs, and PRS/TS/SERMS hooks. |
| **Search Service** | `search` (`8003`) | Meilisearch | Indexes contracts and vendors for fast global search across the CMS UI. |
| **Notification Service** | `notification` (`8004`) | MySQL (`crms-db`), Redis | Real-time SSE in-app notifications, email dispatch logs, user preferences, and scheduled expiry/renewal reminders. |
| **Analytics Service** | `analytics-service` (`8005`) | MySQL (`cms-analytics-db`), MongoDB Atlas | Aggregated KPIs, descriptive/diagnostic/predictive analytics, report generation, and AI-assisted narrative summaries. |
| **AI Service** | `ai-service` (`8006`) | PostgreSQL (`cms-ai-db` + `pgvector`) | Contract risk assessment scanning, OCR field extraction, 1536-dim semantic embeddings, and vendor matching suggestions. |

---

## Repository Structure

```text
CRMS-Capstone/
├── frontend/
│   └── web/                  # Vue 3 + Vite + TypeScript + Tailwind v4 SPA
├── services/
│   ├── ai-service/           # Laravel: Risk assessment, OCR, embeddings, vendor suggestions
│   ├── analytics-service/    # Laravel: Aggregated metrics, reports, predictive analytics
│   ├── contract-management/  # Laravel: Contracts, amendments, approvals, documents, queues
│   ├── notification/         # Laravel: In-app SSE alerts, email logs, reminders
│   ├── search/               # Laravel: Meilisearch indexing & global query API
│   └── vendor-management/    # Laravel: Suppliers, business partners, branches
├── scripts/                  # Legacy-to-new data sync & Azure Container Apps deploy scripts
├── docs/                     # Internal engineering specs, schema, audits, and deliverables
├── gitbook/                  # Public GitBook documentation (synced via Git Sync)
├── docker-compose.yml        # Local development orchestration
└── docker-compose.prod.yml   # Production container composition
```

---

## Cross-Service Communication Patterns

1. **Client-to-Service:** All frontend API calls go through the Nginx gateway (`/api/{vendor,contract,search,notification,ai,analytics}`) carrying Bearer tokens issued by the central Auth service.
2. **Service-to-Service (Internal):** Internal calls use shared secret headers (`X-Internal-Secret`) and, where needed, inter-service encryption (`INTERNAL_ENCRYPTION_KEY`) to exchange decrypted vendor/contract payloads safely.
3. **Asynchronous Queues & Schedulers:** Laravel queue workers and schedulers (`queue:work`, `schedule:work`) process malware scans, email delivery, expiry alerts, and outbound webhooks to PRS, SERMS, and TS without blocking user requests.
