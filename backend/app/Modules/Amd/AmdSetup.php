<?php

declare(strict_types=1);

namespace App\Modules\Amd;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The AMD setup checklist: seven steps, each with its latest saved result. Only the service checks (register, detection) call AMDY. */
final class AmdSetup
{
    public const STEPS = ['key', 'register', 'connect', 'script', 'database', 'listener', 'dialplan'];

    public function __construct(private readonly AmdyGateway $gateway) {}

    public function keyConfigured(): bool
    {
        $key = config('amdy.api_key');

        // AMDY keys look like amd_live_ followed by 32 hex characters; the docs also mention plain 64-character hex keys.
        return is_string($key) && preg_match('/^(amd_live_[0-9a-f]{32}|[0-9a-f]{64})$/Di', $key) === 1;
    }

    public function scriptReady(): bool
    {
        $path = (string) config('amdy.script');

        return $path !== '' && is_file($path) && is_readable($path);
    }

    public function databaseReady(): bool
    {
        return Schema::hasColumn('campaign_dialer_settings', 'amd_enabled') && Schema::hasColumn('auto_dial_attempts', 'disposition');
    }

    /** The dialer manager user's read line includes the "user" class, so the call listener hears the AmdMachine event. */
    public function listenerReady(): bool
    {
        $text = $this->read((string) config('amdy.manager_file'));

        return $text !== null && preg_match('/^\s*read\s*=\s*([^;\n]*)/mi', $text, $match) === 1
            && in_array('user', array_map('trim', explode(',', strtolower($match[1]))), true);
    }

    /** The auto-dial context calls the detection script and reports a machine. */
    public function dialplanReady(): bool
    {
        $text = $this->read((string) config('amdy.dialplan_file'));

        return $text !== null && str_contains($text, 'amdy-amd.py') && str_contains($text, 'AMD_ON') && str_contains($text, 'AmdMachine');
    }

    private function read(string $path): ?string
    {
        $text = $path !== '' && is_file($path) && is_readable($path) ? @file_get_contents($path) : false;

        return is_string($text) ? $text : null;
    }

    /** @return array{steps: list<array<string, mixed>>, ready: bool} */
    public function status(int $organization): array
    {
        $saved = DB::table('amd_setup_checks')->where('organization_id', $organization)->get()->keyBy('step');
        $keyOk = $this->keyConfigured();
        $scriptOk = $this->scriptReady();
        $path = (string) config('amdy.script');
        $steps = [];
        foreach (self::STEPS as $number => $step) {
            $row = $saved->get($step);
            $auto = match ($step) {
                'key' => [$keyOk, $keyOk ? 'The API key is set on the server.' : 'AMDY_API_KEY is missing or is not a valid AMDY key (amd_live_ followed by 32 characters).'],
                'script' => [$scriptOk, $scriptOk ? 'The detection script is installed.' : 'No readable script at '.$path.'.'],
                'database' => [$db = $this->databaseReady(), $db ? 'The database has the AMD columns.' : 'The AMD migration has not run. Deploy with --migrate.'],
                'listener' => [$listener = $this->listenerReady(), $listener ? 'The call listener is allowed to hear AMD events.' : 'The dialer manager user has no "user" in its read line, or the file cannot be read.'],
                'dialplan' => [$plan = $this->dialplanReady(), $plan ? 'The auto-dial context has the AMD hook.' : 'The AMD hook is not in the auto-dial context (or the file cannot be read).'],
                default => null,
            };
            $steps[] = [
                'step' => $step,
                'number' => $number + 1,
                'ok' => $auto !== null ? $auto[0] : (bool) ($row->ok ?? false),
                'checked' => $auto !== null || $row !== null,
                'http_status' => $row->http_status ?? null,
                'message' => $auto !== null ? $auto[1] : ($row->message ?? 'Not checked yet.'),
                'result' => $row->result ?? null,
                'checked_at' => $row !== null ? str_replace(' ', 'T', substr((string) $row->checked_at, 0, 19)).'Z' : null,
                'runnable' => in_array($step, ['register', 'connect'], true) && $keyOk,
                'script_path' => $step === 'script' ? $path : null,
            ];
        }

        return ['steps' => $steps, 'ready' => collect($steps)->every(fn (array $step): bool => $step['ok'])];
    }

    /** Run one service check (register or connect), save and return its result. Needs the key. */
    public function run(int $organization, int $user, string $step): AmdyReply
    {
        abort_unless($this->keyConfigured(), 422, 'Set AMDY_API_KEY on the server first (step 1).');
        $reply = $step === 'register' ? $this->gateway->registerIp() : $this->gateway->detect();
        $this->save($organization, $user, $step, $reply->ok, $reply->status, $reply->message, $reply->result);

        return $reply;
    }

    private function save(int $organization, int $user, string $step, bool $ok, ?int $status, string $message, ?string $result): void
    {
        DB::table('amd_setup_checks')->upsert([[
            'organization_id' => $organization, 'step' => $step, 'ok' => $ok, 'http_status' => $status,
            'message' => mb_substr($message, 0, 300), 'result' => $result !== null ? mb_substr($result, 0, 120) : null,
            'checked_by' => $user, 'checked_at' => now(),
        ]], ['organization_id', 'step'], ['ok', 'http_status', 'message', 'result', 'checked_by', 'checked_at']);
    }
}
