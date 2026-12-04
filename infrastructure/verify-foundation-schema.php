<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;

final class FoundationSchemaConflict extends RuntimeException
{
}

function requireState(bool $valid, string $message): void
{
    if (!$valid) {
        throw new FoundationSchemaConflict($message);
    }
}

/** Check the catalog representation of one existing Laravel-owned relation. */
function checkTable(Connection $db, string $name, array $types, array $constraints): void
{
    $columns = $db->select(<<<'SQL'
        SELECT column_name, data_type, is_nullable, column_default, is_identity, character_maximum_length
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = ?
        ORDER BY ordinal_position
        SQL, [$name]);
    $actual = [];
    foreach ($columns as $column) {
        $actual[$column->column_name] = $column->data_type;
        requireState($column->is_nullable === 'NO', 'An existing M01 column has incompatible nullability.');
        if ($column->column_name === 'id') {
            $sequence = $db->scalar('SELECT pg_get_serial_sequence(?, ?)', ['public.'.$name, 'id']);
            requireState($sequence === 'public.'.$name.'_id_seq', 'An existing M01 ID has an incompatible sequence.');
            $default = (string) $column->column_default;
            requireState($column->is_identity === 'YES'
                || in_array($default, ["nextval('{$name}_id_seq'::regclass)", "nextval('public.{$name}_id_seq'::regclass)"], true),
                'An existing M01 ID has an incompatible default.');
        } elseif ($column->column_name === 'failed_at') {
            requireState(in_array(strtolower((string) $column->column_default), ['current_timestamp', 'now()'], true),
                'The failed job timestamp default differs from the migration.');
        } else {
            requireState($column->column_default === null, 'An existing M01 column has an unexpected default.');
        }
        if ($column->column_name === 'migration') {
            requireState((int) $column->character_maximum_length === 255, 'The migration ledger has an incompatible name column.');
        }
    }
    ksort($actual);
    ksort($types);
    requireState($actual === $types, 'An existing M01 table has an incompatible column set.');

    $keys = array_map(static fn ($row) => $row->definition, $db->select(<<<'SQL'
        SELECT pg_get_constraintdef(oid) AS definition
        FROM pg_constraint
        WHERE conrelid = to_regclass(?) AND contype IN ('p', 'u', 'c', 'f', 'x')
        SQL, ['public.'.$name]));
    sort($keys);
    sort($constraints);
    requireState($keys === $constraints, 'An existing M01 table has conflicting or missing constraints.');
}

$stage = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || $argc !== 2 || !in_array($stage, ['before', 'after'], true)) {
    fwrite(STDERR, "Usage: php infrastructure/verify-foundation-schema.php before|after\n");
    exit(2);
}

