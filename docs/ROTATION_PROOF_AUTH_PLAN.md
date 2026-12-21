# Implementation Plan: Rotation-Proof Auth Integration (Central + CMS)

Combines `@Zanti00`'s central Front Door plan (`https://sbsi.tech`) with the CMS Phase 2 codebase audit, implementation plan, and `@Zanti00` handoff checklist.

---

## Part 1 — Central Plan (`@Zanti00`)

**Goal:** Allow **PRS**, **CMS (CRMS)**, **Ticketing (TS)**, and **SERMS** to call and authenticate against the central Auth module permanently without breaking or needing re-configuration whenever either the central account or a subgroup's Azure for Students subscription rotates.

```text
Browser / Client
   │
   ▼  https://sbsi.tech  (permanent custom domain — never *.azurecontainerapps.io)
auth-proxy (Nginx Front Door)
   ├─ /                 ──► auth-web
   ├─ /api/             ──► auth-api (issues JWT + access_token cookie)
   ├─ /serms/, /api/serms/
   ├─ /prs/,   /api/prs/
   ├─ /cms/,   /api/vendor|contract|search|notification|ai|analytics/
   └─ /ticketing/, /api/ticketing/
```

**Why this survives account rotations:**
1. **Stable Domain (`https://sbsi.tech`):** Replaces random `*.azurecontainerapps.io` hostnames on every new subscription.
2. **Relative Frontend Paths:** SPAs call `/api/...` and `/` directly through the Front Door, never hardcoding an Azure hostname.
3. **Local JWT Verification:** Subgroup backends verify `Authorization: Bearer <token>` (or `access_token` cookie) locally using shared `JWT_SECRET` instead of making brittle cross-account HTTP calls on every request.
4. **Env-Driven Auth URL:** Server-to-server Auth calls read `AUTH_SERVICE_URL`, defaulting to `https://sbsi.tech`.

| Phase | Owner | Steps | Frequency |
| :--- | :--- | :--- | :--- |
| **1. Anchor `sbsi.tech`** | Central Maintainer (`@Zanti00`) | Repoint `sbsi.tech` A record (`57.158.88.16`) + `asuid` TXT record in `.TECH` Domains, and bind `sbsi.tech` + Managed Certificate on `auth-proxy` in Azure Portal. | Only when central account rotates (~2 min) |
| **2. Subgroup Code & Config Audit** | Subgroup AI Agent | Replace hardcoded `*.azurecontainerapps.io` / localhost fallbacks, enforce relative SPA paths, wire `AUTH_SERVICE_URL=https://sbsi.tech`, verify local `JWT_SECRET` validation, trust `X-Forwarded-*`. | Once |
| **3. Inbound Route Stability** | Central + Subgroup | **Central-hosted:** deploy via GitHub Actions into `rg-capstone`. **External-hosted (CMS):** run `.\scripts\deploy.ps1 -SyncProxy` after rotating, or bind `cms.sbsi.tech` in `.TECH` Domains so `config/deploy.config.json` never changes. | Only if external subgroup rotates |
| **4. End-to-End Verification** | Subgroup + Central | Test login at `https://sbsi.tech/`, navigate to `/cms/`, and verify `/api/{vendor,contract,search,notification,ai,analytics}/` accept forwarded `Authorization: Bearer` / `access_token` cookie. | Once after Phase 2 |

---

## Part 2 — CMS Phase 2 Implementation Plan

### Frontend (Relative Gateway Fallbacks)
- Replace `http://localhost:800X/api` fallbacks with relative paths (`/api`, `/api/vendor`, `/api/contract`, `/api/ai`) across `frontend/web/src/`.
- Keep `vite.config.ts` (`base: '/cms/'`), `frontend/web/.env.example` (`/api/*`), and `'/'` unauthenticated redirects intact.

### Backend (All 6 Laravel Services)
Services: `ai-service`, `analytics-service`, `contract-management`, `notification`, `search`, `vendor-management`.

