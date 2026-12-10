# Azure Deployment & CI/CD

The CMS production environment runs on **Azure Container Apps (ACA)**, with container images built and published to **GitHub Container Registry (`ghcr.io`)** via GitHub Actions.

---

## CI/CD Workflows (`.github/workflows/`)

| Workflow | Trigger | Purpose |
| :--- | :--- | :--- |
| **`pr-checks.yml`** | Pull Requests targeting `main` | Calls `cms-checks.yml` to validate workflows (`actionlint`) and run automated checks before merging. |
| **`deploy.yml`** | Push to `main` (or manual `workflow_dispatch`) | Runs tests, builds and publishes all 7 Docker images to `ghcr.io/scientific-biotech-specialties-inc` tagged with `:<sha>` and `:latest`, and deploys to Azure Container Apps (`rg-capstone`). |

---

## Production Container Topology (Azure Container Apps)

| ACA App Name | Container Port | Ingress | Role |
| :--- | :--- | :--- | :--- |
| `cms-web` | `5001` | **External** (`443 → 5001`) | Nginx SPA server (`/cms/`) + internal reverse proxy (`/api/*`) |
| `vendor-management` | `8000` | **Internal** (`80 → 8000`) | Laravel API (`PHP_CLI_SERVER_WORKERS=4`) |
| `contract-management` | `8000` | **Internal** (`80 → 8000`) | Laravel API + `schedule:work` + `queue:work` |
| `search` | `8000` | **Internal** (`80 → 8000`) | Laravel + Meilisearch client |
| `notification` | `8000` | **Internal** (`80 → 8000`) | Laravel + Redis SSE + Brevo SMTP |
| `ai-service` | `8000` | **Internal** (`80 → 8000`) | Laravel + Gemini + PostgreSQL (`pgvector`) |
| `analytics-service` | `8000` | **Internal** (`80 → 8000`) | Laravel + MySQL (`cms-analytics-db`) + MongoDB Atlas + Gemini |

### Internal Service Discovery

At boot, `cms-web` (`frontend/web/nginx.conf.template`) auto-detects `INTERNAL_DOMAIN` from `/etc/resolv.conf` and proxies `/api/*` traffic to `http://<service-name>${INTERNAL_DOMAIN}:80`. Keeping exact ACA app names ensures zero hardcoded IP dependencies across subscription rotations.

---

## Production Backing Stores

1. **MySQL 8:** Hosts core schemas and `cms-analytics-db`; each service's `entrypoint.sh` creates `DB_DATABASE` if missing and runs `php artisan migrate --force` when `APP_ENV=production`.
2. **PostgreSQL + `pgvector`:** Hosts `cms-ai-db` for `ai-service`.
3. **MongoDB Atlas:** Stores contract/vendor document metadata (`MONGODB_URI`, `MONGODB_DATABASE`).
4. **Redis:** Powers notification SSE Pub/Sub, queues, and caching.
5. **Meilisearch:** Powers global search indexing.
6. **Central Auth (`https://sbsi.tech`):** Verifies Passport `RS256` tokens and role permissions.

---

## Manual / Student-Subscription Re-Deployment

On school-managed Azure Student subscriptions where OIDC Entra ID federation is restricted, deployments can be completed directly after GitHub Actions publishes the GHCR images:

```powershell
az login
.\scripts\deploy-azure.ps1 -Sha <commit-sha> -ResourceGroup rg-capstone
```
