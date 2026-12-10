# Frontend & ONE UI Design System

The CMS web interface (`frontend/web`) is built with **Vue 3**, **TypeScript**, **Vite**, **Tailwind CSS v4**, **`reka-ui` / `shadcn-vue`** primitives, and **`lucide-vue-next`** icons. It is served under the base path `/cms/`.

---

## Frontend Architecture

```text
frontend/web/src/
├── views/
│   ├── admin/       # AdminDashboard, Contracts, Partners, VendorSuggestions, AuditLog, Roles, Users, SystemConfig, Notifications, Profile
│   ├── manager/     # Dashboard, ContractRequests, AmendmentRequests, Contracts, Partners, RiskAssessment, Notifications, Profile
│   ├── sales/       # SalesDashboard, ContractRequests, ContractAmendments, Contracts, Partners, Notifications, Profile
│   └── shared/      # Shared ContractEditor and cross-role components
├── components/      # Reusable UI components & shared primitives (components/shared/)
├── composables/     # API & reactive state layer (useAuth, useContractStore, useAmendmentStore, usePartners, useNotifications, useRiskAssessment, useAnalytics, useApiCache)
├── router/          # Role-guarded Vue Router definitions
├── layouts/         # Sidebar & topbar shell layouts
├── types/           # Domain TypeScript interfaces (src/types/<domain>.ts)
└── utils/           # Formatting, validation, and sanitization helpers
```

### Engineering Conventions

- **Composition API Only:** Every component uses `<script setup lang="ts">` with explicit TypeScript interfaces.
- **Composable State (No Pinia):** Shared state and API caching live in domain composables (`src/composables/use*.ts`) backed by `VITE_*_API_URL` environment variables pointing to the shared Nginx gateway.
- **Folder-Based Decomposition:** Complex views (>150 lines) are split into a thin `index.vue` shell plus focused child components (tables, dialogs, detail drawers) communicating strictly via typed props and emits.

---

## Canonical ONE UI Design System

CMS shares the **ONE UI Design System** (`docs/DESIGN.md`) across all four SBSI capstone subsystems (**CMS**, **SERMS**, **PRS**, and **TS**) to ensure a cohesive enterprise experience.

### Brand Color Palette

| Token | Hex | Usage |
| :--- | :--- | :--- |
| **Brand Navy (Primary)** | `#252578` | Primary sidebar, headers, key actions, brand identity |
| **Brand Accent Blue** | `#2E85D8` | Active navigation highlights, links, focus rings |
| **Deep Surface / Borders** | `#3A3A85`, `#4E4E91`, `#2F2F73` | Sidebar active states and dark-surface dividers |
| **Page / Card Surfaces** | `#F8F9FA`, `#FFFFFF` | Neutral canvas and elevated pure white cards |
| **Success / Approved** | `#10B981` | Approved badges, healthy metrics, success toasts |
| **Warning / Pending** | `#F59E0B` | Pending reviews, expiring soon alerts |
| **Error / Rejected** | `#EF4444` | Rejected contracts, critical risks, error states |

### Typography & Spacing

- **Primary Font (`Poppins`):** Headings, page titles, buttons, navigation items, table headers, and form labels.
- **Secondary Font (`Montserrat`):** Descriptions, helper text, subtitles, table subtext, and timestamps.
- **8px Spacing Grid:** Margins and padding adhere strictly to multiples of `8px` (`8px`, `16px`, `24px`, `32px`, `48px`), with `4px` reserved for micro-badges.

### UI & Feedback Standards

- **Icons:** Exclusively imported from `lucide-vue-next`.
- **Loading States:**
  - **Skeleton Loaders** for initial data fetching and layout rendering (tables, KPI cards, profiles).
  - **Spinner (`Loader2`)** strictly for user-triggered actions (form submissions, re-scans, file uploads).
- **Status Badges:** Always formatted in **Title Case** (`Active`, `Pending`, `Approved`, `Rejected`), never ALL-CAPS.
- **Toast Notifications:** Fixed top-right (`top: 24px; right: 24px; z-index: 1200;`), `4px` left semantic accent border, 4-second auto-dismiss that pauses on hover.
- **Sidebar Lockup:** `CONTRACT` (Poppins Bold uppercase) above `MANAGEMENT SYSTEM` (Poppins Regular).
