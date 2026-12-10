# Installation & Local Setup

This guide explains how to run the entire Contract Management System locally using Docker Compose.

---

## Prerequisites

- **Docker** and **Docker Compose** (v2+)
- **Git**
- Sibling repository **`capstone-auth-module`** (provides the shared Nginx gateway on port `5173` and central Auth service on port `8000`)

---

## 1. Create Environment Files

Environment files (`.env`) are git-ignored and must be created on a fresh clone.

### Root `.env`

Create a `.env` file in the repository root with your local secrets:

```dotenv
MYSQL_PASSWORD=<your-mysql-password>
MYSQL_DATABASE=crms-db

POSTGRES_DB=cms-ai-db
POSTGRES_USER=postgres
POSTGRES_PASSWORD=<your-postgres-password>

INTERNAL_SERVICE_SECRET=<shared-internal-secret>
FIELD_ENCRYPTION_KEY=<base64-32-byte-key>

PGADMIN_DEFAULT_EMAIL=admin@example.com
PGADMIN_DEFAULT_PASSWORD=<your-pgadmin-password>
MEILI_MASTER_KEY=<your-meilisearch-key>
```

> **Important:** `FIELD_ENCRYPTION_KEY` must be identical across every service that encrypts sensitive columns (`vendor-management`, `contract-management`, `notification`, `search`, and `analytics-service`).

### Per-Service & Frontend `.env` Files

Copy the `.env.example` template for each microservice and the frontend:

```bash
cp services/vendor-management/.env.example   services/vendor-management/.env
cp services/contract-management/.env.example services/contract-management/.env
cp services/search/.env.example              services/search/.env
cp services/notification/.env.example        services/notification/.env
cp services/analytics-service/.env.example   services/analytics-service/.env
cp services/ai-service/.env.example          services/ai-service/.env
cp frontend/web/.env.example                 frontend/web/.env
```

### Docker Database Hostnames

Inside Docker containers, always use the Compose service names rather than `127.0.0.1`:

| Service Group | `DB_HOST` | `DB_PORT` | `DB_DATABASE` |
| :--- | :--- | :--- | :--- |
| Core Laravel Services | `mysql` | `3306` | `crms-db` |
| `analytics-service` | `mysql` | `3306` | `cms-analytics-db` |
| `ai-service` | `postgres` | `5432` | `cms-ai-db` |

---

## 2. Start the Shared Gateway (Auth Module)

Start the sibling `capstone-auth-module` repository first so the external `shared-capstone-network` and Nginx reverse proxy on port `5173` are active:

```bash
docker compose -f ../capstone-auth-module/docker-compose.yml up -d
```

---

## 3. Start the CMS Stack

From the `CRMS-Capstone` root directory:

```bash
docker compose up -d --build
```

Each Laravel container automatically runs on startup:
1. `composer install --no-scripts` (cached in named Docker volumes)
2. `php artisan migrate --force`
3. Background queue workers and `php artisan serve`

### Optional Profiles

- **Malware Scanning (ClamAV):**
  `CLAMAV_ENABLED` defaults to `true`, while the `clamav` sidecar only runs under the `scanning` profile. For standard local development, either set `CLAMAV_ENABLED=false` in `services/contract-management/.env`, or start with:
  ```bash
  docker compose --profile scanning up -d
  ```
- **Database GUIs (phpMyAdmin / pgAdmin):**
  ```bash
  docker compose --profile gui up -d
  ```

---

## 4. Seed Demo Data

All demo/sample records are maintained exclusively in Laravel database seeders (`services/<service>/database/seeders/`). To populate a service:

```bash
docker compose exec contract-management php artisan db:seed
docker compose exec vendor-management php artisan db:seed
```

---

## 5. Access the Application

| Interface | URL |
| :--- | :--- |
| **Auth Portal (Login)** | `http://localhost:5173/` |
| **CMS Web Application** | `http://localhost:5173/cms/` |
| **CMS Frontend (Direct Vite)** | `http://localhost:5001/cms/` |
| **MySQL (Host Port)** | `localhost:3307` |
| **PostgreSQL + pgvector (Host Port)** | `localhost:5433` |
