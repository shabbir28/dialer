# Native Windows environment

## Current workstation · 3 December 2026

Herd PHP **8.5.13** runs with its existing signed/approved Windows setup. The CLI and loaded INI are `C:\Users\Admin-BT\.config\herd\bin\php85\php.exe` and `C:\Users\Admin-BT\.config\herd\bin\php85\php.ini`. The same Herd installation provides Composer 2.11.2 and Laravel Installer 5.33.0. Node 24.18.0 and npm 11.16.0 are on PATH. PDO lists PostgreSQL, MySQL and SQLite drivers. The Laravel application configures only PostgreSQL. CLI extension checks covered PDO, pdo_pgsql, pgsql, pdo_mysql, pdo_sqlite, curl, fileinfo, mbstring, openssl, zip, DOM, tokenizer and XMLWriter.

Development uses an existing local PostgreSQL database. The development connection belongs exclusively in the private `backend/.env`. The isolated test PostgreSQL 18.4 cluster lives in `%LOCALAPPDATA%\DialerLab\pg18` and serves `dialer_test` on loopback port 55432 through `backend/.env.testing`. Test provisioning does not create, replace or recreate the development database.

The latest read-only Windows check found zero matching Redis/Memurai/Valkey services, zero running server processes and zero TCP listeners on port 6379. The [verification runbook](M01_BACKEND_VERIFICATION.md) covers the development schema preflight and the separate test cluster. See [current ticket evidence](PROJECT_STATUS.md) for the latest application results.

## Historical audit on 2 December 2026

Measurements came from the development host. The service and loopback checks ran with read-only access to the host. No credentials were supplied to its existing PostgreSQL service.

| Component | Observation | Effect on M01 |
| --- | --- | --- |
| Windows | 64-bit Windows NT 10.0.26300.0. Microsoft Visual C++ v14 x64 runtime registered at 14.51.36247. | Use native Windows binaries and PowerShell. |
| PHP | No system PHP CLI was found on PATH or in the inspected installation directories. A project-local, SHA-256-verified PHP 8.4.28 build failed to launch, including outside the filesystem sandbox. Windows Code Integrity event 3077 identified `php8.dll` as failing the enterprise signing policy. | PHP linting, Laravel bootstrap, migrations, HTTP smoke tests and PHPUnit need an approved executable runtime. |
| PHP extensions | The policy block occurs before `php -m` runs. Loaded extensions and PDO drivers are unverified. | Verify the extension list below on the approved runtime. |
| Composer | No system Composer command was found. A verified project-local Composer 2.11.3 PHAR was obtained. It requires a working PHP CLI. | Package resolution, platform checks and running the dependency-installed backend require PHP. |
| PostgreSQL | The historical inspection located PostgreSQL 18.4 binaries under `C:\Program Files\PostgreSQL\18\bin` and an existing Windows service. | A separate SCRAM-protected audit cluster passed SQL connectivity and ownership checks on port **55432** at that time. |
| Redis | No Redis, Memurai or Valkey service or Redis/Memurai executable was found in the inspected Windows locations. A TCP connection to `127.0.0.1:6379` was refused. | Real Redis readiness and Redis-backed cache/queue verification need a local lab process. Contract tests can inject simulated probe results. |
| Node.js, npm | `node --version` returned `v24.18.0` and `npm.cmd --version` returned `11.16.0`. | Available for the mock React console, TypeScript, production build and contract checks. |
| Git | `git --version` returned `2.55.0.windows.3`. The initial repository had no commits. | Local version control available. |

The [stack compatibility matrix](architecture/TECH_STACK.md) describes the supported release lines. See [project status](PROJECT_STATUS.md) for test evidence and ticket-level blockers.

### Database verification evidence

The audit initialized an empty PostgreSQL 18.4 cluster on `127.0.0.1:55432` using SCRAM authentication and generated lab credentials. `dialer_app` connected to both databases with its own password. The query returned the expected database name, login, owner, server address, port, server version and count of public tables.

```text
dialer_dev|dialer_app|dialer_app|127.0.0.1|55432|18.4|0
dialer_test|dialer_app|dialer_app|127.0.0.1|55432|18.4|0
```

