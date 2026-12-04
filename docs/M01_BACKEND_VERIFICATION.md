# M01 backend verification on an approved Windows runtime

Use separate PowerShell 7.4+ sessions for development and isolated testing. This workstation's approved PHP CLI is the native Herd build. Keep Windows application control enabled. The [project status](PROJECT_STATUS.md) records completed checks and remaining acceptance work.

## Existing local development database

Select the authorized development database only in private `backend/.env`. Specify `APP_ENV=local`, the PostgreSQL driver and the complete local connection there. Preserve the existing application key, database and unrelated objects. Open a fresh shell without inherited database settings. Ensure no other process is concurrently changing this schema during migration. Install the locked dependencies first using the [project README](../README.md).

The verifier boots Laravel, checks the selected profile and effective connection, then uses a repeatable-read, read-only transaction to inspect catalog metadata and the named M01 ledger entry. It emits counts and flags. It checks a pre-existing Laravel ledger for structural compatibility, rejects a conflicting or untracked `failed_jobs` relation, and permits unrelated tables. Unrelated table contents and job payloads are never queried. Running `migrate --pretend` can initialize an absent ledger before displaying SQL, so use the verifier for the initial read-only inspection.

```powershell
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
Set-Location D:\Dialer\backend
$php = Join-Path $env:USERPROFILE '.config\herd\bin\php85\php.exe'
$verify = '..\infrastructure\verify-foundation-schema.php'
$env:APP_CONFIG_CACHE = Join-Path $env:TEMP ('dialer-config-' + [guid]::NewGuid() + '.php')
if (Get-ChildItem Env: | Where-Object { $_.Name -match '^(APP_ENV$|DB_|PGHOSTADDR$|PGSERVICE(?:FILE)?$|PGOPTIONS$)' }) {
    throw 'Use a fresh shell without database or environment selection overrides.'
}
$before = & $php $verify before | ConvertFrom-Json
if ($before.profile -ne 'local' -or !$before.verified_identity) { throw 'Development identity check failed.' }
$before | ConvertTo-Json -Compress
$migration = 'database/migrations/2026_12_02_000001_create_failed_jobs_table.php'
if ($before.pending_foundation_migrations -eq 1) {
    & $php artisan migrate --no-interaction "--path=$migration" *> $null
}
$after = & $php $verify after | ConvertFrom-Json
if ($after.unrelated_public_tables -ne $before.unrelated_public_tables) { throw 'Unrelated table count changed.' }
$after | ConvertTo-Json -Compress
& $php artisan migrate --no-interaction "--path=$migration" *> $null
& $php $verify after
```

If the preflight detects a conflict, inspect the existing schema privately and resolve ownership before any write. The M01 command is scoped to its reviewed forward migration. It can initialize an absent Laravel ledger and append the new receipt; unrelated migrations, seeders and resets are outside this sequence. Record only sanitized evidence.

## Permanent development services

| Service | Required configuration | Evidence |
|---|---|---|
| Development PostgreSQL | Existing local application database identified only by private `backend/.env`. The reviewed forward migration adds the required framework objects if pending. | Check effective private profile identity, catalog compatibility, unchanged unrelated table count and migration history. |
| Test PostgreSQL | Isolated `dialer_test` owned by `dialer_app`. The permanent lab on this host and the repository PHPUnit configuration use loopback port 55432. A standalone isolated testing profile can select another loopback port. Use SCRAM and a private test login without superuser, create-database or create-role privileges. | After a normal restart, authenticate against the same test target and verify expected identity, schema and migration history. |
| Redis | A dedicated native Redis-compatible server on loopback port 6379. Use Predis, protected mode, private lab configuration and a writable private data directory. Supply any configured ACL username and password privately. Local queue/cache use databases 0/1 and prefix `dialer_dev:`. Test queue/cache use 2/3 and prefix `dialer_test:`. Enable at least four logical databases. | Check both logical connections with PING. Document how to restart this instance using its saved configuration. If queues must survive a process restart, configure and verify queue persistence and an eviction policy appropriate for queued work. A health PING alone establishes connectivity. |
| Operation | A named lab owner retains the data/configuration outside the repository, records start/stop procedures and makes both services available for each integration run. A foreground process started from a private profile or an approved Windows service can satisfy this. | A temporary cluster from a prior test proves provisioning only. Record the persistent lab instance and who operates it before closing T02. |

