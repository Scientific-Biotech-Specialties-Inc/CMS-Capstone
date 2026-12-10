# Security & Compliance

Because the CMS handles confidential supplier agreements, business partner PII, and financial contract values, the architecture incorporates defense-in-depth controls aligned with **OWASP Top 10 (2021)**, **SOC2**, and **SOX 404** principles.

---

## 1. Authentication & Role-Based Access Control (RBAC)

- **Centralized OAuth2 / Passport Auth:** Users authenticate once through the shared Auth portal (`capstone-auth-module` / `https://sbsi.tech`).
- **Token & Permission Verification:** Backend services verify incoming `RS256` Bearer tokens against the Auth service (`POST /api/internal/verify-token`) to enforce granular permissions (`cms.contracts.view`, `cms.contracts.approve`, etc.).
- **Object-Level Authorization (BOLA Prevention):**
  - Sales users are scoped to their own authored contracts (`created_by === auth_id`) across viewing, editing, deleting, and document downloads.
  - Sensitive configuration endpoints (e.g., notification `system-config`) and amendment approval actions require explicit role/permission middleware.
- **Segregation of Duties (Four-Eyes Principle):** Contract creators cannot self-approve their own high-risk contracts or amendments.

---

## 2. Cryptographic & Data Confidentiality Controls

- **Field-Level Encryption at Rest:** Sensitive columns — including business partner addresses, branch addresses, contact details, and notification recipient emails — are encrypted via Laravel `CryptCast` using a synchronized 32-byte `FIELD_ENCRYPTION_KEY`.
- **Inter-Service Security:**
  - Service-to-service and cross-subsystem APIs authenticate via shared secret headers (`X-Internal-Secret` / `Authorization: Bearer <integration-key>`) validated using constant-time comparison (`hash_equals()`).
  - Separate `INTERNAL_ENCRYPTION_KEY` protects inter-service payloads when exchanging decrypted partner data.
- **Secret Hygiene:** All `.env` files are git-ignored; production secrets are managed through Azure Container Apps secret references (`secretref:*`).

---

## 3. Input Integrity, XSS & Malware Protection

- **Malware Scanning (ClamAV):** Uploaded contract documents can be scanned asynchronously by the `clamav` antivirus sidecar before distribution (`scanning` Docker profile).
- **Frontend Sanitization:** Document previews (such as DOCX rendering) and user-supplied fields are sanitized against DOM/stored XSS.
- **Strict Validation & Rate Limiting:** Laravel Form Requests enforce strict schemas, and API routes apply throttling to protect heavy endpoints (OCR, AI scans, file uploads).

---

## 4. Immutable Audit Logging

Every core microservice (`contract-management`, `vendor-management`, `notification`, `analytics-service`, `ai-service`) maintains an `audit_logs` table capturing:
- `action` (`created`, `updated`, `deleted`)
- `entity_type` & `entity_id`
- Before/after snapshots (`old_data`, `new_data`)
- Actor metadata (`user_id`, `user_name`, `user_email`, `user_department`) and timestamp (`performed_at`)
