# Custom Dialer

Custom Dialer is an organization-scoped Laravel, PostgreSQL and React administration workspace. The application runs on native Windows with local administrative APIs and a synthetic telephony provider. Current implementation and verification evidence are in [project status](docs/PROJECT_STATUS.md).

## Run the React workspace

The [administration comparison](docs/MORPHEUS_MODULES.md) maps each sidebar destination to its local workflow and remaining provider dependencies. To exercise the signed-in administrative journeys and screen inventory against isolated PostgreSQL after building the frontend, run `node frontend/tests/identity-browser.mjs --domains --routes` from the repository root.

Run `node frontend/tests/identity-browser.mjs --conference` to check the SIP Trunks shortcut, the conference editor and the saved PIN controls on isolated fixtures.

Run `node frontend/tests/identity-browser.mjs --reports --monitoring` to check the realtime, historical and sample report workflows, report filters and CSV, and loopback Reverb refresh. See the [report comparison](docs/MORPHEUS_HISTORICAL_REPORTS.md) for available data sources.

The React workspace runs with Node 24 and npm. The root URL selects a role-specific interface after sign-in. The [offline lab overview](http://127.0.0.1:5173/lab) displays labeled synthetic data. After sign-in, select an organization to use the database-backed management screens. Vite proxies `/api/v1/` to Laravel. The [foundation console](http://127.0.0.1:5173/foundation) also supports offline probe fixtures.

```powershell
Set-Location D:\Dialer\frontend
npm.cmd ci
npm.cmd run dev
```

Open the [contact center](http://127.0.0.1:5173/) or [sign-in page](http://127.0.0.1:5173/sign-in). The [frontend guide](frontend/README.md) covers type checks, scenario tests, contract verification and building the client.

## Run Laravel on Windows

Use PowerShell 7.4+, an approved PHP 8.4 or 8.5 CLI with PDO PostgreSQL, Composer 2 and Node 24. This machine has Herd PHP 8.5.13 and Composer 2.11.2. If your terminal has an older PATH, put the existing Herd tools first for that session. The [native setup instructions](docs/ENVIRONMENT.md) cover PostgreSQL and Redis. The [backend verification runbook](docs/M01_BACKEND_VERIFICATION.md) identifies the provisioned lab and gives the full test sequence.

```powershell
$herdBin = Join-Path $env:USERPROFILE '.config\herd\bin'
$env:Path = "$(Join-Path $herdBin 'php85');$herdBin;$env:Path"
php --version
composer --version
```

Development uses the **existing local PostgreSQL database explicitly selected in the private `backend/.env`**. Supply its database, host, port, username and password privately when onboarding a new checkout. Keep the existing `.env` and application key on this workstation. PHPUnit and integration verification use the separate isolated test database with `backend/.env.testing`. Keep production and telephony databases outside both profiles.

```powershell
Set-Location D:\Dialer\backend
if (!(Test-Path -LiteralPath .env)) { Copy-Item .env.example .env }
composer install
```

For a **new** environment with an empty `APP_KEY`, run `php artisan key:generate` once. Composer installs the versions in [composer.lock](backend/composer.lock). Use a fresh terminal for development. Run the read-only preflight before any migration. It checks the resolved connection identity and M01 objects and prints a sanitized summary. Inspect the reviewed migration and run the single forward migration only when the preflight succeeds and reports it pending. A collision or mismatch requires inspection before proceeding.

```powershell
composer check-platform-reqs
$PSNativeCommandUseErrorActionPreference = $true
$ErrorActionPreference = 'Stop'
$env:APP_CONFIG_CACHE = Join-Path $env:TEMP ('dialer-config-' + [guid]::NewGuid() + '.php')
$preflight = php ..\infrastructure\verify-foundation-schema.php before | ConvertFrom-Json
if ($preflight.profile -ne 'local') { throw 'Expected the development profile.' }
if ($preflight.pending_foundation_migrations -eq 1) {
    php artisan migrate --no-interaction --path=database/migrations/2026_12_02_000001_create_failed_jobs_table.php *> $null
}
php ..\infrastructure\verify-foundation-schema.php after
$domainFiles = @(Get-ChildItem database/migrations -Filter '2026_12_03_*.php' | Sort-Object Name | Select-Object -ExpandProperty Name)
php ..\infrastructure\check-module-schema.php before @domainFiles
$reviewedPaths = @($domainFiles | ForEach-Object { "--path=database/migrations/$_" })
php artisan migrate --no-interaction @reviewedPaths
php ..\infrastructure\check-module-schema.php after @domainFiles
php artisan migrate:status
php artisan serve --host=127.0.0.1 --port=8000
```

In a separate interactive backend terminal, run `php artisan identity:create-lab-user` to provision a synthetic local account if one is needed. Choose the administrator role to manage users and organizations. The command hides password entry and records the provisioning event. An administrator can create an organization and assign memberships from the signed-in workspace.

Development currently uses an explicitly selected file cache and synchronous Laravel queue. Readiness independently checks Redis. The private Reverb server uses loopback port 18085 on this workstation. Run `php artisan reverb:start --host=127.0.0.1 --port=18085 --no-interaction` in another backend terminal when it is stopped. [Frontend architecture](docs/FRONTEND_ARCHITECTURE.md) · [Operations](docs/OPERATIONS_AND_RELEASE.md)

## Foundation API

| GET path | Result |
|---|---|
| `/api/v1/health` | 200 when Laravel can serve a request. |
| `/api/v1/ready` | 200 when PostgreSQL answers a query and Redis answers PING. A dependency failure returns 503. |
| `/api/v1/openapi.json` | Raw OpenAPI 3.1 JSON, suitable for Swagger tooling. |

The service accepts or generates a UUID request ID. Probe requests with query parameters return 422. See the [API conventions](docs/architecture/API_ARCHITECTURE.md) and [machine-readable specification](backend/resources/openapi/v1.json).

## Verify

Run the contract checks from a second PowerShell window. Static contract validation and PHP source parsing also run on this host with Node alone.

```powershell
Set-Location D:\Dialer
npm.cmd --prefix tests ci
npm.cmd --prefix tests test
npm.cmd --prefix tests run lint:php
```

With the isolated test database running, exercise the Laravel kernel and verify its live test database identity. Export the OpenAPI document using native stdout redirection in PowerShell 7.4+ and compare it with the canonical document. The development server currently returns 503 for readiness because local Redis is unavailable. Set `$expectedReadiness = 200` when both real services are healthy. Liveness should return 200 in both cases.

```powershell
Set-Location D:\Dialer\backend
$PSNativeCommandUseErrorActionPreference = $true
$ErrorActionPreference = 'Stop'
composer test
php vendor/bin/phpunit tests/Integration
# Optional response-schema pass using the same isolated database and the installed tests/ npm dependencies.
$env:DIALER_VERIFY_OPENAPI = '1'
try { php vendor/bin/phpunit tests/Integration } finally { Remove-Item Env:\DIALER_VERIFY_OPENAPI }
$exportFile = Join-Path $env:TEMP ('dialer-openapi-' + [guid]::NewGuid() + '.json')
php artisan openapi:export --no-ansi > $exportFile
Set-Location ..
npm.cmd --prefix tests test -- $exportFile
node tests/verify-route-security.mjs
npm.cmd --prefix frontend test
npm.cmd --prefix frontend run build
npm.cmd --prefix frontend run test:browser -- --live
npm.cmd --prefix frontend run test:domains-browser
npm.cmd --prefix frontend run test:monitoring-browser
npm.cmd --prefix frontend run test:routes-browser
$expectedReadiness = 503
npm.cmd --prefix tests run test:http -- http://127.0.0.1:8000 $expectedReadiness
```

## Repository map

| Path | Purpose |
|---|---|
| [AGENTS.md](AGENTS.md) | Persistent instructions for every development task |
| [mdtasks](mdtasks/README.md) | Canonical 20-module backlog with 63 tickets |
| [backend](backend/composer.json) | PHP application, migrations, versioned contracts and PHPUnit suite |
| [frontend](frontend/README.md) | React/Vite workspace, shared components, actual application APIs and foundation fixtures |
| [infrastructure](infrastructure/README.md) | Local service setup |
| [tests](tests/package.json) | OpenAPI, HTTP and static checks |
| [System architecture](docs/architecture/SYSTEM_ARCHITECTURE.md) | Stack decisions, boundaries and links to detailed architecture |
| [Implementation plan](docs/IMPLEMENTATION_PLAN.md) | Ticket order and review gates |
| [Architecture revision report](docs/ARCHITECTURE_REVISION.md) | Changes to the original 21 files and retained requirements |

The supplied `dialer-mdtasks/` extraction mirrors the working backlog. The original ZIP is retained as the baseline. Local module work proceeds in dependency order. See the current project status for verified surfaces and outstanding release evidence.
#   d i a l e r  
 