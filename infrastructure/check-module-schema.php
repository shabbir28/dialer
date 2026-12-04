<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

/** Inspect only catalog metadata and the application's Laravel migration ledger. */
$backend = dirname(__DIR__).'/backend';
require $backend.'/vendor/autoload.php';
try {
    $stage = $argv[1] ?? '';
    $files = array_slice($argv, 2);
    if (!in_array($stage, ['before', 'after'], true) || !$files) {
        throw new InvalidArgumentException();
    }
    $app = require $backend.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $db = $app->make('db')->connection('pgsql');
    $db->beginTransaction();
    $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    foreach ($files as $name) {
        if (!preg_match('/\A\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php\z/', $name)) {
            throw new InvalidArgumentException();
        }
        $source = file_get_contents($backend.'/database/migrations/'.$name);
        preg_match_all(<<<'PATTERN'
            ~Schema::create\(\s*(['"])([a-z][a-z_0-9]*)\1\s*,~
            PATTERN, $source, $matches);
        $relations = array_unique($matches[2]);
        $columns = $name === '2026_12_03_000901_add_direction_and_queue_code_to_call_records_table.php' ? ['direction','queue_code'] : [];
        $columnTable = 'call_records';
        if ($name === '2026_12_03_002103_add_client_key_prefix_to_personal_access_tokens_table.php') {
            $columns = ['prefix'];
            $columnTable = 'personal_access_tokens';
        }
        if (!$relations && !$columns) {
            throw new LogicException('No catalog check is registered for this migration.');
        }
        $receipt = $db->table('migrations')->where('migration', substr($name, 0, -4))->count();
        if ($receipt > 1 || ($stage === 'after' && $receipt !== 1)) {
            throw new LogicException('Migration history mismatch.');
        }
        foreach ($columns as $column) {
            $exists = $db->table('information_schema.columns')->where('table_schema','public')
                ->where('table_name',$columnTable)->where('column_name',$column)->exists();
            if ($exists !== ($receipt === 1)) {
                throw new LogicException('An existing column conflicts with the forward migration.');
            }
        }
        foreach ($relations as $relation) {
            $kind = $db->scalar('select relkind from pg_class where oid = to_regclass(?)', ['public.'.$relation]);
            $type = $db->scalar('select to_regtype(?)', ['public.'.$relation]);
            if ($receipt ? $kind !== 'r' : ($kind !== null || $type !== null)) {
                throw new LogicException('An application relation conflicts with its migration history.');
            }
        }
        echo substr($name, 0, -4).' '.($receipt ? 'applied' : 'pending').' ('.count($relations)." tables, ".count($columns)." additional columns verified)\n";
    }
    $db->rollBack();
} catch (Throwable) {
    fwrite(STDERR, "Module catalog check failed; inspect the private profile or schema before writing.\n");
    exit(1);
}
