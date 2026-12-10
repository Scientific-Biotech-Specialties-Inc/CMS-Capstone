# Contract Management System (CMS Capstone)

Welcome to the official technical and user documentation for the **Contract Management System (CMS / CRMS)** built for **Scientific Biotech Specialties, Inc. (SBSI)**.

---

## Executive Overview

**Scientific Biotech Specialties, Inc. (SBSI)** is a leading Philippine distributor of *in vitro* diagnostic (IVD) instruments, reagents, consumables, industrial QA instrumentation, and healthcare IT solutions (LIS, BBIS, MIS) serving hospitals, clinical laboratories, and industrial facilities across Luzon, Visayas, and Mindanao.

The **Contract Management System (CMS)** centralizes SBSI's end-to-end contract lifecycle, vendor and business partner management, document versioning, multi-level approvals, AI-assisted risk assessment, and operational analytics — seamlessly integrated with SBSI's broader enterprise ecosystem (**Auth**, **SERMS**, **PRS**, and **TS**).

### Core Capabilities

| Capability | Description |
| :--- | :--- |
| **Contract Repository & Lifecycle** | End-to-end contract drafting, multi-item equipment/product binding, amendment versioning (`contract_version_snapshots`), renewal tracking, and audit logging. |
| **Role-Based Approval Workflows** | Dedicated workspaces for **Admin**, **Manager**, and **Sales** roles with structured approval states (`Pending`, `Approved`, `Rejected`) and execution workflow tracking. |
| **Vendor & Business Partner Master** | Unified management of suppliers, business partners (`Class A / B / C`), multi-branch locations (`partner_branches`), and vendor-to-contract associations. |
| **AI Risk Assessment & OCR** | Automated contract clause risk scanning, OCR field extraction, semantic embeddings (`pgvector`), and AI-powered vendor suggestions. |
| **Analytics & Reporting** | Descriptive, diagnostic, and 30-day predictive analytics backed by a dedicated analytics schema and AI-assisted narrative insights. |
| **Global Search & Real-Time Alerts** | Fast full-text search via **Meilisearch**, plus real-time Server-Sent Events (SSE) notifications and email expiry/renewal alerts. |
| **Cross-Subsystem Integration** | Bi-directional REST/webhook integrations with **SERMS** (reimbursements & vendor validation), **PRS** (products, institutions, closing outcomes), and **TS** (equipment & customer sync). |

---

## Technology Stack

- **Frontend:** Vue 3 (`<script setup>`), TypeScript, Vite, Tailwind CSS v4, `reka-ui` / `shadcn-vue`, `lucide-vue-next` (ONE UI Design System)
- **Backend Microservices:** 6 independent Laravel (PHP) services (`contract-management`, `vendor-management`, `search`, `notification`, `analytics-service`, `ai-service`)
- **Data & Infrastructure:** MySQL 8 (`crms-db`, `cms-analytics-db`), PostgreSQL 16 + `pgvector` (`cms-ai-db`), MongoDB Atlas (document metadata), Redis (cache, queues, SSE Pub/Sub), Meilisearch, optional ClamAV antivirus scanning
- **Gateway & Deployment:** Shared Nginx Reverse Proxy (`capstone-auth-module` locally; `https://sbsi.tech` in production), Docker Compose, GitHub Actions CI/CD, and Azure Container Apps (ACA)

---

## Documentation Map

- **Getting Started:** System architecture, local Docker setup, and environment configuration.
- **User Guide:** Role-based workflows, contract lifecycle, AI risk assessment, and analytics.
- **Technical Reference:** Frontend architecture, ONE UI design system, microservices API reference, database schema, and security controls.
- **Subsystem Integrations:** Shared Gateway, SERMS, PRS, and Technical Service (TS) integration specifications.
- **Deployment & Verification:** Azure Container Apps deployment, automated E2E testing, and data validation deliverables.
