# Database Schema

The CMS uses a **polyglot persistence** strategy so transactional contract records, analytical workloads, vector embeddings, and document metadata each live in the optimal engine.

---

## Database Topology

| Database / Engine | Schema / Name | Owning Services | Purpose |
| :--- | :--- | :--- | :--- |
| **MySQL 8** | `crms-db` | `contract-management`, `vendor-management`, `notification`, `search` | Core transactional tables (contracts, amendments, suppliers, business partners, notifications, audit logs). |
| **MySQL 8** | `cms-analytics-db` | `analytics-service` | Isolated reporting schema (`aggregated_metrics`, `reports`, `audit_logs`). |
| **PostgreSQL 16 + `pgvector`** | `cms-ai-db` | `ai-service` | Risk assessments, OCR extractions, vendor suggestions, and 1536-dim vector embeddings. |
| **MongoDB Atlas** | Document Store | `contract-management`, `vendor-management`, `analytics-service` | Uploaded document metadata and flexible document attachments (replaces deprecated MySQL `documents` table). |
| **Redis** | In-Memory | `notification`, queues | Caching, Laravel queue brokering, and real-time SSE Pub/Sub. |

---

## Core Entity Relationship Overview

```mermaid
erDiagram
    contracts ||--o{ contract_amendments : "has amendments"
    contracts ||--o{ contract_version_snapshots : "preserves versions"
    contracts ||--o{ vendor_contract_associations : "linked to"
    contracts }o--|| contract_categories : "categorized by"
    contracts }o--|| contract_statuses : "workflow status"
    contracts }o--|| contract_approval_statuses : "approval status"
    contracts }o--|| contract_regions : "region"
    contracts }o--o| suppliers : "supplier"
    contracts }o--o| products : "primary product"

    business_partners ||--o{ partner_branches : "has branches"
    notifications ||--o{ notification_reads : "per-user read state"
    notifications ||--o{ email_send_logs : "email audit"
```

---

## Key Tables by Service

### Contract Management (`crms-db`)
- **`contracts`**: Central contract record (`contract_id`, `category_id`, `supplier_id`, `workflow_status_id`, `approval_status_id`, `region_id`, `prs_activity_id`, `product_id`, `product_snapshot`, `bp_name`, `sbu_number`, `item_code`, `serial_number`, `sbsi_branch`, `start_date`, `end_date`, `rejection_reason`, `created_by`).
- **`products`**: Local product catalog synced from PRS (`prs_product_id`, `item_code`, `serial_number`, `product_name`, `sbu_number`, `sbu`, `brand`, `model`).
- **`contract_amendments`**: Pending/approved contract modification requests with `version`, `reason`, `status`, `approved_by`, and MongoDB `document_ids`.
- **`contract_version_snapshots`**: Immutable point-in-time snapshots of prior contract versions created upon amendment approval.
- **`prs_closing_events`**: Idempotency log (`event_id` UUID, `(prs_activity_id, revision)`) preventing duplicate or echoed PRS status updates.
- **`audit_logs`**: Full change tracking (`action`, `entity_type`, `entity_id`, `old_data`, `new_data`, `user_id`, `user_name`, `user_email`, `user_department`).

### Vendor Management (`crms-db`)
- **`suppliers`**: Accredited suppliers (`supplier_name`, `tin_number`, `industry`, `region`, `status`, `contact_person`).
- **`business_partners`**: Client institutions (`bp_code`, `prs_institution_id`, `partner_name`, `class_tier` `Class A | B | C`, encrypted `address`, `email`, `contact_number`).
- **`partner_branches`**: Multi-branch client locations (`location_uid`, `partner_id`, `prs_branch_id`, `branch_name`, encrypted `address`, `sbsi_branch`, `is_primary`).
- **`vendor_contract_associations`**: Many-to-many link between `supplier`/`partner` and `contracts`.
- **`vendor_reimbursements`**: Synced SERMS expense/reimbursement records linked to vendors and optional contracts.

### Notification Service (`crms-db`)
- **`notifications`**, **`notification_reads`**, **`email_send_logs`** (encrypted `recipient_email`), **`system_configurations`**, **`email_preferences`**, and **`audit_logs`**.

### Analytics Service (`cms-analytics-db`)
- **`aggregated_metrics`**: Time-series KPI snapshots (`metric_type`, `source_service`, `source_record_id`, `metric_value`, `metric_date`, `metadata`).
- **`reports`**: Generated report jobs (`report_type`, `parameters`, `file_path`, `status`, `generated_by`).

### AI Service (`cms-ai-db` — PostgreSQL + `pgvector`)
- **`risk_assessment_results`**: `risk_score`, `risk_level` (`low`, `medium`, `high`, `critical`), JSONB `findings`, `status`.
- **`ocr_extractions`**: JSONB `extracted_fields`, `confidence_score`, `status`.
- **`vendor_suggestions`**: Ranked supplier/partner matches (`suggestion_score`, `suggestion_reason`, `status`).
- **`embeddings`**: `entity_type` (`document` or `vendor`), `entity_id`, `embedding vector(1536)`, `model_name`.

---

## Cross-Service Referential Integrity

Because Analytics (`cms-analytics-db`), AI (`cms-ai-db`), and Auth (`auth-service`) reside in separate database instances/engines, cross-service references (`created_by`, `user_id`, `contract_id` in AI/Analytics) are maintained as **indexed soft/logical references** validated at the API layer rather than cross-database foreign keys.
