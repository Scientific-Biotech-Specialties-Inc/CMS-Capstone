# Shared Nginx Gateway

All SBSI capstone subsystems share a single **Nginx Reverse Proxy** gateway that acts as the unified entry point for browsers and cross-subsystem API calls.

- **Local Development:** `http://localhost:5173` (provided by the sibling `capstone-auth-module` repository)
- **Production:** `https://sbsi.tech` (central Front Door / `auth-proxy` routing `/cms/` and `/api/*` to `cms-web`)

---

## Gateway Routing Topology

```mermaid
graph TD
    Client["Browser / External Subsystem"] --> Nginx["Shared Nginx Gateway (:5173 / sbsi.tech)"]

    subgraph AuthModule ["Auth Module"]
        Nginx -- "/" --> WebUI["Auth Portal UI (:5000)"]
        Nginx -- "/api/auth" --> AuthAPI["Auth API (:8000)"]
    end

    subgraph CMSCapstone ["CMS Capstone"]
        Nginx -- "/cms/" --> CMSWeb["CMS Vue 3 SPA (:5001)"]
        Nginx -- "/api/vendor" --> VendorSvc["vendor-management (:8001)"]
        Nginx -- "/api/contract" --> ContractSvc["contract-management (:8002)"]
        Nginx -- "/api/search" --> SearchSvc["search (:8003)"]
        Nginx -- "/api/notification" --> NotifSvc["notification (:8004)"]
        Nginx -- "/api/analytics" --> AnalyticsSvc["analytics-service (:8005)"]
        Nginx -- "/api/ai" --> AISvc["ai-service (:8006)"]
    end
```

---

## Key Architectural Benefits

- **Unified Origin:** Eliminates cross-origin cookie/CORS friction between Auth and CMS by serving both under a single domain and port.
- **Internal Service Discovery:** Containers communicate on the external Docker network `shared-capstone-network` locally, or via Azure Container Apps internal ingress (`http://<service-name>${INTERNAL_DOMAIN}:80`) in production.
- **Centralized SSL Termination:** TLS certificates are managed once at the gateway edge rather than per microservice.
- **Subsystem Coexistence:** Auth, CMS, SERMS, PRS, and TS operate under clean path prefixes (`/cms/`, `/api/contract`, `/api/prs`, `/api/serms`, `/api/ts`) as one cohesive platform.