1. **Normalize `AUTH_SERVICE_URL`:** Default to `https://sbsi.tech` and append `/api` when omitted so both `https://sbsi.tech` and `https://sbsi.tech/api` (or `http://auth-service:8000/api`) work across `AuthService`, `RoleProxyService`, `NotifyExecutionReviewers`, `AuditLogController`, and `AdminUserProxyController`.
2. **Token Verification (`AuthService::verifyToken`):**
   - Per `@Zanti00`: `auth-service` uses Laravel Passport (`RS256`), and `permissions` is **not** in the JWT payload.
   - CMS therefore verifies tokens via `POST {$baseUrl}/internal/verify-token` (`X-Internal-Secret: <INTERNAL_SERVICE_SECRET>`) to obtain `valid` + `user` (`id`, `role`, `department`, `permissions`).
3. **Cookie + Proxy + CORS (`AuthenticateInternal`, `bootstrap/app.php`, `config/cors.php`, `.env.example`):**
   - Accept `$request->bearerToken() ?: $request->cookie('access_token')` in `ai-service` and `analytics-service` (matching the other 4 services).
   - Add `$middleware->trustProxies(at: '*')` and `$middleware->encryptCookies(except: ['session_id', 'access_token'])` in all 6 `bootstrap/app.php` files.
   - Add `https://sbsi.tech` to default `CORS_ALLOWED_ORIGINS` in all 6 `config/cors.php` files.
   - Document `AUTH_SERVICE_URL=https://sbsi.tech`, `INTERNAL_ENCRYPTION_KEY=`, `INTERNAL_SERVICE_SECRET=`, and `FRONTEND_URL=https://sbsi.tech` in all 6 `.env.example` files.

---

## Part 3 — `@Zanti00` Confirmations & CMS Handoff

### Confirmed by `@Zanti00`
1. **JWT Format:** Laravel Passport `RS256` (`sub` = user ID, `exp`, `role`, `department`, `email`, `first_name`, `last_name`; no `permissions` in JWT). Verify via `POST ${AUTH_SERVICE_URL}/api/internal/verify-token`.
2. **Encryption Keys:** `INTERNAL_ENCRYPTION_KEY` (32-char AES-256 key from `cms.bicep` for inter-service calls) is separate from `FIELD_ENCRYPTION_KEY` (CMS DB column encryption — keep separate and unchanged).

### Routes `auth-proxy` (`https://sbsi.tech`) Must Forward to CMS
Current CMS gateway FQDN: `cms-web.agreeableisland-711d23fa.eastasia.azurecontainerapps.io` (external 443 -> target `5001`).
Forward with `Authorization`, `Cookie`, `X-Forwarded-Host`, `X-Forwarded-Proto`, `X-Forwarded-For`:
- `/cms/`
- `/api/vendor/`, `/api/contract/`, `/api/search/`, `/api/ai/`, `/api/analytics/`
- `/api/notification/` and `/api/notifications/` (disable proxy buffering + long read timeout for `/api/notification/stream` SSE)

### Runtime Environment Variable Names for CMS (No Values)
- **Shared SSO:** `AUTH_SERVICE_URL` (`https://sbsi.tech`), `INTERNAL_SERVICE_SECRET`, `INTERNAL_ENCRYPTION_KEY`, `FRONTEND_URL` (`https://sbsi.tech`), `CORS_ALLOWED_ORIGINS` (optional override).
- **CMS-specific:** `APP_ENV=production`, `APP_KEY`, `PHP_CLI_SERVER_WORKERS=4`, `FIELD_ENCRYPTION_KEY`, `WORKFLOW_ENGINE_ENABLED=true` (`contract-management`), `DB_*`, `REDIS_*`, `MONGODB_URI`, `MEILISEARCH_HOST`/`KEY`, `GEMINI_API_KEY`, `MAIL_*`.

### Phase 3 Rotation Handoff (External CMS Account)
- **Option A:** After rotating CMS to a new student account, send `@Zanti00` the new `cms-web.*.azurecontainerapps.io` FQDN so they run `.\scripts\deploy.ps1 -SyncProxy`.
- **Option B:** Bind `cms.sbsi.tech` to `cms-web` in `.TECH` Domains so `config/deploy.config.json` never needs updates on future CMS rotations.
