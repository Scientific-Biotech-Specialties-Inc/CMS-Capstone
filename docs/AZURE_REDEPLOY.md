# CMS Azure Container Apps Re-Deployment Guide

Canonical runbook for AI agents and developers deploying or re-deploying the CMS subsystem onto an Azure Container Apps (ACA) environment (including moving between Azure Student subscriptions).

## 1. Container Inventory & Ingress Topology

CI (`.github/workflows/deploy.yml`) builds and pushes 7 images on every `main` push to `ghcr.io/scientific-biotech-specialties-inc`:

| ACA App Name | GHCR Image | Container Port | Ingress | Notes |
|---|---|---|---|---|
| `cms-web` | `cms-web:<sha>` | `5001` | **External** (port 443 -> target `5001`) | Nginx gateway serving `/cms/` and proxying `/api/*` |
| `vendor-management` | `cms-vendor-management:<sha>` | `8000` | **Internal** (port 80 -> target `8000`) | Laravel + `php artisan serve` |
| `contract-management` | `cms-contract-management:<sha>` | `8000` | **Internal** (port 80 -> target `8000`) | Laravel + `php artisan serve` |
| `search` | `cms-search:<sha>` | `8000` | **Internal** (port 80 -> target `8000`) | Laravel + Meilisearch client |
| `notification` | `cms-notification:<sha>` | `8000` | **Internal** (port 80 -> target `8000`) | Laravel + SSE + Brevo SMTP |
| `ai-service` | `cms-ai-service:<sha>` | `8000` | **Internal** (port 80 -> target `8000`) | Laravel + Gemini + Postgres (`pgvector`) |
| `analytics-service` | `cms-analytics-service:<sha>` | `8000` | **Internal** (port 80 -> target `8000`) | Laravel + MongoDB Atlas + Gemini |

**Critical proxy rule (`frontend/web/nginx.conf.template`):**
- `cms-web` auto-detects `INTERNAL_DOMAIN` from `/etc/resolv.conf` `search` domain at boot and proxies to `http://<service-name>${INTERNAL_DOMAIN}:80`.
- Therefore every backend ACA app **must keep its exact service name** (`vendor-management`, `contract-management`, `search`, `notification`, `ai-service`, `analytics-service`) and have **internal ingress enabled with `--target-port 8000`** (ACA exposes internal HTTP on port `80`).
- In production, the central Front Door (`auth-proxy` at `https://sbsi.tech`) routes `/cms/` and `/api/{vendor,contract,search,notification,ai,analytics}/` to `cms-web`. After rotating CMS to a new Azure Student subscription, either share the new `cms-web` FQDN so the central maintainer runs `.\scripts\deploy.ps1 -SyncProxy`, or bind `cms.sbsi.tech` to `cms-web`.

## 2. Why `deploy.yml` Fails at Azure Login (No Entra ID Access)

`.github/workflows/deploy.yml` uses `azure/login@v2` with OIDC federated credentials. On school-managed Azure Student accounts where Entra ID is locked, `Deploy to Azure production` fails with `AADSTS700213`.

**Workaround (zero Entra ID needed):**
1. Push code to `main` and wait for `test` + `publish` to finish in GitHub Actions (images are pushed to GHCR with `:<sha>` and `:latest`).
2. Locally or in Azure Portal Cloud Shell, run `az login` using your normal student Microsoft account.
3. Run `.\scripts\deploy-azure.ps1 -Sha <commit-sha> -ResourceGroup <rg>`.

## 3. Provisioning on a Fresh Azure Student Account

### External / Backing Stores Required
1. **MySQL 8** (databases for `vendor-management`, `contract-management`, `search`, `notification`, `analytics-service` or shared server with separate DB names). Each service `entrypoint.sh` creates `DB_DATABASE` if missing and runs `php artisan migrate --force` when `APP_ENV=production`.
2. **PostgreSQL with `pgvector`** (required by `ai-service`).
3. **MongoDB Atlas** (`MONGODB_URI` + `MONGODB_DATABASE` for `contract-management`, `vendor-management`, `analytics-service`).
4. **Redis** (required by `notification` SSE Pub/Sub, queues, cache).
5. **Meilisearch** (`MEILISEARCH_HOST`, `MEILISEARCH_KEY` for `search` and `contract-management`).
6. **Auth Service (`https://sbsi.tech`)**: must be reachable at `AUTH_SERVICE_URL` for token verification (`POST /api/internal/verify-token` — Passport `RS256` tokens do not carry `permissions`) and role/user lookups.

