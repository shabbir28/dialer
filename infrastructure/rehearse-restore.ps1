#Requires -Version 7.4
[CmdletBinding()]
param(
    [string] $PostgresBin = 'C:\Program Files\PostgreSQL\18\bin'
)
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$repo = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$run = Join-Path $repo ('.local\restore-rehearsal\' + [guid]::NewGuid().ToString('N'))
$null = New-Item -ItemType Directory -Path $run
$cluster = Join-Path $run 'cluster'
$pwfile = Join-Path $run 'bootstrap-password.tmp'
$archive = Join-Path $run 'synthetic-source.dump'
$schema = Join-Path $run 'test-schema.dump'
$ledger = Join-Path $run 'test-ledger.dump'
$psql = Join-Path $PostgresBin 'psql.exe'
$pgdump = Join-Path $PostgresBin 'pg_dump.exe'
$pgrestore = Join-Path $PostgresBin 'pg_restore.exe'
$pgctl = Join-Path $PostgresBin 'pg_ctl.exe'
$guard = 'PGHOSTADDR','PGSERVICE','PGSERVICEFILE','PGOPTIONS','PGPASSFILE'
foreach($key in $guard) {
    if ([Environment]::GetEnvironmentVariable($key)) { throw "Use a fresh shell without $key." }
}
$priorPassword = $env:PGPASSWORD
$priorTimeout = $env:PGCONNECT_TIMEOUT
$env:PGCONNECT_TIMEOUT = '4'
$watch = [Diagnostics.Stopwatch]::StartNew()
$started = $false
function Sql([string[]]$Connection, [string]$Database, [string]$Sql) {
    & $psql @Connection --no-psqlrc --no-password --tuples-only --no-align --set ON_ERROR_STOP=1 --dbname $Database --command $Sql
}
function RestoreArchive([string[]]$Connection,[string]$Database,[string]$Dump) {
    # Each newly created database already contains its standard public schema.
    # Keep its catalog entry while restoring every captured table, key and data entry.
    $toc = "$Dump.list"
    & $pgrestore --list $Dump | Where-Object { $_ -notmatch '^\d+;\s+\d+\s+\d+\s+SCHEMA\s+-\s+public\s' } | Set-Content -LiteralPath $toc
    & $pgrestore @Connection -w --dbname $Database --no-owner --no-acl --exit-on-error --single-transaction --use-list $toc $Dump
}
try {
    $test = @('--host','127.0.0.1','--port','55432','--username','dialer_app')
    $file = Join-Path $env:LOCALAPPDATA 'DialerLab\app.credential.xml'
    $env:PGPASSWORD = (Import-Clixml -LiteralPath $file).GetNetworkCredential().Password
    $identity = Sql $test 'dialer_test' "select current_database() || '|' || current_user || '|' || host(inet_server_addr()) || '|' || inet_server_port()"
    if ($identity -ne 'dialer_test|dialer_app|127.0.0.1|55432') { throw 'Unexpected read-only snapshot source.' }
    $expectedLedger = [int](Sql $test 'dialer_test' 'select count(*) from public.migrations')
    if($expectedLedger -lt 1){throw 'The isolated test database has no migration ledger.'}
    & $pgdump @test -w --dbname dialer_test --schema-only --no-owner --no-acl --no-comments --schema public --format custom --file $schema
    & $pgdump @test -w --dbname dialer_test --data-only --table public.migrations --format custom --file $ledger

    $env:PGPASSWORD = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    [IO.File]::WriteAllText($pwfile,$env:PGPASSWORD + [Environment]::NewLine)
    try {
        & (Join-Path $PostgresBin 'initdb.exe') -D $cluster -U restore_operator -A scram-sha-256 --pwfile=$pwfile --encoding=UTF8 --locale=C | Out-Null
    } finally {
        if (Test-Path -LiteralPath $pwfile) { Remove-Item -LiteralPath $pwfile }
    }
    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $port = $listener.LocalEndpoint.Port
    $listener.Stop()
    Add-Content -LiteralPath (Join-Path $cluster 'postgresql.conf') -Value @(
        "listen_addresses = '127.0.0.1'","port = $port","timezone = 'UTC'"
    )
    # On Windows the postmaster can inherit an anonymous PowerShell pipeline handle.
    # File redirection keeps its lifetime separate from the pg_ctl launcher.
    $control = Start-Process -FilePath $pgctl -ArgumentList @('-D', ('"'+$cluster+'"'), '-l', ('"'+(Join-Path $run 'cluster.log')+'"'), '-w', '-t', '45', 'start') -WindowStyle Hidden -PassThru -RedirectStandardOutput (Join-Path $run 'pgctl-start.log') -RedirectStandardError (Join-Path $run 'pgctl-start-error.log')
    if (!$control.WaitForExit(55000) -or $control.ExitCode -ne 0) { throw 'The isolated recovery cluster failed to start.' }
    $started = $true
    $isolated = @('--host','127.0.0.1','--port',"$port",'--username','restore_operator')
    $actual = Sql $isolated 'postgres' 'show data_directory'
    if ((Resolve-Path -LiteralPath $actual).Path -ne (Resolve-Path -LiteralPath $cluster).Path) { throw 'Unexpected restore cluster.' }
    Sql $isolated 'postgres' 'create database fixture_source' | Out-Null
    Sql $isolated 'postgres' 'create database fixture_restored' | Out-Null
    RestoreArchive $isolated 'fixture_source' $schema
    & $pgrestore @isolated -w --dbname fixture_source --no-owner --no-acl --exit-on-error --single-transaction $ledger
    Sql $isolated 'fixture_source' @'
BEGIN;
INSERT INTO public.organizations(name) VALUES ('Restore rehearsal fixture');
INSERT INTO public.organization_branches(organization_id,name) SELECT id,'Synthetic restore branch' FROM public.organizations;
COMMIT;
'@ | Out-Null
    $empty = Sql $isolated 'fixture_restored' "select count(*) from pg_tables where schemaname='public'"
    if ($empty -ne '0') {throw 'Restore target is not empty.'}
    & $pgdump @isolated -w --dbname fixture_source --no-owner --no-acl --format custom --file $archive
    RestoreArchive $isolated 'fixture_restored' $archive
    $fingerprint = @'
WITH columns AS (
  SELECT table_name,column_name,ordinal_position,data_type,is_nullable,coalesce(column_default,'') as default_value
  FROM information_schema.columns WHERE table_schema='public'
), keys AS (
  SELECT c.relname, k.conname, pg_get_constraintdef(k.oid) as definition
  FROM pg_constraint k JOIN pg_class c ON c.oid=k.conrelid
  WHERE c.relnamespace='public'::regnamespace
)
SELECT (SELECT md5(string_agg(row(columns.*)::text,',' ORDER BY table_name,ordinal_position)) FROM columns)
    || '|' || (SELECT md5(string_agg(row(keys.*)::text,',' ORDER BY relname,conname)) FROM keys)
    || '|' || (SELECT md5(string_agg(migration||':'||batch,',' ORDER BY id)) FROM public.migrations)
    || '|' || (SELECT count(*) FROM public.organizations o JOIN public.organization_branches b ON b.organization_id=o.id
                WHERE o.name='Restore rehearsal fixture' AND b.name='Synthetic restore branch');
'@
    $before = Sql $isolated 'fixture_source' $fingerprint
    $after = Sql $isolated 'fixture_restored' $fingerprint
    if (!$after.EndsWith('|1') -or $before -ne $after) { throw 'Restored schema, constraints, ledger or linked fixture differs.' }
    $verification = [ordered]@{
        verified_at = [datetimeoffset]::UtcNow.ToString('o')
        archive_sha256 = (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash
        public_tables = [int](Sql $isolated 'fixture_restored' "select count(*) from pg_tables where schemaname='public'")
        migrations = [int](Sql $isolated 'fixture_restored' 'select count(*) from migrations')
        linked_fixture_rows = 1
        source_and_destination_match = $true
        restored_users = [int](Sql $isolated 'fixture_restored' 'select count(*) from users')
        elapsed_seconds = [math]::Round($watch.Elapsed.TotalSeconds,1)
    }
    if($verification.migrations -ne $expectedLedger -or $verification.restored_users -ne 0){throw 'Unexpected recovered data.'}
    $verification | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $run 'evidence.json')
    $verification | ConvertTo-Json -Compress
} finally {
    if($started -and (Test-Path -LiteralPath (Join-Path $cluster 'postmaster.pid'))){ & $pgctl -D $cluster -m fast -w stop | Out-Null }
    $env:PGPASSWORD = $priorPassword
    $env:PGCONNECT_TIMEOUT = $priorTimeout
}
