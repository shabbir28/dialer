<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Leads\UsStates;
use App\Modules\Leads\UsTimeZones;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The Dialer Settings screen: dial level, dial timeout, time zones and states of each whole campaign, and the live hopper. */
final class DialerSettingsController
{
    /** A call shows in the hopper list for this long after it was placed. */
    private const HOPPER_MINUTES = 60;

    public function __construct(private readonly DirectoryAccess $access, private readonly CampaignAccess $campaigns) {}

    /** The whole campaigns the member may see, with their saved dialer settings and what is ringing for them now. */
    public function index(DialerSettingsRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization), 403);
        $rows = $this->campaigns->scope(DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereNull('parent_id'), $request->user(), $organization)
            ->orderBy('name')->get(['id', 'name']);
        $saved = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->get()->keyBy('campaign_id');
        $ringing = $this->ringingByCampaign($organization);
        $data = $rows->map(function (object $campaign) use ($saved, $ringing, $organization): array {
            $settings = $saved->has($campaign->id) ? CampaignDialerSettings::describe($saved->get($campaign->id)) : CampaignDialerSettings::defaults();
            $group = CampaignDialerSettings::group($organization, (int) $campaign->id);

            // With VICIdial rules the campaign screen's Dial Method and Auto Dial Level pace the calls (Call Monitoring shows them).
            $dialing = app(\App\Modules\Campaigns\CampaignSettings::class)->dialing($organization, (int) $campaign->id);

            $adapted = AdaptiveDialLevel::current($organization, (int) $campaign->id);

            return ['id' => (int) $campaign->id, 'name' => $campaign->name, 'saved' => $saved->has($campaign->id),
                'dial_method' => $dialing['method'], 'auto_dial_level' => rtrim(rtrim(number_format($dialing['level'], 2, '.', ''), '0'), '.'),
                // ADAPT methods: the level the dialer has reached, and today's drop rate.
                'adaptive_level' => str_starts_with($dialing['method'], 'ADAPT_') && $adapted !== null ? (float) $adapted['level'] : null,
                'drop_percent' => AdaptiveDialLevel::dropPercent($organization, $group),
                'dial_level' => $settings['dial_level'], 'dial_timeout' => $settings['dial_timeout'], 'time_zones' => $settings['time_zones'], 'states' => $settings['states'],
                'hopper_target' => $settings['hopper_target'], 'calls_per_round' => $settings['calls_per_round'], 'vicidial_rules' => $settings['vicidial_rules'], 'amd_enabled' => $settings['amd_enabled'], 'ringing' => array_sum(array_map(fn (int $id): int => $ringing[$id] ?? 0, $group))];
        })->values()->all();

        return ApiResponse::success($request, ['campaigns' => $data, 'options' => [
            'dial_levels' => array_map(fn (int $level): array => ['level' => $level, 'calls' => CampaignDialerSettings::hopperTarget($level)], range(CampaignDialerSettings::MIN_LEVEL, CampaignDialerSettings::MAX_LEVEL)),
            'timeout' => ['min' => CampaignDialerSettings::MIN_TIMEOUT, 'max' => CampaignDialerSettings::MAX_TIMEOUT, 'default' => CampaignDialerSettings::DEFAULT_TIMEOUT],
            'calls_per_round' => ['min' => CampaignDialerSettings::MIN_PER_ROUND, 'max' => CampaignDialerSettings::MAX_PER_ROUND, 'default' => CampaignDialerSettings::DEFAULT_PER_ROUND,
                'choices' => CampaignDialerSettings::PER_ROUND_CHOICES],
            'time_zones' => UsTimeZones::all(), 'states' => UsStates::codes(),
        ]]);
    }

    public function update(DialerSettingsRequest $request, int $organization, int $campaign): JsonResponse
    {
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization), 403);
        $data = $this->access->change($request, $organization, 'manage', 'dialer.settings_changed', function () use ($request, $organization, $campaign): array {
            $row = $this->campaigns->scope(DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereNull('parent_id')->where('id', $campaign), $request->user(), $organization)->first()
                ?? throw new NotFoundHttpException();
            $input = $request->validated();
            $values = ['dial_level' => $input['dial_level'], 'dial_timeout' => $input['dial_timeout'],
                'time_zones' => json_encode(array_values($input['time_zones'])), 'states' => json_encode(array_values($input['states'])), 'updated_at' => now()]
                + (isset($input['amd_enabled']) ? ['amd_enabled' => $input['amd_enabled']] : [])
                + (isset($input['calls_per_round']) ? ['calls_per_round' => $input['calls_per_round']] : [])
                + (isset($input['vicidial_rules']) ? ['vicidial_rules' => $input['vicidial_rules']] : []);
            $exists = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', $row->id)->exists();
            if ($exists) {
                DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', $row->id)->update($values);
            } else {
                DB::table('campaign_dialer_settings')->insert($values + ['organization_id' => $organization, 'campaign_id' => $row->id, 'created_at' => now()]);
            }

            return CampaignDialerSettings::describe(DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', $row->id)->first());
        });

        return ApiResponse::success($request, $data);
    }

    /** The calls the auto dialer put through lately, newest first: ringing now, answered, or rung out and disposed as No Answer. Numbers are masked. */
    public function hopper(DialerSettingsRequest $request, int $organization, HopperQueue $queue): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization), 403);
        $visible = $this->campaigns->ids($request->user(), $organization);
        $base = fn () => DB::table('auto_dial_attempts as a')->where('a.organization_id', $organization)->whereIn('a.outcome', ['placed', 'answered', 'no_answer', 'machine'])
            ->when($visible !== null, fn ($q) => $q->whereIn('a.campaign_id', $visible === [] ? [0] : $visible));
        $now = CarbonImmutable::now();
        $rows = $base()->leftJoin('campaigns as c', 'c.id', '=', 'a.campaign_id')->leftJoin('lead_records as r', 'r.id', '=', 'a.lead_record_id')
            ->where('a.created_at', '>', $now->subMinutes(self::HOPPER_MINUTES))->orderByDesc('a.id')->limit(100)
            ->get(['a.id', 'a.number', 'a.outcome', 'a.disposition', 'a.ring_seconds', 'a.created_at', 'c.name as campaign', DB::raw("r.attributes->>'state' as state")]);
        $rungOut = "a.created_at <= now() - (coalesce(a.ring_seconds, 37) * interval '1 second')";
        $today = $base()->where('a.created_at', '>=', $now->startOfDay())
            ->selectRaw("case when a.outcome = 'placed' and $rungOut then 'no_answer' else a.outcome end as result, count(*) as total")->groupBy('result')->pluck('total', 'result');
        $ringing = $base()->where('a.outcome', 'placed')->whereRaw('not ('.$rungOut.')')->count();
        // Every whole campaign in view counts at its saved dial level, or level 1 when nobody set it.
        $levels = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->pluck('dial_level', 'campaign_id');
        $target = 0;
        $roots = [];
        foreach ($this->campaigns->scope(DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereNull('parent_id'), $request->user(), $organization)->pluck('id') as $id) {
            $target += CampaignDialerSettings::hopperTarget((int) ($levels[$id] ?? 1));
            $roots[] = (int) $id;
        }

        $waiting = $queue->forCampaigns($organization, $roots);

        return ApiResponse::success($request, [
            'queue' => $waiting,
            'summary' => ['ringing' => $ringing, 'target' => $target, 'answered_today' => (int) ($today['answered'] ?? 0), 'no_answer_today' => (int) ($today['no_answer'] ?? 0)],
            'calls' => $rows->map(function (object $row) use ($now): array {
                $ringing = $this->ringing($row, $now);

                return ['id' => (int) $row->id, 'campaign' => $row->campaign ?? 'Unknown campaign', 'number' => '••••'.substr((string) $row->number, -4), 'state' => $row->state,
                    'status' => $ringing ? 'ringing' : ($row->outcome === 'answered' ? 'answered' : ($row->outcome === 'machine' ? 'machine' : 'no_answer')),
                    'disposition' => $row->outcome === 'machine' ? ($row->disposition ?? MachineDisposition::FALLBACK) : ($row->outcome === 'answered' ? null : ($ringing ? null : 'NA')),
                    'seconds' => $ringing ? max(0, (int) CarbonImmutable::parse($row->created_at)->diffInSeconds($now, true)) : 0,
                    'placed_at' => CarbonImmutable::parse($row->created_at)->utc()->toISOString()];
            })->values()->all(),
        ]);
    }

    private function ringing(object $row, CarbonImmutable $now): bool
    {
        return $row->outcome === 'placed' && CarbonImmutable::parse($row->created_at)->gt($now->subSeconds(((int) ($row->ring_seconds ?: 37))));
    }

    /** @return array<int, int> campaign id => calls ringing now */
    private function ringingByCampaign(int $organization): array
    {
        return DB::table('auto_dial_attempts')->where('organization_id', $organization)->where('outcome', 'placed')
            ->whereRaw("created_at > now() - (coalesce(ring_seconds, 37) * interval '1 second')")->selectRaw('campaign_id, count(*) as total')->groupBy('campaign_id')
            ->pluck('total', 'campaign_id')->map(fn ($n): int => (int) $n)->all();
    }
}
