# AI Risk Assessment & Analytics

Beyond core contract storage and workflows, CMS Capstone includes two dedicated intelligence microservices — **`ai-service`** and **`analytics-service`** — that help SBSI identify contractual risks, discover optimal vendors, and forecast operational trends.

---

## 1. AI Risk Assessment (`ai-service`)

Powered by **Laravel + PostgreSQL (`pgvector`) + Google Gemini**, the AI service analyzes uploaded contract documents against SBSI-relevant compliance and commercial risk criteria (such as FDA/regulatory import obligations, equipment warranty/SLA terms, liability caps, and LIS/BBIS/MIS data-handling clauses).

### Capabilities

- **Automated Risk Scanning:**
  - Accessible from any contract detail page (`/cms/admin/contracts/:id/risk-assessment` or Manager equivalent).
  - Generates a numerical `risk_score`, categorized `risk_level` (`Low`, `Medium`, `High`, `Critical`), and structured clause-level `findings` stored in `risk_assessment_results`.
  - Users can trigger on-demand re-scans (**Re-run Scan**) after uploading revised contract documents.
- **OCR Field Extraction (`ocr_extractions`):**
  - Extracts structured metadata (dates, partner names, item codes, key clauses) from uploaded PDF/DOCX/scanned contract files along with a `confidence_score`.
- **Semantic Embeddings (`embeddings`):**
  - Stores 1536-dimensional `pgvector` embeddings for documents and vendors to support semantic similarity search and intelligent matching.
- **AI Vendor Suggestions (`vendor_suggestions`):**
  - Recommends candidate suppliers and business partners matched to contract requirements, scored with a `suggestion_score` and human-readable `suggestion_reason`.
  - Admins can review, **Accept**, or **Dismiss** suggestions directly from the **Vendor Suggestions** workspace.

---

## 2. System Analytics (`analytics-service`)

Backed by its own dedicated MySQL schema (`cms-analytics-db`) and MongoDB Atlas integration, the Analytics module isolates reporting workloads from transactional contract tables.

### Analytics Tabs

| Tab | Focus | Key Insights |
| :--- | :--- | :--- |
| **Descriptive** | *What happened?* | Contract volume by status, category, and SBSI region (Luzon, Visayas, Mindanao); active vs. expiring counts; vendor distribution. |
| **Diagnostic Health Report** | *Why did it happen?* | Bottleneck detection in approval queues, rejection trends, vendor compliance flags, and AI-generated Gemini diagnostic narratives. |
| **Predictive 30-Day Forecast** | *What is coming next?* | 30-day renewal workload projections, anticipated expiry spikes, and proactive capacity recommendations. |

### Report Generation

- Metrics are materialized into `aggregated_metrics` with soft cross-service references (`source_service`, `source_record_id`).
- Exportable reports are tracked in the `reports` table (`pending`, `generated`, `failed`) with full audit trails in `audit_logs`.
