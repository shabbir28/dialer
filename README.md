# Custom Dialer

React and TypeScript provide the administrator, operator and supervisor consoles. Laravel enforces session and API-key permissions and stores organization data in PostgreSQL. OpenAPI describes the HTTP endpoints. Reverb delivers private monitoring updates from the synthetic telephony provider. [System architecture](docs/architecture/SYSTEM_ARCHITECTURE.md) · [Module index](mdtasks/README.md)

## Run locally on Windows

Use the existing PHP 8.4 or 8.5, Composer and Node 24 installations. Configure the development database in the ignored backend environment file. Set up the separate PostgreSQL test profile before running integration or browser tests. Check the migration ledger guide before migrating a database that predates the December 5 migration filename change. [Local setup](docs/ENVIRONMENT.md) · [Migration guide](docs/MIGRATION_NAMES.md)

Start each service in a separate PowerShell terminal. Run Laravel and Reverb from `backend` and Vite from `frontend`.

```powershell
php artisan serve --host=127.0.0.1 --port=8000
php artisan reverb:start --host=127.0.0.1 --port=18085 --no-interaction
npm.cmd run dev
```

Open [Sign in](http://127.0.0.1:5173/sign-in), the [offline lab](http://127.0.0.1:5173/lab) or the [API Reference](http://127.0.0.1:5173/api-reference). Local development uses synthetic telephony. The Redis readiness check requires an approved Redis-compatible service. [Current status and release gates](docs/PROJECT_STATUS.md)

For the current private Ubuntu staging workflow, see the [Nginx, PHP-FPM and SSH deployment guide](docs/UBUNTU_DEPLOYMENT.md).

## Verify the application

Run these commands from the repository root with the existing lockfile dependencies and test profile available.

```powershell
npm.cmd --prefix frontend test
npm.cmd --prefix frontend run build
npm.cmd --prefix tests test
node tests/verify-route-security.mjs
node frontend/tests/identity-browser.mjs --domains --routes --dashboard
node frontend/tests/identity-browser.mjs --platform-access
node frontend/tests/identity-browser.mjs --agent-portal
node frontend/tests/identity-browser.mjs --security
node frontend/tests/identity-browser.mjs --reports --monitoring
```

From `backend`, `php vendor/bin/phpunit` runs the foundation suite. Run `php vendor/bin/phpunit tests/Integration` for the isolated PostgreSQL suite. The [API verification guide](docs/API_IMPLEMENTATION_STATUS.md) shows how to enable OpenAPI response validation during the integration run.

Super Admin manages network access from **Access → Security**. [IP allowlist setup and recovery](docs/SECURITY_IP_ACCESS.md)

## Hold music

Each workspace has 13 hold-music clips in **Settings → Audio Library** and one class per clip in **Settings → Music On Hold**, where the **Play** button on each row plays it in the browser. They are the standard Asterisk / VICIdial hold music (opsound.org, Creative Commons Attribution-ShareAlike 3.0) and classical recordings from Wikimedia Commons (public domain, CC0 or CC BY-SA 4.0). Each clip's notes carry its credit and license, which must stay with the music. Clips are up to 90 seconds, levelled, as 16 kHz 16-bit mono PCM WAV in `backend/resources/hold-music` (list in `tracks.json`), added by the hold-music migrations. `infrastructure/asterisk/apply-call-controls.sh` also installs them as Asterisk's default hold music, which callers hear while they wait in a queue.

## AI Assistant

The **AI Assistant** page (`/assistant`) lets an Admin or Super Admin ask for things in plain language, for example "FE ki campaign bana do". The model looks up endpoints in the OpenAPI document, reads data, and stages every change; nothing is changed until the member presses **Confirm**. Each request runs through the normal `/api/v1` routes with the member's own session, so policies, campaign scope and validation apply. Passwords, tokens and keys, sign-in, the assistant itself and the browser-phone credentials are refused, and phone numbers and emails are shortened before they reach the model.

Set these in the server's `.env` (never commit them; the key is not sent to the browser):

```
OPENAI_API_KEY=
OPENAI_MODEL=gpt-4.1
```

Without the key the page opens and says the assistant is not set up. Tests use a scripted model (`backend/tests/Integration/ChatAssistantTest.php`, `frontend/tests/identity-browser.mjs --assistant`).
