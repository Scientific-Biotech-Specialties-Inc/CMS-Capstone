# How to Publish This Documentation on GitBook

Follow these steps to connect the `gitbook` branch of `ejay-detera/CRMS-Capstone` to GitBook and get a public URL for your capstone panel.

---

## Step 1: Push the `gitbook` Branch to GitHub

```bash
git push -u origin gitbook
```

> Pushing to `gitbook` does **not** touch `main` and does **not** trigger `.github/workflows/deploy.yml`.

---

## Step 2: Connect GitHub in GitBook

1. Sign in at [app.gitbook.com](https://app.gitbook.com) (you can sign in with your GitHub account).
2. Create a new **Space** (e.g., `CMS Capstone Documentation`).
3. Click **Configure Git Sync** (or **Integrations → GitHub**) inside the Space.
4. Authorize the GitBook GitHub App on **`ejay-detera/CRMS-Capstone`**.
5. **Select Branch:** Choose **`gitbook`** (do *not* select `main`).
6. Confirm the sync direction (**GitHub → GitBook** or bi-directional) and wait a few seconds for the initial import.
   - GitBook automatically reads `.gitbook.yaml`, uses `gitbook/README.md` as the home page, and builds the left sidebar from `gitbook/SUMMARY.md`.

---

## Step 3: Publish Your Public Link for the Panel

1. In your GitBook Space, click **Share** (top-right) → **Publish to the web**.
2. Copy the generated public URL (e.g. `https://<your-org>.gitbook.io/cms-capstone/`) and share it with your capstone panel!

---

## Optional: Connecting GitBook MCP Later

- **Read-Only MCP (Automatic):** Once your GitBook site is published, it automatically exposes a read-only MCP endpoint at `<your-published-url>/~gitbook/mcp`.
- **Organization Edit MCP (`gitbook-mcp`):** If you want an AI client to edit GitBook directly via API, generate a token at `https://app.gitbook.com/account/developer` and configure `npx gitbook-mcp --organization-id=<org_id>` with `GITBOOK_API_TOKEN`.
