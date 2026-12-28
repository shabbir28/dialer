<?php

declare(strict_types=1);

namespace App\Modules\Amd;

use Illuminate\Support\Facades\DB;

/** The AMD setup checklist: five steps, each with its latest saved result. Only the service checks (register, detection) call AMDY. */
final class AmdSetup
{
    public const STEPS = ['key', 'register', 'connect', 'script', 'dialplan'];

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

    /** The operator confirms the dialplan hook is in place (or takes the confirmation back). */
    public function confirmDialplan(int $organization, int $user, bool $confirmed): void
    {
        $this->save($organization, $user, 'dialplan', $confirmed, null, $confirmed ? 'The operator confirmed the EAGI hook is in the dialplan.' : 'Not confirmed.', null);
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
