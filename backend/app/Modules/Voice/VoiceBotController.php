<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\User;
use App\Modules\Carriers\TrunkAllowlist;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\AsteriskCallProvider;
use App\Modules\Provider\CallProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Registers the voice bots: name, the IP address they may call from, an optional DID, and the campaign they work for. */
final class VoiceBotController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly CampaignAccess $campaigns, private readonly CallProvider $provider) {}

    public function index(VoiceBotRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $bots = DB::table('voice_bots as b')->leftJoin('campaigns as c', 'c.id', '=', 'b.campaign_id')->where('b.organization_id', $organization)->orderBy('b.name')
            ->get(['b.id', 'b.name', 'b.ip', 'b.did', 'b.campaign_id', 'b.active', 'b.mode', 'b.token_hash', 'c.name as campaign']);
        $campaigns = $this->campaigns->scope(DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereNull('parent_id'), $request->user(), $organization)
            ->orderBy('name')->get(['id', 'name']);

        $period = (string) $request->validated('period', 'today');
        $results = VoiceBotResults::forBots($organization, $bots->pluck('id')->map(fn ($id): int => (int) $id)->all(), $period,
            \App\Modules\CallTimes\CallTimeSchedule::organizationZone($organization));

        return ApiResponse::success($request, [
            'bots' => $bots->map(fn (object $bot): array => $this->present($bot) + ['whitelist' => $this->whitelist((string) $bot->ip),
                'results' => $results[(int) $bot->id]])->values()->all(),
            'period' => $period,
            'campaigns' => $campaigns->map(fn (object $c): array => ['id' => (int) $c->id, 'name' => $c->name])->values()->all(),
            // The bot chosen for a campaign or group in the campaign listing (bot_id null: no bot there).
            'assignments' => DB::table('campaign_bots')->where('organization_id', $organization)->get(['campaign_id', 'bot_id'])
                ->map(fn (object $a): array => ['campaign_id' => (int) $a->campaign_id, 'bot_id' => $a->bot_id === null ? null : (int) $a->bot_id])->values()->all(),
            // Where a bot sends the customer when it wants an agent: the number 8888<N> (N = this workspace, 1-9) or the queue name.
            'handover' => ['extension' => $organization >= 1 && $organization <= 9 ? '8888'.$organization : null, 'queue' => 'org'.$organization.'support',
                'host' => (string) config('dialer.sip_host'), 'port' => 5060],
        ]);
    }

    public function store(VoiceBotRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'bot.created', function () use ($request, $organization): array {
            $input = $this->checked($request, $organization, null);
            $id = DB::table('voice_bots')->insertGetId($input + ['organization_id' => $organization, 'created_at' => now(), 'updated_at' => now()]);

            return $this->one($organization, $id);
        });

        $this->letIn();

        return ApiResponse::success($request, $data + ['whitelist' => $this->whitelist((string) $data['ip'])], 201);
    }

    public function update(VoiceBotRequest $request, int $organization, int $bot): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'bot.updated', function () use ($request, $organization, $bot): array {
            $this->find($organization, $bot);
            DB::table('voice_bots')->where('id', $bot)->update($this->checked($request, $organization, $bot) + ['updated_at' => now()]);

            return $this->one($organization, $bot);
        });

        $this->letIn();

        return ApiResponse::success($request, $data + ['whitelist' => $this->whitelist((string) $data['ip'])]);
    }

    /** Live SIP ping of every bot's server: the round trip in milliseconds, or down when nothing answers. */
    public function ping(VoiceBotRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $bots = DB::table('voice_bots')->where('organization_id', $organization)->get(['id', 'ip']);
        // Only a public IPv4 address is probed: the server is never made to send packets to its own network.
        $targets = $bots->filter(fn (object $b): bool => VoiceBots::endpointFor((string) $b->ip) !== null && TrunkAllowlist::publicIpv4((string) $b->ip))->mapWithKeys(fn (object $b): array => [(int) $b->id => (string) $b->ip])->all();
        $echo = BotPing::icmpStart($targets);
        $sip = $targets === [] ? [] : BotPing::run($targets);
        $icmp = BotPing::icmpResult($echo);

        return ApiResponse::success($request, ['pings' => $bots->map(function (object $b) use ($targets, $sip, $icmp): array {
            $id = (int) $b->id;
            if (! isset($targets[$id])) {
                return ['bot_id' => $id, 'status' => 'unsupported', 'ms' => null, 'sip_ms' => null];
            }
            $ms = $icmp[$id] ?? $sip[$id] ?? null;

            return ['bot_id' => $id, 'status' => $ms === null ? 'down' : 'up', 'ms' => $ms, 'sip_ms' => $sip[$id] ?? null];
        })->values()->all(), 'checked_at' => now()->toIso8601String()]);
    }

    /** Chooses the bot (or none) that takes the answered calls of one campaign or group. */
    public function assign(VoiceBotRequest $request, int $organization, int $campaign): JsonResponse
    {
        // A Campaign Admin chooses the bot of their own campaign (campaign access is checked below); everyone else needs workspace management.
        $data = $this->access->change($request, $organization, $request->user()->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) ? 'view' : 'manage', 'bot.assigned', function () use ($request, $organization, $campaign): array {
            $input = $request->validated();
            $visible = $this->campaigns->scope(DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->where('id', $campaign), $request->user(), $organization)->first(['id', 'parent_id']);
            if ($visible === null) {
                throw new NotFoundHttpException();
            }
            $root = $visible->parent_id === null ? (int) $visible->id : (int) $visible->parent_id;
            if ($input['bot_id'] !== null && ! DB::table('voice_bots')->where('organization_id', $organization)->where('id', $input['bot_id'])->where('campaign_id', $root)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['bot_id' => ['Choose an active bot of this campaign.']]);
            }
            DB::table('campaign_bots')->upsert([['organization_id' => $organization, 'campaign_id' => $campaign, 'bot_id' => $input['bot_id'], 'created_at' => now(), 'updated_at' => now()]], ['campaign_id'], ['bot_id', 'updated_at']);

            return ['campaign_id' => $campaign, 'bot_id' => $input['bot_id']];
        });

        return ApiResponse::success($request, $data);
    }

    /** A new hand-over token for the bot. It is shown once; the old one stops working. */
    public function token(VoiceBotRequest $request, int $organization, int $bot): JsonResponse
    {
        $token = 'bot_'.bin2hex(random_bytes(24));
        $data = $this->access->change($request, $organization, 'manage', 'bot.token_created', function () use ($organization, $bot, $token): array {
            $this->find($organization, $bot);
            DB::table('voice_bots')->where('id', $bot)->update(['token_hash' => hash('sha256', $token), 'updated_at' => now()]);

            return ['id' => $bot];
        });

        return ApiResponse::success($request, $data + ['token' => $token], 201);
    }

    public function destroy(VoiceBotRequest $request, int $organization, int $bot): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'bot.deleted', function () use ($organization, $bot): array {
            $this->find($organization, $bot);
            DB::table('voice_bots')->where('id', $bot)->delete();

            return ['id' => $bot];
        });

        $this->letIn();

        return ApiResponse::success($request, $data);
    }

    /**
     * Where the bot's address stands on the call server: whitelisted (its endpoint exists), pending (written, the server has not
     * picked it up yet), unsupported (a range or IPv6 cannot be let in here) or unknown (no live call server).
     */
    private function whitelist(string $ip): string
    {
        $endpoint = VoiceBots::endpointFor($ip);
        if ($endpoint === null || ! TrunkAllowlist::publicIpv4($ip)) {
            return 'unsupported';
        }
        if (! $this->provider instanceof AsteriskCallProvider) {
            return 'unknown';
        }

        return $this->provider->endpointExists($endpoint) ? 'whitelisted' : 'pending';
    }

    /** Writes the generated allow list, which the call server's helper turns into the firewall rule and the PJSIP endpoint. */
    private function letIn(): void
    {
        app(TrunkAllowlist::class)->sync();
    }

    /** @return array<string, mixed> the validated fields, with the campaign checked and the one-active-bot rule applied */
    private function checked(VoiceBotRequest $request, int $organization, ?int $self): array
    {
        $input = $request->validated();
        $errors = [];
        if (DB::table('voice_bots')->where('organization_id', $organization)->where('name', $input['name'])->when($self !== null, fn ($q) => $q->where('id', '<>', $self))->exists()) {
            $errors['name'] = ['A bot with this name already exists.'];
        }
        if ($input['campaign_id'] !== null) {
            $visible = $this->campaigns->scope(DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereNull('parent_id')->where('id', $input['campaign_id']), $request->user(), $organization)->exists();
            if (! $visible) {
                $errors['campaign_id'] = ['Choose a whole campaign of this workspace.'];
            }
        }
        if ($input['active'] === true && $input['did'] === null) {
            $errors['did'] = ['A bot needs its DID before it can be switched on.'];
        }
        if ($input['active'] === true && VoiceBots::endpointFor($input['ip']) === null) {
            $errors['ip'] = ['To switch a bot on, give the one IPv4 address it calls from (not a range).'];
        }
        if ($input['active'] === true && $input['campaign_id'] !== null
            && DB::table('voice_bots')->where('organization_id', $organization)->where('campaign_id', $input['campaign_id'])->where('active', true)->where('mode', $input['mode'] ?? 'auto_dial')->when($self !== null, fn ($q) => $q->where('id', '<>', $self))->exists()) {
            $errors['campaign_id'] = ['This campaign already has an active bot in this mode.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['name' => $input['name'], 'ip' => $input['ip'], 'did' => $input['did'], 'campaign_id' => $input['campaign_id'], 'active' => $input['active']] + (isset($input['mode']) ? ['mode' => $input['mode']] : []);
    }

    private function find(int $organization, int $bot): object
    {
        return DB::table('voice_bots')->where('organization_id', $organization)->where('id', $bot)->first() ?? throw new NotFoundHttpException();
    }

    /** @return array<string, mixed> */
    private function one(int $organization, int $id): array
    {
        return $this->present(DB::table('voice_bots as b')->leftJoin('campaigns as c', 'c.id', '=', 'b.campaign_id')->where('b.organization_id', $organization)->where('b.id', $id)
            ->first(['b.id', 'b.name', 'b.ip', 'b.did', 'b.campaign_id', 'b.active', 'b.mode', 'b.token_hash', 'c.name as campaign']));
    }

    /** @return array<string, mixed> */
    private function present(object $bot): array
    {
        return ['id' => (int) $bot->id, 'name' => $bot->name, 'ip' => $bot->ip, 'did' => $bot->did, 'campaign_id' => $bot->campaign_id === null ? null : (int) $bot->campaign_id,
            'campaign' => $bot->campaign, 'active' => (bool) $bot->active, 'mode' => (string) ($bot->mode ?? 'auto_dial'), 'has_token' => $bot->token_hash !== null];
    }
}
