<?php

declare(strict_types=1);

namespace App\Modules\CallTimes;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's Call Times and State Call Times screens (one controller, told apart by the route's kind). */
final class CallTimeController
{
    private const DEFAULTS = [
        ['12pm-5pm', 'default 12pm to 5pm calling', 1200, 1700], ['12pm-9pm', 'default 12pm to 9pm calling', 1200, 2100], ['24hours', 'default 24 hours calling', 0, 2400],
        ['5pm-9pm', 'default 5pm to 9pm calling', 1700, 2100], ['9am-5pm', 'default 9am to 5pm calling', 900, 1700], ['9am-9pm', 'default 9am to 9pm calling', 900, 2100],
    ];

    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(CallTimeRequest $request, int $organization, string $kind): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization, $kind)->orderBy('c.code')->paginate($request->integer('per_page', 50), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function show(CallTimeRequest $request, int $organization, string $code, string $kind): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $kind, $code)));
    }

    public function store(CallTimeRequest $request, int $organization, string $kind): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', $kind.'_call_time.created', function () use ($request, $organization, $kind): array {
            $input = $request->validated();
            if (DB::table('call_times')->where('organization_id', $organization)->where('kind', $kind)->where('code', $input['code'])->exists()
                || ($kind === 'call' && strtoupper($input['code']) === 'NONE')) {
                throw ValidationException::withMessages(['code' => ['This ID is already used.']]);
            }
            $this->check($organization, $kind, $input);

            return ['id' => DB::table('call_times')->insertGetId($this->values($input, $kind) + ['organization_id' => $organization, 'kind' => $kind, 'code' => $input['code'], 'revision' => 1, 'created_at' => now()])];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $kind, $request->validated('code'))), 201);
    }

    public function update(CallTimeRequest $request, int $organization, string $code, string $kind): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', $kind.'_call_time.updated', function () use ($request, $organization, $kind, $code): array {
            $row = $this->find($request, $organization, $kind, $code);
            abort_unless((int) $row->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->check($organization, $kind, $input);
            DB::table('call_times')->where('id', $row->id)->update($this->values($input, $kind) + ['revision' => $row->revision + 1]);

            return ['id' => $row->id];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $kind, $code)));
    }

    public function destroy(CallTimeRequest $request, int $organization, string $code, string $kind): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', $kind.'_call_time.deleted', function () use ($request, $organization, $kind, $code): array {
            $row = $this->find($request, $organization, $kind, $code);
            $user = $this->usedBy($organization, $kind, $code);
            if ($user !== null) {
                throw ValidationException::withMessages(['code' => ['Still used by '.$user.'. Change that first.']]);
            }
            DB::table('call_times')->where('id', $row->id)->delete();

            return ['id' => $row->id];
        });

        return ApiResponse::success($request, ['code' => $code]);
    }

    /** VICIdial installs six call times; this adds the ones that are missing. */
    public function defaults(CallTimeRequest $request, int $organization): JsonResponse
    {
        $added = $this->access->change($request, $organization, 'manage', 'call_time.defaults_added', function () use ($organization): array {
            $have = DB::table('call_times')->where('organization_id', $organization)->where('kind', 'call')->pluck('code')->all();
            $n = 0;
            foreach (self::DEFAULTS as [$code, $name, $start, $stop]) {
                if (! in_array($code, $have, true)) {
                    DB::table('call_times')->insert(['organization_id' => $organization, 'kind' => 'call', 'code' => $code, 'name' => $name, 'default_start' => $start, 'default_stop' => $stop,
                        'days' => '{}', 'state_rules' => '[]', 'holiday_rules' => '[]', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
                    $n++;
                }
            }

            return ['added' => $n];
        });

        return ApiResponse::success($request, $added);
    }

    /** A state call time rule must be a state call time of this workspace (one per state) and a holiday rule one of its holidays. */
    private function check(int $organization, string $kind, array $input): void
    {
        $group = $input['user_group_id'] ?? null;
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
        }
        $errors = [];
        $rules = $input['state_rules'] ?? [];
        if ($kind === 'call') {
            $found = DB::table('call_times')->where('organization_id', $organization)->where('kind', 'state')->whereIn('code', $rules)->pluck('state');
            if ($found->count() !== count($rules)) {
                $errors['state_rules'] = ['Every state call time must exist.'];
            } elseif ($found->count() !== $found->unique()->count()) {
                $errors['state_rules'] = ['Use one state call time for each state.'];
            }
        } elseif ($rules !== []) {
            $errors['state_rules'] = ['A state call time has no state rules.'];
        }
        $holidays = $input['holiday_rules'] ?? [];
        if ($holidays !== [] && DB::table('call_time_holidays')->where('organization_id', $organization)->whereIn('code', $holidays)->count() !== count($holidays)) {
            $errors['holiday_rules'] = ['Every holiday must exist.'];
        }
        foreach ($input['days'] ?? [] as $day => $window) {
            if ($window['start'] > $window['stop'] || ($window['start'] === $window['stop'] && $window['start'] !== 0)) {
                $errors['days.'.$day] = ['Stop must be after start (0 and 0 uses the default).'];
            }
        }
        if ($input['default_start'] > $input['default_stop']) {
            $errors['default_stop'] = ['Stop must not be before start.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function usedBy(int $organization, string $kind, string $code): ?string
    {
        if ($kind === 'state') {
            foreach (DB::table('call_times')->where('organization_id', $organization)->where('kind', 'call')->pluck('state_rules') as $rules) {
                if (in_array($code, json_decode((string) $rules, true) ?: [], true)) {
                    return 'a call time';
                }
            }

            return null;
        }
        $campaign = DB::table('campaigns as c')->join('campaign_configuration_versions as v', fn ($j) => $j->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')->where('c.organization_id', $organization)->whereNull('c.archived_at')
            ->where('o.options->vicidial->local_call_time', $code)->exists();
        if ($campaign) {
            return 'a campaign';
        }
        foreach (DB::table('inbound_groups')->where('organization_id', $organization)->pluck('settings') as $settings) {
            $f = json_decode((string) $settings, true) ?: [];
            if (($f['call_time_id'] ?? null) === $code || ($f['icbq_call_time_id'] ?? null) === $code) {
                return 'an in-group';
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function values(array $input, string $kind): array
    {
        $days = [];
        foreach ($input['days'] ?? [] as $day => $w) {
            $days[$day] = ['start' => $w['start'], 'stop' => $w['stop'], 'afterhours' => $w['afterhours'] ?? null];
        }

        return ['name' => $input['name'], 'comments' => $input['comments'] ?? null, 'user_group_id' => $input['user_group_id'] ?? null, 'state' => $kind === 'state' ? strtoupper($input['state']) : null,
            'default_start' => $input['default_start'], 'default_stop' => $input['default_stop'], 'default_afterhours' => $input['default_afterhours'] ?? null, 'days' => json_encode((object) $days),
            'state_rules' => json_encode(array_values($input['state_rules'] ?? [])), 'holiday_rules' => json_encode(array_values($input['holiday_rules'] ?? [])), 'updated_at' => now()];
    }

    /** Another Admin User Group's records are hidden from an Admin of this group (a Super Admin sees all). */
    private function visible(CallTimeRequest $request, int $organization, string $kind): Builder
    {
        $actor = $request->user();
        $query = DB::table('call_times as c')->leftJoin('organization_teams as t', 't.id', '=', 'c.user_group_id')->where('c.organization_id', $organization)->where('c.kind', $kind);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('c.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('c.user_group_id', $team)));
        }

        return $query;
    }

    private function find(CallTimeRequest $request, int $organization, string $kind, string $code): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,10}$/D', $code) === 1, 404);

        return $this->visible($request, $organization, $kind)->where('c.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['c.id', 'c.code', 'c.state', 'c.name', 'c.comments', 'c.user_group_id', 't.name as user_group', 'c.default_start', 'c.default_stop', 'c.default_afterhours', 'c.days',
            'c.state_rules', 'c.holiday_rules', 'c.revision', 'c.updated_at'];
    }

    private function row(object $c): array
    {
        $days = json_decode((string) $c->days, true) ?: [];
        $full = [];
        foreach (CallTimeSchedule::DAYS as $day) {
            $full[$day] = ['start' => (int) ($days[$day]['start'] ?? 0), 'stop' => (int) ($days[$day]['stop'] ?? 0), 'afterhours' => $days[$day]['afterhours'] ?? null];
        }

        return ['code' => $c->code, 'state' => $c->state, 'name' => $c->name, 'comments' => $c->comments, 'user_group_id' => $c->user_group_id === null ? null : (int) $c->user_group_id,
            'user_group' => $c->user_group, 'default_start' => (int) $c->default_start, 'default_stop' => (int) $c->default_stop, 'default_afterhours' => $c->default_afterhours, 'days' => $full,
            'state_rules' => json_decode((string) $c->state_rules, true) ?: [], 'holiday_rules' => json_decode((string) $c->holiday_rules, true) ?: [], 'revision' => (int) $c->revision,
            'updated_at' => \Carbon\CarbonImmutable::parse($c->updated_at)->toIso8601String()];
    }
}