The [native lab guide](ENVIRONMENT.md) gives first-time test provisioning instructions for other workstations. This host runs the separate PostgreSQL 18.4 test lab under `%LOCALAPPDATA%\DialerLab\pg18`, bound to loopback port 55432. It runs as the current Windows user. Only the isolated lab is controlled by the following commands. Memurai supports a saved configuration and writable persistence directory. [Memurai configuration](https://docs.memurai.com/en/config-file)

```powershell
$pgBin = 'C:\Program Files\PostgreSQL\18\bin'
$labHome = Join-Path $env:LOCALAPPDATA 'DialerLab'
$cluster = Join-Path $labHome 'pg18'
& "$pgBin\pg_ctl.exe" -D $cluster status
# When status reports this cluster is stopped:
# & "$pgBin\pg_ctl.exe" -D $cluster -l "$labHome\postgres.log" -w start
# When the lab owner needs to stop only this cluster:
# & "$pgBin\pg_ctl.exe" -D $cluster -m fast -w stop
```

The isolated lab's app and administrative login files are `%LOCALAPPDATA%\DialerLab\app.credential.xml` and `admin.credential.xml`. They contain Windows DPAPI-protected lab credentials for the creating user on this machine. Test commands use only the app credential. The separate development connection belongs to `backend/.env`. The Redis search found no native service, running server or TCP listener on port 6379. PostgreSQL checks can run independently of Redis.

**Historical lab baseline.** Before the existing development database was selected, the dedicated cluster contained two newly provisioned databases. Independent psql checks after migration verified seven failed-job columns, a primary key on `id`, a unique constraint on `uuid`, zero failed jobs and the single M01 receipt at batch 1 in both. Only the isolated test target continues to use this cluster. Current development evidence belongs in [project status](PROJECT_STATUS.md).

## 1. Select the isolated test environment

Sections 1–4 use this host's test cluster and the PHPUnit port (55432). Configure the isolated test target privately in `backend/.env.testing`. For standalone testing on another loopback port, match that private profile and the independent CLI identity check to the actual server port. PHPUnit always selects the repository's configured test port. Start a fresh shell. Keep passwords out of transcripts and command lines. The steps below use process-scoped test settings and a new private evidence directory. PHP and libpq can pick up settings from the surrounding shell. Resolve any indicated override before proceeding. [PostgreSQL connection parameters](https://www.postgresql.org/docs/18/libpq-connect.html#LIBPQ-CONNECT-HOSTADDR)

```powershell
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$root = 'D:\Dialer'
Set-Location -LiteralPath "$root\backend"
$backend = (Get-Location).Path
$php = 'C:\Users\Admin-BT\.config\herd\bin\php85\php.exe'
if (!(Test-Path -LiteralPath $php)) { $php = (Get-Command php.exe -CommandType Application).Source }
$psql = 'C:\Program Files\PostgreSQL\18\bin\psql.exe'
$artifacts = Join-Path $env:LOCALAPPDATA ('DialerLab\verification\' + [guid]::NewGuid())
New-Item -ItemType Directory -Path $artifacts -Force | Out-Null
foreach ($name in 'PGHOSTADDR','PGSERVICE','PGSERVICEFILE','PGOPTIONS','DB_URL','REDIS_URL') {
    if ([Environment]::GetEnvironmentVariable($name)) { throw "Review inherited $name before verifying the lab." }
}
foreach ($file in '.env','.env.testing') {
    if ((Test-Path -LiteralPath $file) -and (Select-String -LiteralPath $file -Quiet -Pattern '^\s*(?:export\s+)?(?:PGHOSTADDR|PGSERVICE|PGSERVICEFILE|PGOPTIONS|DB_URL|REDIS_URL)\s*=\s*\S')) {
        throw "Review connection overrides in $file before verifying the lab."
    }
}
if (Test-Path 'bootstrap/cache/config.phpunit.php') { throw 'Use a clean checkout for PHPUnit.' }
$env:APP_CONFIG_CACHE = Join-Path $artifacts 'config.php'
$env:APP_ROUTES_CACHE = Join-Path $artifacts 'routes.php'
$env:APP_ENV = 'testing'
$env:APP_DEBUG = 'false'
$env:APP_URL = 'http://127.0.0.1:18080'
$env:APP_KEY = 'base64:' + [Convert]::ToBase64String([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
$env:DB_CONNECTION = 'pgsql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '55432'
$env:DB_DATABASE = 'dialer_test'
$env:DB_USERNAME = 'dialer_app'
$appSecretPath = Join-Path $env:LOCALAPPDATA 'DialerLab\app.credential.xml'
if (Test-Path -LiteralPath $appSecretPath) {
    $env:DB_PASSWORD = (Import-Clixml -LiteralPath $appSecretPath).GetNetworkCredential().Password
} else {
    $env:DB_PASSWORD = Read-Host 'Private dialer_app lab password' -MaskInput
}
$env:TELEPHONY_PROVIDER = 'mock'
$env:CACHE_STORE = 'redis'
$env:QUEUE_CONNECTION = 'redis'
$env:REDIS_CLIENT = 'predis'
$env:REDIS_HOST = '127.0.0.1'
$env:REDIS_PORT = '6379'
$env:REDIS_USERNAME = Read-Host 'Lab Redis ACL username (Enter for default)'
$env:REDIS_PASSWORD = Read-Host 'Lab Redis password (Enter if unused)' -MaskInput
```

## 2. Verify dependencies, lint, tests and exported contracts

Use the approved CLI and its matching Composer runtime. Install from the repository's existing Composer lock. The separate npm lock belongs to the contract checker.

```powershell
$php
& $php -v
& $php --ini
$modules = @(& $php -m)
$required = 'ctype','curl','dom','fileinfo','filter','hash','libxml','mbstring','openssl','pcre','PDO','pdo_pgsql','session','tokenizer','xml','xmlwriter','json','zip'
if ($required | Where-Object { $_ -notin $modules }) { throw 'Check the required PHP extension list.' }
composer --version
composer install --no-interaction --prefer-dist
composer validate --strict
composer check-platform-reqs
Get-FileHash composer.lock -Algorithm SHA256
$files = @(Get-Item artisan)
$files += Get-ChildItem app,bootstrap,config,database,public,routes,tests -File -Recurse -Filter '*.php'
foreach ($file in $files) { & $php -l $file.FullName }
composer test
& $php vendor/bin/phpunit tests/Integration/TestDatabaseIdentityTest.php
& $php artisan route:list --json
$export = Join-Path $artifacts 'openapi.json'
& $php artisan openapi:export --no-ansi > $export
npm.cmd --prefix "$root\tests" ci
npm.cmd --prefix "$root\tests" test -- $export
```

Expect PHPUnit success, only the health, ready and OpenAPI GET/HEAD routes, and a schema-valid CLI export matching the canonical document. The PHPUnit suite includes an exception redaction and request-correlation check. Capture the version outputs, lock hash and test totals.

## 3. Verify both database clients before applying a migration

Check the application and CLI identities separately. The expected signature includes the database, role, owner, server address and port. The SQL helper uses the password only for the lifetime of each psql process.

```powershell
function Invoke-LabSql([string]$sql) {
    $env:PGPASSWORD = $env:DB_PASSWORD
    try {
        & $psql -X -w -h 127.0.0.1 -p 55432 -U dialer_app -d dialer_test -v ON_ERROR_STOP=1 -Atc $sql
    } finally { Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue }
}
$identity = "select concat_ws('|',current_database(),current_user,pg_get_userbyid(datdba),host(inet_server_addr()),inet_server_port()) from pg_database where datname=current_database()"
$expected = 'dialer_test|dialer_app|dialer_app|127.0.0.1|55432'
if ((Invoke-LabSql $identity) -ne $expected) { throw 'PostgreSQL test target mismatch.' }
if ((Invoke-LabSql 'select rolsuper or rolcreatedb or rolcreaterole from pg_roles where rolname=current_user') -ne 'f') { throw 'Unexpected app role privileges.' }
$verify = Join-Path $root 'infrastructure\verify-foundation-schema.php'
$testProfile = & $php $verify before | ConvertFrom-Json
if ($testProfile.profile -ne 'testing' -or !$testProfile.verified_identity) { throw 'Laravel test identity mismatch.' }
$migration = 'database/migrations/2026_12_02_000001_create_failed_jobs_table.php'
$tables = @(Invoke-LabSql "select tablename from pg_tables where schemaname='public' order by tablename")
if ($tables.Count -and ($tables -join ',') -ne 'failed_jobs,migrations') {
    throw 'Unexpected existing tables. Confirm the intended test cluster before continuing.'
}
$ledgerQuery = "select migration||'|'||batch from public.migrations order by migration"
$ledgerPattern = '^2026_12_02_000001_create_failed_jobs_table\|[1-9][0-9]*$'
if ($tables.Count) {
    $existing = @(Invoke-LabSql $ledgerQuery)
    if ($existing.Count -ne 1 -or $existing[0] -notmatch $ledgerPattern) { throw 'Unknown existing migration history.' }
    & $php artisan migrate:status --no-ansi
}
& $php artisan migrate --no-interaction "--path=$migration"
& $php artisan migrate:status --no-ansi
$ownerCount = Invoke-LabSql "select count(*) from pg_tables where schemaname='public' and tableowner=current_user and tablename in ('failed_jobs','migrations')"
if ($ownerCount -ne '2') { throw 'Missing application-owned tables.' }
$columns = @(Invoke-LabSql "select column_name||'|'||data_type||'|'||is_nullable from information_schema.columns where table_schema='public' and table_name='failed_jobs' order by ordinal_position")
$expectedColumns = 'id|bigint|NO','uuid|uuid|NO','connection|text|NO','queue|text|NO','payload|text|NO','exception|text|NO','failed_at|timestamp with time zone|NO'
if (Compare-Object $expectedColumns $columns) { throw 'Unexpected failed_jobs columns.' }
$keys = @(Invoke-LabSql "select pg_get_constraintdef(oid) from pg_constraint where conrelid='public.failed_jobs'::regclass and contype in ('p','u')")
if ('PRIMARY KEY (id)' -notin $keys -or 'UNIQUE (uuid)' -notin $keys) { throw 'Missing failed-job key constraints.' }
$before = @(Invoke-LabSql $ledgerQuery)
if ($before.Count -ne 1 -or $before[0] -notmatch $ledgerPattern) { throw 'Unexpected migration ledger.' }
& $php artisan migrate --no-interaction "--path=$migration"
if (Compare-Object $before @(Invoke-LabSql $ledgerQuery)) { throw 'Repeat migration changed the ledger.' }
& $php $verify after
```

A fresh test database starts empty. The existing M01 test database can be reused for the repeatability check. Distinguish the first application from later repeats in the evidence.

## 4. Exercise the actual HTTP entry point

This check requires a running dedicated Redis service. It launches the approved PHP development server against Laravel's public entry point. A bound, non-listening loopback port simulates a Redis outage. Each run stops its own HTTP process and restores the original Redis port. Keep the test PostgreSQL target fixed throughout.

```powershell
$redisCheck = @'
require "vendor/autoload.php";
try {
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    foreach (["default", "cache"] as $name) {
        $pong = $app->make("redis")->connection($name)->ping();
        if ($pong !== true && strtoupper((string)$pong) !== "PONG") { exit(3); }
    }
} catch (Throwable) {
    fwrite(STDERR, "Dedicated Redis is unavailable.\n");
    exit(3);
}
echo "Both Redis logical connections answered PING.", PHP_EOL;
'@
& $php -r $redisCheck
function Test-LabHttp([string]$label, [int]$expectedStatus) {
    $log = Join-Path $artifacts "$label.stderr.log"
    $out = Join-Path $artifacts "$label.stdout.log"
    $proc = Start-Process -FilePath $php -ArgumentList '-S','127.0.0.1:18080','-t','public','public/index.php' -WorkingDirectory $backend -WindowStyle Hidden -PassThru -RedirectStandardError $log -RedirectStandardOutput $out
    try {
        $listening = $false
        for ($attempt = 0; $attempt -lt 30; $attempt++) {
            if ($proc.HasExited) { throw "PHP stopped during $label startup." }
            $listening = Get-NetTCPConnection -LocalPort 18080 -State Listen -OwningProcess $proc.Id -ErrorAction SilentlyContinue
            if ($listening) { break }
            Start-Sleep -Milliseconds 200
        }
        if (!$listening) { throw 'Dedicated HTTP listener unavailable.' }
        npm.cmd --prefix "$root\tests" run test:http -- $env:APP_URL $expectedStatus
        $requestId = [guid]::NewGuid().ToString()
        $marker = 'fixture-' + [guid]::NewGuid()
        $headers = @{'X-Request-ID'=$requestId; Authorization="Bearer $marker"}
        $response = Invoke-WebRequest "$env:APP_URL/api/v1/ready" -NoProxy -MaximumRedirection 0 -Headers $headers -SkipHttpErrorCheck
        if ($response.StatusCode -ne $expectedStatus -or ($response.Content | ConvertFrom-Json).meta.request_id -ne $requestId) { throw 'Readiness or correlation mismatch.' }
        $rawLog = Get-Content -Raw -LiteralPath $log
        if (($response.Content + $rawLog).Contains($marker)) { throw 'Synthetic authorization value was exposed.' }
        $records = @(Get-Content -LiteralPath $log | Where-Object { $_.StartsWith('{') } | ConvertFrom-Json)
        $match = @($records | Where-Object { $_.message -eq 'foundation.http_request' -and $_.extra.request_id -eq $requestId -and $_.context.status -eq $expectedStatus })
        if (!$match.Count) { throw 'Missing structured request log with matching status and UUID.' }
    } finally {
        if (!$proc.HasExited) { $proc.Kill(); $proc.WaitForExit() }
        $proc.Dispose()
    }
}
$closed = [Net.Sockets.TcpClient]::new()
$closed.Client.ExclusiveAddressUse = $true
$closed.Client.Bind([Net.IPEndPoint]::new([Net.IPAddress]::Loopback, 0))
$closedPort = [string]$closed.Client.LocalEndPoint.Port
try {
    Test-LabHttp healthy 200
    $env:REDIS_PORT = $closedPort
    Test-LabHttp redis-down 503
    $env:REDIS_PORT = '6379'
    Test-LabHttp restored 200
} finally {
    $env:REDIS_PORT = '6379'
    $closed.Dispose()
}
```

For a PostgreSQL outage check, use an exclusive maintenance window for the isolated test cluster with Redis healthy. The command addresses the test data directory directly. It temporarily interrupts every session in that test cluster. Confirm exclusive use first. The `finally` block restarts that same cluster.

```powershell
$pgCtl = 'C:\Program Files\PostgreSQL\18\bin\pg_ctl.exe'
$labHome = Join-Path $env:LOCALAPPDATA 'DialerLab'
$cluster = Join-Path $labHome 'pg18'
& $php $verify after
& $pgCtl -D $cluster status
try {
    & $pgCtl -D $cluster -m fast -w stop
    Test-LabHttp postgres-down 503
} finally {
    & $pgCtl -D $cluster -l "$labHome\postgres.log" -w start
}
Test-LabHttp postgres-restored 200
```

Each live suite checks liveness, readiness, the published specification, rejected queries, unknown routes, incorrect methods and request IDs. Record the healthy, unavailable and restored readiness codes and attach sanitized output to [M01](../mdtasks/M01-foundation.md) and [project status](PROJECT_STATUS.md). Close the dedicated shell to discard its process secrets. CI, PR evidence and ticket review have separate completion gates.

**Historical fixture exercise.** A previous run used the actual Laravel entry point, Predis and the persistent PostgreSQL test database with a temporary loopback RESP fixture. All 36 HTTP contract checks passed. Readiness returned 200 with the fixture up, 503 with it stopped, 200 after restoring it in the same PHP process, and 503 for an unreachable PostgreSQL endpoint with the fixture up. Liveness stayed at 200. The fixture observed two successful SELECT 3 and PING sequences. A separate 503 request verified that the response header, body and both structured log events shared its request ID. The synthetic authorization value was absent from the body and logs. Real Redis operation, cache and queue behavior still need the dedicated service.