`pg_ctl` reported a clean shutdown. Temporary cluster data and generated setup credentials were removed. These were the original provisioning results. The current development target is selected privately and the permanent test cluster has since been verified using the approved Herd runtime.

## Obtain an approved PHP runtime and Composer

1. For a new machine, select an organization-approved Windows x64 PHP 8.4.x or 8.5.x CLI package and matching extensions. On this workstation use the existing Herd runtime described above. The historical Code Integrity event concerned the separate standalone PHP archive. Keep Windows application-control and security settings in place.
2. On a machine where the official PHP distribution is approved, choose the stable PHP **8.4 x64 Non Thread Safe ZIP** from PHP's Windows downloads, verify the archive with `Get-FileHash -Algorithm SHA256` against the published checksum, and extract to a user-owned directory such as `%LOCALAPPDATA%\DialerTools\php84`. PHP's Windows CLI build needs the x64 Visual C++ v14 redistributable. [Windows binaries](https://www.php.net/downloads.php?os=windows) · [PHP Windows installation](https://www.php.net/manual/en/install.windows.manual.php)
3. Configure the CLI's `php.ini`. For a new ZIP installation copy `php.ini-development` to `php.ini` beside `php.exe`. Set `extension_dir = "ext"` and enable `extension=curl`, `extension=fileinfo`, `extension=mbstring`, `extension=openssl`, `extension=pdo_pgsql` and `extension=zip` by removing each line's leading `;`. Keep bundled DLLs together. ZIP support allows Composer to extract distribution archives. For an administrator-supplied build use its approved configuration and paths.
4. Run the official `Composer-Setup.exe`, choose the current user and select the approved `php.exe` when prompted. Open a new PowerShell session for PATH changes to take effect. The existing verified PHAR can also be invoked as `php D:\Dialer\.local\composer.phar --version` in this particular checkout. [Composer for Windows](https://getcomposer.org/doc/00-intro.md#installation-windows) · [Composer download](https://getcomposer.org/download/)

For a ZIP installation, expose PHP in the current terminal using the actual install directory. Verify the active INI, Laravel server extensions, the PostgreSQL driver and the additional PHPUnit modules. Predis does not require a Redis DLL. [Laravel requirements](https://laravel.com/docs/13.x/deployment#server-requirements) · [PHPUnit requirements](https://github.com/sebastianbergmann/phpunit/blob/12.5/composer.json)

```powershell
$phpDir = Join-Path $env:LOCALAPPDATA 'DialerTools\php84'
$env:Path = "$phpDir;$env:Path"
php --version
php --ini
$modules = @(php -m)
if ($LASTEXITCODE -ne 0) { throw 'PHP could not list loaded modules.' }
$required = 'ctype','curl','dom','fileinfo','filter','hash','libxml','mbstring','openssl','pcre','PDO','pdo_pgsql','session','tokenizer','xml','xmlwriter','json','zip'
$missing = @($required | Where-Object { $_ -notin $modules })
if ($missing.Count) { throw "Missing PHP modules: $($missing -join ', ')" }
php -r "print_r(PDO::getAvailableDrivers());"
composer --version
```

## Configure development and provision a separate test cluster

Keep the existing development database, schemas, relations and data. Give the backend its authorized local PostgreSQL settings in the ignored `backend/.env`. The [development preflight](M01_BACKEND_VERIFICATION.md#existing-local-development-database) verifies that Laravel actually connected to the intended private profile and inspects the public catalog before any additive M01 change. The commands below are for a **new isolated test lab on another machine**. On this host use the existing test cluster's restart procedure.

Use the installed PostgreSQL 18 binaries. On a clean machine obtain the Windows x64 PostgreSQL 18 installer, including server binaries and command-line tools, from PostgreSQL's Windows downloads. An existing database or Windows service requires no modification for this procedure. [PostgreSQL Windows downloads](https://www.postgresql.org/download/windows/)

For first use, run the following in a normal user PowerShell window. Pick a unique administrator password when `initdb` prompts. The cluster, its server log and passwords belong outside version control. Port 55432 must be available. `initdb` persists the lab bind address and port in its configuration. Keep `$pgBin`, `$labDir` and `$clusterDir` for the later start/stop commands. [initdb](https://www.postgresql.org/docs/18/app-initdb.html) · [pg_ctl](https://www.postgresql.org/docs/18/app-pg-ctl.html)

```powershell
$pgBin = 'C:\Program Files\PostgreSQL\18\bin'
$labDir = Join-Path $env:LOCALAPPDATA 'DialerLab'
$clusterDir = Join-Path $labDir 'pg18'
if (Test-Path -LiteralPath $clusterDir) { throw 'Lab cluster path already exists. Use the documented restart procedure.' }
New-Item -ItemType Directory -Path $labDir -Force | Out-Null
& "$pgBin\initdb.exe" -D $clusterDir -U dialer_lab_admin -W -A scram-sha-256 -E UTF8 --locale=C -c listen_addresses=127.0.0.1 -c port=55432
if ($LASTEXITCODE -ne 0) { throw 'initdb failed. Inspect its output.' }
& "$pgBin\pg_ctl.exe" -D $clusterDir -l "$labDir\postgres.log" -w start
if ($LASTEXITCODE -ne 0) { throw 'Dedicated cluster did not start. Inspect the lab log and check the port.' }
```

On this newly initialized test cluster, create the test login `dialer_app` and the isolated `dialer_test` database owned by that role. Choose a separate test password when `createuser -P` prompts. Commands that connect as `dialer_lab_admin` request its administrative password. [createuser](https://www.postgresql.org/docs/18/app-createuser.html) · [createdb](https://www.postgresql.org/docs/18/app-createdb.html)

```powershell
$labConnection = @('-h','127.0.0.1','-p','55432','-U','dialer_lab_admin','-W')
& "$pgBin\createuser.exe" @labConnection -P --login --no-superuser --no-createdb --no-createrole dialer_app
if ($LASTEXITCODE -ne 0) { throw 'Role creation failed.' }
& "$pgBin\createdb.exe" @labConnection -O dialer_app dialer_test
if ($LASTEXITCODE -ne 0) { throw 'Test database creation failed.' }
& "$pgBin\psql.exe" -X -h 127.0.0.1 -p 55432 -U dialer_app -W -d dialer_test -c 'select 1'
```

For later test sessions, set the path variables from the first command block again. Start with `& "$pgBin\pg_ctl.exe" -D $clusterDir -l "$labDir\postgres.log" -w start`. Stop this test lab with `& "$pgBin\pg_ctl.exe" -D $clusterDir -m fast -w stop`. In `backend/.env.testing`, select testing mode, this fixed loopback test port, the `dialer_test` database, its `dialer_app` login and its private password. Keep the normal development settings in `backend/.env`.

## Start a native Redis-compatible lab

Use stable Memurai Developer for local development. Download the x64 MSI, run the installer with administrator approval and select the option to skip Windows service installation. Leave the firewall exception disabled. Keep the default `C:\Program Files\Memurai` location for the commands below. [Redis on Windows](https://redis.io/downloads/) · [Memurai Developer download](https://www.memurai.com/get-memurai) · [Installer options](https://docs.memurai.com/en/installation)

Run the server in a dedicated PowerShell window. Use an available port reserved for this project and keep the port in `backend/.env` aligned. The dedicated process permits restarting the lab cache independently of other applications.

```powershell
$redisDir = Join-Path $env:LOCALAPPDATA 'DialerLab\redis'
New-Item -ItemType Directory -Path $redisDir -Force | Out-Null
Set-Location -LiteralPath $redisDir
& 'C:\Program Files\Memurai\memurai.exe' --bind 127.0.0.1 --port 6379 --protected-mode yes --dir .
```

In a second PowerShell window run `& 'C:\Program Files\Memurai\memurai-cli.exe' -h 127.0.0.1 -p 6379 PING` and expect `PONG`. The backend uses `REDIS_HOST=127.0.0.1`, `REDIS_PORT=6379` and the `predis` client. Local Redis uses logical databases 0 and 1. Testing uses 2 and 3. Keep `TELEPHONY_PROVIDER=mock`. Stop the foreground lab process with Ctrl+C. See the [project README](../README.md) for the application environment template, dependencies, local application key generation, migration commands, server startup and HTTP checks.
