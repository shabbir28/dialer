<?php

declare(strict_types=1);

namespace App\Modules\AdminRecords;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * VICIdial's Phones, Carriers, Servers and System Settings screens. The settings are stored here only: nothing is pushed to Asterisk.
 * Secret settings (passwords, registration strings, account entries) are encrypted and never returned; leaving it empty keeps the
 * stored one and naming it in clear_secrets removes it.
 */
final class AdminRecordController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(AdminRecordRequest $request, int $organization, string $kind): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $query = $this->visible($request, $organization, $kind)->orderBy('r.code');
        if (($search = trim((string) $request->query('search', ''))) !== '') {
            $query->where(fn ($q) => $q->where('r.code', 'ilike', '%'.$search.'%')->orWhere('r.name', 'ilike', '%'.$search.'%'));
        }
        $page = $query->paginate($request->integer('per_page', 50), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($kind, $row, true));
    }

    /** The settings of the modify screen: sections, fields, choices and defaults. */
    public function schema(AdminRecordRequest $request, int $organization, string $kind): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $catalog = AdminCatalog::catalog($kind);

        return ApiResponse::success($request, ['kind' => $kind, 'title' => $catalog['title'], 'sections' => $catalog['sections']]);
    }

    public function show(AdminRecordRequest $request, int $organization, string $code, string $kind): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($kind, $this->find($request, $organization, $kind, $code), false));
    }

    public function store(AdminRecordRequest $request, int $organization, string $kind): JsonResponse
    {
        $code = (string) $request->validated('code');
        $this->access->change($request, $organization, 'manage', $kind.'.created', function () use ($request, $organization, $kind, $code): array {
            if (DB::table('admin_records')->where('organization_id', $organization)->where('kind', $kind)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => ['This '.strtolower(AdminCatalog::KINDS[$kind][0]).' already exists.']]);
            }
            $this->save($request, $organization, $kind, $code, null);
            $this->statusGroupChanged($organization, $kind, $code, []);

            return [];
        });

        return ApiResponse::success($request, $this->row($kind, $this->find($request, $organization, $kind, $code), false), 201);
    }

    public function update(AdminRecordRequest $request, int $organization, string $code, string $kind): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', $kind.'.updated', function () use ($request, $organization, $kind, $code): array {
            $current = $this->find($request, $organization, $kind, $code);
            if ((int) $current->revision !== (int) $request->validated('expected_revision')) {
                abort(409, 'Someone else changed this. Reload and try again.');
            }
            $old = $kind === 'status_group' ? array_column(app(\App\Modules\ConfigurationReview\CampaignStatusSync::class)->groupStatuses($organization, $code), 'status') : [];
            $this->save($request, $organization, $kind, $code, $current);
            $this->statusGroupChanged($organization, $kind, $code, $old);

            return [];
        });

        return ApiResponse::success($request, $this->row($kind, $this->find($request, $organization, $kind, $code), false));
    }

    public function destroy(AdminRecordRequest $request, int $organization, string $code, string $kind): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', $kind.'.deleted', function () use ($request, $organization, $kind, $code): array {
            $row = $this->find($request, $organization, $kind, $code);
            if ($kind === 'server' && $this->serverInUse($organization, (string) (json_decode((string) $row->settings, true)['server_ip'] ?? ''))) {
                throw ValidationException::withMessages(['code' => ['A phone or carrier still uses this server.']]);
            }
            $old = $kind === 'status_group' ? array_column(app(\App\Modules\ConfigurationReview\CampaignStatusSync::class)->groupStatuses($organization, $code), 'status') : [];
            DB::table('admin_records')->where('id', $row->id)->delete();
            $this->statusGroupChanged($organization, $kind, $code, $old);

            return [];
        });

        return ApiResponse::success($request, ['code' => $code]);
    }

    /** The singleton System Settings record, created from the screen's defaults when first read. */
    public function system(AdminRecordRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $row = $this->systemRow($organization);

        return ApiResponse::success($request, $this->row('system', $row ?? $this->blank($organization), false));
    }

    public function saveSystem(AdminRecordRequest $request, int $organization): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'system_settings.updated', function () use ($request, $organization): array {
            $current = $this->systemRow($organization);
            if ((int) ($current->revision ?? 0) !== (int) $request->validated('expected_revision')) {
                abort(409, 'Someone else changed this. Reload and try again.');
            }
            $this->save($request, $organization, 'system', AdminCatalog::SINGLETON, $current);

            return [];
        });

        return ApiResponse::success($request, $this->row('system', $this->systemRow($organization), false));
    }

    /** A status group's statuses are the wrap-up dispositions of the campaigns that use it. */
    private function statusGroupChanged(int $organization, string $kind, string $code, array $old): void
    {
        if ($kind === 'status_group') {
            app(\App\Modules\ConfigurationReview\CampaignStatusSync::class)->resyncGroup($organization, $code, $old);
        }
    }

    private function systemRow(int $organization): ?object
    {
        return DB::table('admin_records as r')->leftJoin('organization_teams as t', 't.id', '=', 'r.user_group_id')->where('r.organization_id', $organization)->where('r.kind', 'system')->first($this->columns());
    }

    private function save(AdminRecordRequest $request, int $organization, string $kind, string $code, ?object $current): void
    {
        $existing = $current === null ? [] : (json_decode((string) $current->settings, true) ?: []);
        $secrets = $current === null || $current->secrets === null ? [] : (json_decode(Crypt::decryptString($current->secrets), true) ?: []);
        $secretKeys = AdminCatalog::secretKeys($kind);
        $incoming = $request->validated('settings');
        $settings = [];
        foreach (AdminCatalog::defaults($kind) as $key => $default) {
            if (in_array($key, $secretKeys, true)) {
                if (($incoming[$key] ?? '') !== '') {
                    $secrets[$key] = $incoming[$key];
                }
                if (in_array($key, $request->validated('clear_secrets', []), true) && ($incoming[$key] ?? '') === '') {
                    unset($secrets[$key]);
                }

                continue;
            }
            // A key that was sent (even empty, which arrives as null) replaces the stored value, so a field can be cleared.
            $settings[$key] = (string) (array_key_exists($key, $incoming) ? $incoming[$key] : ($existing[$key] ?? $default));
        }
        $group = $request->has('user_group_id') ? $request->validated('user_group_id') : ($current->user_group_id ?? null);
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose one of the workspace\'s user groups.']]);
        }
        $nameKey = AdminCatalog::KINDS[$kind][2];
        $row = ['name' => $nameKey === null ? AdminCatalog::KINDS[$kind][0] : mb_substr((string) ($settings[$nameKey] ?? ''), 0, 255), 'user_group_id' => $group, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
            'secrets' => $secrets === [] ? null : Crypt::encryptString(json_encode($secrets, JSON_THROW_ON_ERROR)), 'updated_at' => now()];
        if ($current === null || ! isset($current->id)) {
            DB::table('admin_records')->insert($row + ['organization_id' => $organization, 'kind' => $kind, 'code' => $code, 'revision' => 1, 'created_at' => now()]);
        } else {
            DB::table('admin_records')->where('id', $current->id)->update($row + ['revision' => (int) $current->revision + 1]);
        }
    }

    private function serverInUse(int $organization, string $ip): bool
    {
        return $ip !== '' && DB::table('admin_records')->where('organization_id', $organization)->whereIn('kind', ['phone', 'carrier'])->whereRaw("settings->>'server_ip' = ?", [$ip])->exists();
    }

    private function blank(int $organization): object
    {
        return (object) ['code' => AdminCatalog::SINGLETON, 'name' => 'System Settings', 'user_group_id' => null, 'user_group' => null, 'settings' => json_encode(AdminCatalog::defaults('system')),
            'secrets' => null, 'revision' => 0, 'updated_at' => now()->toIso8601String()];
    }

    private function visible(AdminRecordRequest $request, int $organization, string $kind): Builder
    {
        $actor = $request->user();
        $query = DB::table('admin_records as r')->leftJoin('organization_teams as t', 't.id', '=', 'r.user_group_id')->where('r.organization_id', $organization)->where('r.kind', $kind);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('r.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('r.user_group_id', $team)));
        }

        return $query;
    }

    private function find(AdminRecordRequest $request, int $organization, string $kind, string $code): object
    {
        abort_unless(preg_match(AdminCatalog::KINDS[$kind][1], $code) === 1, 404);

        return $this->visible($request, $organization, $kind)->where('r.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['r.id', 'r.code', 'r.name', 'r.user_group_id', 't.name as user_group', 'r.settings', 'r.secrets', 'r.revision', 'r.updated_at'];
    }

    private function row(string $kind, object $r, bool $summary): array
    {
        $settings = json_decode((string) $r->settings, true) ?: [];
        $secrets = ($r->secrets ?? null) === null ? [] : array_keys(json_decode(Crypt::decryptString($r->secrets), true) ?: []);
        $out = ['code' => $r->code, 'name' => $r->name, 'user_group_id' => $r->user_group_id === null ? null : (int) $r->user_group_id, 'user_group' => $r->user_group ?? null,
            'revision' => (int) $r->revision, 'updated_at' => \Carbon\CarbonImmutable::parse($r->updated_at)->toIso8601String()];
        if ($summary) {
            return $out + ['summary' => array_intersect_key($settings, array_flip(AdminCatalog::KINDS[$kind][3]))];
        }

        return $out + ['settings' => $settings + array_fill_keys(AdminCatalog::secretKeys($kind), ''), 'secrets_set' => $secrets];
    }
}
