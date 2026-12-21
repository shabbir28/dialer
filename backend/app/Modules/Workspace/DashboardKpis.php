<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Identity\User;
use App\Modules\Monitoring\MonitoringRealtime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The dashboard's key numbers for one campaign (or all of them) over one date range, all read from this application's own
 * records: the dialer's attempts, the agents' softphone calls and the live monitoring snapshot.
 *
 * Calls = what the dialer put through (refused numbers are never dialled and do not count) + calls agents placed by hand
 * + calls agents took. A call the dialer answered and bridged to an agent shows up in both tables, so the agent's copy is
 * not counted twice.
 */
final class DashboardKpis
{
    public const RANGES = ['today', 'yesterday', '7d', '30d', 'month', 'custom'];
    private const MAX_CUSTOM_DAYS = 93;
    /** An answered auto-dialed call reaches the agent's phone within this window around the dialer's attempt. */
    private const BRIDGE_BEFORE = '15 minutes';
    private const BRIDGE_AFTER = '5 minutes';

    public function __construct(private readonly CampaignAccess $access, private readonly MonitoringRealtime $realtime) {}

    public function read(User $actor, int $organization, ?int $campaignId, string $range, ?string $from, ?string $to): array
    {
        $now = CarbonImmutable::now('UTC');
        $zone = (string) (DB::table('organization_settings_versions')->where('organization_id', $organization)->orderByDesc('version')->value('timezone') ?? 'UTC');
        [$start, $end, $label] = $this->window($range, $from, $to, $zone, $now);
        $allowed = $this->access->ids($actor, $organization);
        $campaigns = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed === [] ? [0] : $allowed))
            ->orderBy('name')->limit(200)->get(['id', 'name', 'parent_id']);
        $selected = $campaignId === null ? null : $campaigns->firstWhere('id', $campaignId);
        abort_if($campaignId !== null && $selected === null, 404);
        // A whole campaign includes its groups; a group stands alone.
        $scope = $selected === null ? $allowed
            : $campaigns->filter(fn ($c): bool => (int) $c->id === (int) $selected->id || (int) $c->parent_id === (int) $selected->id)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $localEnd = $end->setTimezone($zone)->subSecond();

        return [
            'observed_at' => $now->toISOString(),
            'timezone' => $zone,
            'scope' => ['campaign_id' => $selected === null ? null : (int) $selected->id, 'label' => $selected->name ?? 'All campaigns'],
            'window' => ['range' => $range, 'from' => $start->setTimezone($zone)->toDateString(), 'to' => $localEnd->toDateString(), 'label' => $label],
            'campaigns' => $campaigns->map(fn ($c): array => ['id' => (int) $c->id, 'name' => $c->name, 'parent_id' => $c->parent_id === null ? null : (int) $c->parent_id])->all(),
            'live' => $actor->hasPermission('monitoring.read', $organization) ? $this->live($organization, $allowed, $selected === null ? null : (int) $selected->id) : null,
            'totals' => $actor->hasPermission('calls.read', $organization) ? $this->totals($organization, $scope, $start, $end) : null,
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} start (inclusive) and end (exclusive) in UTC, and a label */
    private function window(string $range, ?string $from, ?string $to, string $zone, CarbonImmutable $now): array
    {
        $today = $now->setTimezone($zone)->startOfDay();
        [$start, $end, $label] = match ($range) {
            'yesterday' => [$today->subDay(), $today, 'Yesterday'],
            '7d' => [$today->subDays(6), $today->addDay(), 'Last 7 days'],
            '30d' => [$today->subDays(29), $today->addDay(), 'Last 30 days'],
            'month' => [$today->startOfMonth(), $today->addDay(), 'This month'],
            'custom' => [
                CarbonImmutable::createFromFormat('!Y-m-d', (string) $from, $zone),
                CarbonImmutable::createFromFormat('!Y-m-d', (string) $to, $zone)->addDay(),
                'Custom range',
            ],
            default => [$today, $today->addDay(), 'Today'],
        };
        if ($range === 'custom' && $start->diffInDays($end) > self::MAX_CUSTOM_DAYS) {
            throw ValidationException::withMessages(['to' => ['Choose a range of at most '.self::MAX_CUSTOM_DAYS.' days.']]);
        }

        return [$start->utc(), $end->utc(), $label];
    }

    /** @param list<int>|null $allowed */
    private function live(int $organization, ?array $allowed, ?int $campaignId): array
    {
        $report = $this->realtime->read($organization, $allowed, $campaignId, null, false);
        $live = $report['live'];
        $states = array_count_values(array_column($report['agents'], 'status'));

        return [
            'active_calls' => (int) $live['active_calls'], 'ringing' => (int) $live['ringing'], 'waiting' => (int) $live['waiting'],
            'connected' => max(0, (int) $live['active_calls'] - (int) $live['ringing'] - (int) $live['waiting']),
            'agents' => [
                'total' => count($report['agents']), 'ready' => $states['READY'] ?? 0, 'on_call' => ($states['INCALL'] ?? 0) + ($states['RINGING'] ?? 0),
                'wrap_up' => $states['DISPO'] ?? 0, 'paused' => $states['PAUSED'] ?? 0,
            ],
        ];
    }

    /** @param list<int>|null $scope Campaign ids in view; null means every campaign. */
    private function totals(int $organization, ?array $scope, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $now = $this->counts($organization, $scope, $start, $end);
        $length = (int) $start->diffInSeconds($end);
        $before = $this->counts($organization, $scope, $start->subSeconds($length), $start);
        $talk = $this->softphone($organization, $scope, $start, $end)->where('s.outcome', 'completed')->where('s.duration_seconds', '>', 0)
            ->selectRaw('count(*) as calls, avg(s.duration_seconds) as seconds')->first();
        $change = $before['calls'] > 0 ? (int) round((($now['calls'] - $before['calls']) / $before['calls']) * 100) : null;

        return [
            'calls' => $now['calls'], 'answered' => $now['answered'], 'previous_calls' => $before['calls'], 'change_percent' => $change,
            'answer_rate' => $now['calls'] > 0 ? round(100 * $now['answered'] / $now['calls'], 1) : null,
            'dialer_calls' => $now['dialer'], 'manual_calls' => $now['manual'], 'inbound_calls' => $now['inbound'],
            'inbound_missed' => $now['missed'],
            'drop_rate' => $now['inbound'] > 0 ? round(100 * $now['missed'] / $now['inbound'], 1) : null,
            'talk_calls' => (int) ($talk->calls ?? 0), 'avg_talk_seconds' => $talk->seconds === null ? null : (int) round((float) $talk->seconds),
        ];
    }

    /** @param list<int>|null $scope */
    private function counts(int $organization, ?array $scope, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $dialer = DB::table('auto_dial_attempts as a')->where('a.organization_id', $organization)->where('a.outcome', '<>', 'refused')
            ->where('a.created_at', '>=', $start)->where('a.created_at', '<', $end)
            ->when($scope !== null, fn ($q) => $q->whereIn('a.campaign_id', $scope === [] ? [0] : $scope))
            ->selectRaw("count(*) as total, count(*) filter (where a.outcome = 'answered') as answered")->first();
        $manual = $this->softphone($organization, $scope, $start, $end)->where('s.direction', 'outbound')
            ->selectRaw("count(*) as total, count(*) filter (where s.outcome = 'completed') as answered")->first();
        $bridged = "exists (select 1 from auto_dial_attempts b where b.organization_id = s.organization_id and b.outcome = 'answered'"
            ." and right(b.number, 10) = right(regexp_replace(s.number, '[^0-9]', '', 'g'), 10)"
            .' and b.created_at between s.started_at - interval \''.self::BRIDGE_BEFORE.'\' and s.started_at + interval \''.self::BRIDGE_AFTER.'\')';
        $inbound = $this->softphone($organization, $scope, $start, $end)->where('s.direction', 'inbound')->whereRaw('not '.$bridged)
            ->selectRaw("count(*) as total, count(*) filter (where s.outcome = 'completed') as answered, count(*) filter (where s.outcome in ('missed', 'declined')) as missed")->first();

        return [
            'calls' => (int) $dialer->total + (int) $manual->total + (int) $inbound->total,
            'answered' => (int) $dialer->answered + (int) $manual->answered + (int) $inbound->answered,
            'dialer' => (int) $dialer->total, 'manual' => (int) $manual->total, 'inbound' => (int) $inbound->total, 'missed' => (int) $inbound->missed,
        ];
    }

    /** Agents' softphone calls in the window; with a campaign in view, only those of agents assigned to it. */
    private function softphone(int $organization, ?array $scope, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return DB::table('softphone_calls as s')->where('s.organization_id', $organization)
            ->where('s.started_at', '>=', $start)->where('s.started_at', '<', $end)
            ->when($scope !== null, fn ($q) => $q->whereIn('s.user_id', DB::table('campaign_assignments')->where('organization_id', $organization)
                ->whereIn('campaign_id', $scope === [] ? [0] : $scope)->select('user_id')));
    }
}