try {
    $backend = dirname(__DIR__).'/backend';
    requireState(is_file($backend.'/vendor/autoload.php'), 'Install the locked backend dependencies first.');
    require $backend.'/vendor/autoload.php';
    $profile = getenv('APP_ENV') ?: 'local';
    requireState(in_array($profile, ['local', 'testing'], true), 'Expected a local development or isolated testing profile.');
    $profileFile = $profile === 'testing' ? '.env.testing' : '.env';
    requireState(is_file($backend.'/'.$profileFile), 'The private database profile is missing.');
    $private = Dotenv::parse(file_get_contents($backend.'/'.$profileFile));
    requireState(($private['APP_ENV'] ?? '') === $profile, 'The private profile environment does not match.');
    foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
        requireState(isset($private[$key]) && $private[$key] !== '', 'The private PostgreSQL profile is incomplete.');
    }

    $app = require $backend.'/bootstrap/app.php';
    requireState(!$app->configurationIsCached(), 'Use an uncached private profile for the schema verifier.');
    $app->make(Kernel::class)->bootstrap();
    requireState($app->environmentFile() === $profileFile && $app->environment() === $profile,
        'Laravel selected an unexpected environment file.');
    $db = $app->make('db')->connection();
    $config = $db->getConfig();
    if ($stage === 'before') {
        // On an empty ledger Laravel can import a schema dump before running a --path migration.
        $dumpBase = $backend.'/database/schema/'.$db->getName().'-schema';
        requireState(!is_file($dumpBase.'.sql') && !is_file($dumpBase.'.dump'),
            'Review the local schema dump before applying a single M01 migration.');
    }
    foreach (['driver' => 'DB_CONNECTION', 'host' => 'DB_HOST', 'port' => 'DB_PORT', 'database' => 'DB_DATABASE',
              'username' => 'DB_USERNAME', 'password' => 'DB_PASSWORD'] as $setting => $key) {
        requireState((string) ($config[$setting] ?? '') === $private[$key], 'Effective PostgreSQL settings differ from the private profile.');
    }
    unset($private);
    $db->beginTransaction();
    try {
        $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $identity = $db->selectOne(<<<'SQL'
            SELECT (current_database() = ? AND current_user = ? AND inet_server_port() = ?
                AND inet_server_addr() IN ('127.0.0.1'::inet, '::1'::inet)
                AND current_schema() = 'public' AND NOT datistemplate)::int AS matches
            FROM pg_database WHERE datname = current_database()
            SQL, [$config['database'], $config['username'], (int) $config['port']]);
        requireState((int) ($identity->matches ?? 0) === 1, 'The live connection does not match the local profile or schema.');

        $present = [];
        foreach (['migrations', 'failed_jobs'] as $name) {
            $kind = $db->scalar('SELECT relkind FROM pg_class WHERE oid = to_regclass(?)', ['public.'.$name]);
            $present[$name] = $kind !== null;
            if ($kind === null) {
                $reserved = [$name.'_id_seq', $name.'_pkey'];
                if ($name === 'failed_jobs') {
                    $reserved[] = 'failed_jobs_uuid_unique';
                }
                foreach ($reserved as $object) {
                    requireState($db->scalar('SELECT to_regclass(?)', ['public.'.$object]) === null,
                        'A reserved M01 index or sequence name is already in use.');
                }
                requireState($db->scalar('SELECT to_regtype(?)', ['public.'.$name]) === null,
                    'A reserved M01 table name conflicts with an existing type.');
                continue;
            }
            requireState($kind === 'r', 'A reserved M01 table name belongs to a different relation type.');
        }

        $entries = 0;
        if ($present['migrations']) {
            checkTable($db, 'migrations', ['id' => 'integer', 'migration' => 'character varying', 'batch' => 'integer'], ['PRIMARY KEY (id)']);
            $hooks = $db->scalar(<<<'SQL'
                SELECT (SELECT count(*) FROM pg_trigger WHERE tgrelid = 'public.migrations'::regclass AND NOT tgisinternal AND tgenabled <> 'D')
                     + (SELECT count(*) FROM pg_rewrite WHERE ev_class = 'public.migrations'::regclass AND ev_enabled <> 'D')
                     + (SELECT relrowsecurity::int FROM pg_class WHERE oid = 'public.migrations'::regclass)
                SQL);
            requireState((int) $hooks === 0, 'Review existing ledger triggers, rules or row security before applying the migration.');
            $entry = $db->selectOne('SELECT count(*) AS total, min(batch) AS batch FROM public.migrations WHERE migration = ?',
                ['2026_12_02_000001_create_failed_jobs_table']);
            $entries = (int) $entry->total;
            requireState($entries <= 1 && ($entries === 0 || (int) $entry->batch > 0), 'The M01 migration ledger entry conflicts.');
        }
        requireState($present['failed_jobs'] === ($entries === 1), 'The failed-jobs relation and M01 migration ledger disagree.');
        if ($present['failed_jobs']) {
            checkTable($db, 'failed_jobs', [
                'id' => 'bigint', 'uuid' => 'uuid', 'connection' => 'text', 'queue' => 'text',
                'payload' => 'text', 'exception' => 'text', 'failed_at' => 'timestamp with time zone',
            ], ['PRIMARY KEY (id)', 'UNIQUE (uuid)']);
        } else {
            requireState($stage === 'before', 'The expected M01 migration is still pending.');
            requireState((int) $db->scalar("SELECT has_schema_privilege(current_user, 'public', 'CREATE')::int") === 1,
                'The configured role cannot create the pending M01 objects.');
            if ($present['migrations']) {
                requireState((int) $db->scalar("SELECT (has_table_privilege('public.migrations', 'INSERT') AND has_sequence_privilege(pg_get_serial_sequence('public.migrations','id'), 'USAGE'))::int") === 1,
                    'The configured role cannot append the migration receipt.');
            }
        }
        $tables = (int) $db->scalar("SELECT count(*) FROM pg_class WHERE relnamespace = 'public'::regnamespace AND relkind IN ('r','p')");
        $ownedNames = (int) $present['failed_jobs'] + (int) $present['migrations'];
        $result = [
            'profile' => $profile, 'stage' => $stage, 'verified_identity' => true, 'unrelated_public_tables' => $tables - $ownedNames,
            'foundation_tables' => $ownedNames, 'foundation_migration_entries' => $entries,
            'pending_foundation_migrations' => 1 - $entries,
        ];
    } finally {
        $db->rollBack();
    }
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (FoundationSchemaConflict $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    // The class and SQLSTATE identify the failure category without exposing connection details.
    $category = get_class($error);
    $code = (string) $error->getCode();
    $state = preg_match('/\A[A-Z0-9]{5}\z/', $code) ? ' (SQLSTATE '.$code.')' : '';
    fwrite(STDERR, "Private schema check failed at ".$category.$state.".\n");
    exit(1);
}