### ACA Environment + App Creation
```powershell
$RG = "rg-capstone"
$ENV = "cae-capstone"
$LOC = "southeastasia"
$REG = "ghcr.io/scientific-biotech-specialties-inc"
$SHA = "<commit-sha>"

az group create -n $RG -l $LOC
az containerapp env create -n $ENV -g $RG -l $LOC

# 1. External gateway
az containerapp create -n cms-web -g $RG --environment $ENV `
  --image "$REG/cms-web:$SHA" `
  --ingress external --target-port 5001 `
  --min-replicas 0 --max-replicas 2

# 2. Internal Laravel backends (repeat per backend)
foreach ($app in 'vendor-management','contract-management','search','notification','ai-service','analytics-service') {
  az containerapp create -n $app -g $RG --environment $ENV `
    --image "$REG/cms-${app}:$SHA" `
    --ingress internal --target-port 8000 `
    --min-replicas 0 --max-replicas 2
}
```
If GHCR packages are private, pass `--registry-server ghcr.io --registry-username <gh-user> --registry-password <gh-pat-read-packages>`.

## 4. Required Environment Variables

Set these on each backend app via `az containerapp update -g $RG -n <app> --set-env-vars ...` (or `--secrets` + `secretref:` for credentials):

- **All 6 Laravel services:**
  - `APP_ENV=production`
  - `APP_DEBUG=false`
  - `APP_KEY=base64:...` (unique or shared 32-byte key)
  - `PHP_CLI_SERVER_WORKERS=4` (prevents single-threaded `php artisan serve` request queuing)
  - `INTERNAL_SERVICE_SECRET=<shared-secret>` (must match across all services + `auth-api`)
  - `INTERNAL_ENCRYPTION_KEY=<shared-32-char-aes-key>` (central inter-service encryption key; keep separate from `FIELD_ENCRYPTION_KEY`)
  - `FIELD_ENCRYPTION_KEY=<shared-base64-key>` (CMS-only DB column encryption key — never overwrite with `INTERNAL_ENCRYPTION_KEY`)
  - `AUTH_SERVICE_URL=https://sbsi.tech` (permanent Front Door; CMS auto-normalizes `/api` when omitted)
  - `FRONTEND_URL=https://sbsi.tech` (allowed CORS origin; `https://sbsi.tech` is also in default `CORS_ALLOWED_ORIGINS`)
  - `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`
- **`contract-management`:**
  - `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
  - `MONGODB_URI`, `MONGODB_DATABASE`
  - `WORKFLOW_ENGINE_ENABLED=true` (**defaults to `false` in `config/services.php`; required for live workflow tracking**)
  - `NOTIFICATION_SERVICE_URL=http://notification.<internal-domain>/api` (or `http://notification/api` inside same ACA env)
  - `MEILISEARCH_HOST`, `MEILISEARCH_KEY`
  - Cross-subsystem integration (`secretref:`): `SERMS_INTERNAL_SECRET`, `PRS_TO_CMS_INTEGRATION_KEY`, `PRS_INTEGRATION_KEY`, `TS_TO_CMS_INTEGRATION_KEY`, plus `SERMS_SERVICE_URL=https://sbsi.tech/api/serms`, `PRS_BASE_URL=https://sbsi.tech/api/prs`
- **`vendor-management`:**
  - `DB_CONNECTION=mysql`, `DB_*`, `MONGODB_URI`, `MONGODB_DATABASE`
  - Cross-subsystem integration (`secretref:`): `SERMS_INTERNAL_SECRET`, `PRS_TO_CMS_INTEGRATION_KEY`, `TS_TO_CMS_INTEGRATION_KEY`, plus `SERMS_SERVICE_URL=https://sbsi.tech/api/serms`, `PRS_BASE_URL=https://sbsi.tech/api/prs`
- **`analytics-service`:**
  - Cross-subsystem integration (`secretref:`): `SERMS_INTERNAL_SECRET`, plus `SERMS_SERVICE_URL=https://sbsi.tech/api/serms`
- **`notification`:**
  - `DB_CONNECTION=mysql`, `DB_*`
  - `CONTRACT_SERVICE_URL=http://contract-management/api` (check `config/services.php` — note `.env.example` omits `/api`)
  - `MAIL_MAILER=smtp`, `MAIL_HOST=smtp-relay.brevo.com`, `MAIL_PORT=587`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`
- **`search`:**
  - `DB_CONNECTION=mysql`, `DB_*`, `MEILISEARCH_HOST`, `MEILISEARCH_KEY`
- **`ai-service`:**
  - `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
  - `GEMINI_API_KEY`, `GEMINI_MODEL_PRIMARY=gemini-2.5-flash-lite`, `GEMINI_MODEL_FALLBACK=gemini-2.5-flash`
  - `CONTRACT_SERVICE_URL`, `VENDOR_SERVICE_URL`
- **`analytics-service`:**
  - `DB_CONNECTION=mysql`, `DB_*`, `MONGODB_URI`, `MONGODB_DATABASE`, `GEMINI_API_KEY`
  - `CONTRACT_SERVICE_URL`, `VENDOR_SERVICE_URL`, `NOTIFICATION_SERVICE_URL`, `AI_SERVICE_URL`

> In an ACA environment with internal ingress on port 80, internal DNS resolves `<app>` or `<app>.<internal-domain>` on port `80` (do **not** append `:8000` in service URLs across ACA apps; port `8000` is only the container target port, not the internal ingress port).

## 5. Mitigating Lag & Cold Starts

- `--min-replicas 0` saves Azure Student credits when idle, but cold starts pull/boot PHP, run `php artisan config:clear`, run `php artisan migrate --force`, and start `php artisan serve`.
- Before demos or testing, run `.\scripts\deploy-azure.ps1 -SmokeOnly` or pass `-MinReplicas 1` during rollout.
- After testing, always run `.\scripts\deploy-azure.ps1 -ResourceGroup <rg> -RevertOnly` to drop back to `0`.
- If latency stays high even with `--min-replicas 1`, confirm `PHP_CLI_SERVER_WORKERS=4` is set and inspect container CPU/memory + DB latency (`az containerapp logs show`).

## 6. Seeding Order & Smoke Checks

Run seeders inside ACA containers **in this order**:

1. **Contract lookups, workflows & contracts (`contract-management`):**
   - Look up the live `Manager` role ID in `auth-service`'s DB first.
   - `ContractLookupSeeder` -> `WorkflowTestSeeder` (with `SEED_WORKFLOW_ROLE_ID=<id>`) -> `ContractSimulationSeeder` (**warning: runs `TRUNCATE TABLE contracts`**) -> `WorkflowDemoSeeder` (idempotent `DEMO-WF-001`..`DEMO-WF-006`).
2. **Vendors (`vendor-management`):**
   - `PrsInstitutionSimulationSeeder` -> `VendorEmailSeeder` (keep fake emails only if Brevo SMTP is live).
3. **Analytics & AI (`analytics-service`, `ai-service`):**
   - `AnalyticsHistorySeeder`, `PlaybookClauseSeeder`.

Smoke check routes (must all return HTTP `200`, tested twice to separate cold start from warm latency):
- `/cms/`
- `/api/vendor/up`, `/api/contract/up`, `/api/search/up`, `/api/notification/up`, `/api/ai/up`, `/api/analytics/up`

## 7. Known Gotchas for AI Agents

- **Never run `ContractSimulationSeeder` on a DB with real contracts** — it executes `TRUNCATE TABLE contracts`.
- **`APP_ENV=production` runs migrations on every container boot** (`entrypoint.sh`). Always inspect new migrations before rolling out an image.
- **ClamAV is omitted by default** — document uploads succeed with a `scan_warning` flag.
- **Brevo free-tier email trap** — keep seeded contract end dates >1 year in the future so expiry schedulers do not send emails to fake addresses.
- **Updating `:latest` without a new tag** — always deploy by `:<sha>` (or pass `--revision-suffix`) so ACA pulls the new image.

## 8. Persistent Contract Storage & Share Snapshots

`contract-management` stores uploaded PDFs/DOCX files under `/var/www/html/storage/app` (`private/` and `public/`). An ephemeral container disk loses every uploaded file whenever a new revision deploys.

1. **Required Azure Files Mount (`contract-files` -> `/var/www/html/storage/app`):**
   - Storage account `sbsicmsfiles01` (`Standard_LRS`, `contract-files` share) registered on the ACA environment and mounted on `contract-management`.
   - `entrypoint.sh` verifies `.storage-sentinel` writability on production boot (`STORAGE_CHECK=OK`), and `scripts/deploy-azure.ps1` aborts non-smoke rollouts if the `AzureFile` mount is missing.
2. **Audit / Prune Stale Records:**
   ```powershell
   az containerapp exec -g rg-capstone -n contract-management --command "php artisan documents:audit"
   az containerapp exec -g rg-capstone -n contract-management --command "php artisan documents:audit --fix --hours=24"
   ```
3. **Create & Restore Azure Files Share Snapshots:**
   ```powershell
   $key = az storage account keys list -g rg-capstone -n sbsicmsfiles01 --query "[0].value" -o tsv
   az storage share snapshot --name contract-files --account-name sbsicmsfiles01 --account-key $key
   # To inspect / restore a file from snapshot <SNAPSHOT_TIME>:
   az storage file list --share-name contract-files --snapshot <SNAPSHOT_TIME> --account-name sbsicmsfiles01 --account-key $key -o table
   ```
