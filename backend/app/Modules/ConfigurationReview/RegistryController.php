<?php

declare(strict_types=1);

namespace App\Modules\ConfigurationReview;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class RegistryController
{
    public function __construct(private readonly DirectoryAccess $directory, private readonly ProviderRead $provider, private readonly InventoryProfiles $profiles,
        private readonly CampaignAccess $campaigns, private readonly CampaignStatusSync $statuses) {}

    public function index(RegistryRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $type = RegistryType::for($request);
        $rows = $type->model()::where('organization_id', $organization)
            ->when($request->routeIs('carriers.index.key'), fn ($query) => $query->where('kind','endpoint'))
            ->when($type === RegistryType::Campaign, fn ($query) => $this->campaigns->scope($query, $request->user(), $organization)->whereNull('archived_at'))
            ->orderBy('code')->orderBy('id')
            ->paginate($request->integer('per_page', 25));

        if ($type !== RegistryType::Campaign || $request->routeIs('*.key')) {
            return ApiResponse::page($request, $rows, fn ($row) => $row->toArray());
        }
        $revisions = $type->revisions()->whereIn('registry_id', $rows->pluck('id'));
        $latest = (clone $revisions)->distinct('registry_id')->orderBy('registry_id')->orderByDesc('version')->get()->keyBy('registry_id');
        $published = $revisions->where('review_state', 'published')->distinct('registry_id')->orderBy('registry_id')->orderByDesc('version')->get()->keyBy('registry_id');
        return ApiResponse::page($request, $rows, function ($row) use ($latest, $published) {
            $last = $latest->get($row->id);
            $active = $published->get($row->id);
            return [...$row->toArray(), 'configuration' => [
                'revision' => $last?->version ?? 0,
                'options' => json_decode($last?->options ?? '{}', flags: JSON_THROW_ON_ERROR),
                'published_options' => json_decode($active?->options ?? '{}', flags: JSON_THROW_ON_ERROR),
                'published_state' => $active?->desired_state,
                'review_state' => $last?->review_state,
            ]];
        });
    }

    public function store(RegistryRequest $request, int $organization): JsonResponse
    {
        $type = RegistryType::for($request);
        $result = $this->directory->change($request, $organization, 'manage', $type->value.'.created',
            function () use ($type, $request, $organization) {
                if ($type === RegistryType::Campaign && $request->filled('parent_id')) {
                    abort_unless($this->campaigns->allows($request->user(), $organization, $request->integer('parent_id')), 404);
                }
                $fields = $type === RegistryType::Campaign ? ['code','name','kind','provider_key','parent_id'] : ['code','name','kind','provider_key'];
                $row = $type->model()::create([...$request->safe()->only($fields), 'organization_id' => $organization])->refresh();
                if ($type === RegistryType::Campaign && !$row->parent_id) {
                    $this->campaigns->grant($request->user(), $organization, $row->id);
                }
                if ($type === RegistryType::Carrier && $request->has('profile')) {
                    $this->profiles->save($request->user(),$row,$request->validated('profile'),0);
                }
                if ($type === RegistryType::Campaign && $request->has('options')) {
                    $id = DB::table($type->versionsTable())->insertGetId([
                        'registry_id' => $row->id, 'version' => 1, 'base_version' => 0, 'desired_state' => $request->input('options.requested_status') === 'Active' ? 'active' : 'paused',
                        'rollback_plan' => 'Keep the campaign unpublished.', 'author_id' => $request->user()->id,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $this->storeOptions($id, $request->validated('options'));
                    $this->applyNow($row, $id, 1, $request->user()->id);
                    $this->statuses->sync($organization, $row->id, [], $request->validated('options'));
                }
                return $row->toArray();
            });

        return ApiResponse::success($request, $result, 201);
    }

    /** A copy of a campaign with its published settings, created paused. Assignments, leads and history are not copied. */
    public function clone(RegistryRequest $request, int $organization, int $record): JsonResponse
    {
        $result = $this->directory->change($request, $organization, 'manage', 'campaigns.cloned', function () use ($request, $organization, $record) {
            $source = $this->record(RegistryType::Campaign, $organization, $record);
            abort_if($source->archived_at, 409);
            abort_if(DB::table('campaigns')->where('organization_id', $organization)->where('code', $request->validated('code'))->exists(), 409, 'That code is already in use.');
            $version = DB::table('campaign_configuration_versions as v')->leftJoin('campaign_version_options as o', 'o.version_id', '=', 'v.id')
                ->where('v.registry_id', $source->id)->where('v.version', $source->current_version)->first(['o.options']);
            $options = json_decode($version->options ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $options['requested_status'] = 'Paused';
            $row = RegistryType::Campaign->model()::create([
                'organization_id' => $organization, 'code' => $request->validated('code'), 'name' => $request->validated('name'),
                'kind' => $source->kind, 'provider_key' => null, 'parent_id' => $source->parent_id,
            ])->refresh();
            $this->campaigns->grant($request->user(), $organization, $row->id);
            $id = DB::table('campaign_configuration_versions')->insertGetId([
                'registry_id' => $row->id, 'version' => 1, 'base_version' => 0, 'desired_state' => 'paused',
                'rollback_plan' => 'Cloned from campaign '.$source->code.'; keep it unpublished.', 'author_id' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->storeOptions($id, $options);
            $this->applyNow($row, $id, 1, $request->user()->id);

            return $row->toArray();
        });

        return ApiResponse::success($request, $result, 201);
    }

    public function update(RegistryRequest $request, int $organization, int $record): JsonResponse
    {
        $type = RegistryType::for($request);
        $result = $this->directory->change($request, $organization, 'manage', $type->value.'.updated', function () use ($request, $organization, $record, $type) {
            $row = $this->record($type, $organization, $record, true);
            abort_if($row->archived_at, 409);
            abort_if($request->validated() === [], 422);
            if ($type === RegistryType::Campaign && $request->has('options')) {
                $versions = DB::table($type->versionsTable())->where('registry_id', $record);
                $latest = (int) $versions->max('version');
                abort_unless($request->integer('expected_revision') === $latest, 409);
                $before = json_decode((string) DB::table('campaign_version_options')->join($type->versionsTable().' as v', 'v.id', '=', 'campaign_version_options.version_id')
                    ->where('v.registry_id', $record)->where('v.version', $latest)->value('campaign_version_options.options'), true) ?: [];
                $id = $versions->insertGetId([
                    'registry_id'=>$record, 'version'=>$latest + 1, 'base_version'=>$row->current_version,
                    'desired_state'=>$request->input('options.requested_status') === 'Active' ? 'active' : 'paused',
                    'rollback_plan'=>'Retain the previously published campaign settings.', 'author_id'=>$request->user()->id,
                    'created_at'=>now(), 'updated_at'=>now(),
                ]);
                $this->storeOptions($id, $request->validated('options'));
                $this->applyNow($row, $id, $latest + 1, $request->user()->id);
                $this->statuses->sync($organization, $record, $before, $request->validated('options'));
            }
            $row->update($request->safe()->only(['name','provider_key']));
            if ($type === RegistryType::Carrier && $request->has('profile')) {
                $this->profiles->save($request->user(),$row,$request->validated('profile'),$request->integer('expected_profile_version'));
            }
            return $row->toArray();
        });

        return ApiResponse::success($request, $result);
    }

    public function archive(RegistryRequest $request, int $organization, int $record): JsonResponse
    {
        $type = RegistryType::for($request);
        $result = $this->directory->change($request, $organization, 'manage', $type->value.'.archived', function () use ($organization, $record, $type) {
            $row = $this->record($type, $organization, $record, true);
            abort_if($row->archived_at, 409);
            $row->archived_at = now();
            $row->save();
            if ($type === RegistryType::Campaign && !$row->parent_id) {
                // Deleting a campaign removes its groups too; history stays retained.
                DB::table('campaigns')->where('organization_id', $organization)->where('parent_id', $row->id)
                    ->whereNull('archived_at')->update(['archived_at' => now()]);
            }
            return $row->toArray();
        });

        return ApiResponse::success($request, $result);
    }

    /**
     * Removes a SIP trunk for good: its settings, its reviews and the inventory row itself. A trunk that a number, a routing
     * policy or a billing record still uses is kept (409), so nothing is left pointing at a missing trunk.
     */
    public function destroy(RegistryRequest $request, int $organization, int $record): JsonResponse
    {
        $type = RegistryType::for($request);
        abort_unless($type === RegistryType::Carrier, 404);
        $result = $this->directory->change($request, $organization, 'manage', 'carriers.deleted', function () use ($organization, $record) {
            $row = $this->record(RegistryType::Carrier, $organization, $record, true);
            abort_unless($row->kind === 'carrier', 422, 'Only a SIP trunk can be deleted for good.');
            $numbers = DB::table('campaign_dids')->where('organization_id', $organization)->whereRaw('carrier_codes @> ?::jsonb', [json_encode([$row->code])])->count();
            if ($numbers > 0) {
                throw \Illuminate\Validation\ValidationException::withMessages(['trunk' => ['This trunk is still allowed on '.$numbers.' number(s). Remove it from those numbers first.']]);
            }
            $used = DB::table('routing_policy_versions')->where('carrier_asset_id', $row->id)->exists()
                || DB::table('billing_rates')->where('carrier_id', $row->id)->exists()
                || DB::table('billing_reconciliations')->where('carrier_id', $row->id)->exists();
            if ($used) {
                throw \Illuminate\Validation\ValidationException::withMessages(['trunk' => ['This trunk is used by routing or billing records, so it cannot be deleted.']]);
            }
            DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'sip-profiles')->where('fields->asset_code', $row->code)->delete();
            DB::table('carrier_configuration_versions')->where('registry_id', $row->id)->delete();
            $id = $row->id;
            $row->delete();

            return ['id' => $id, 'deleted' => true];
        });

        return ApiResponse::success($request, $result);
    }

    public function versions(RegistryRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $type = RegistryType::for($request);
        $this->record($type, $organization, $record);
        $rows = $type->revisions()->where('registry_id', $record)->orderByDesc('version')
            ->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $rows, $this->revisionView(...));
    }

    public function draft(RegistryRequest $request, int $organization, int $record): JsonResponse
    {
        $type = RegistryType::for($request);
        $result = $this->directory->change($request, $organization, 'manage', $type->value.'.version.drafted', function () use ($request, $organization, $record, $type) {
            $row = $this->record($type, $organization, $record, true);
            abort_if($row->archived_at, 409);
            $versions = DB::table($type->versionsTable())->where('registry_id', $record);
            $next = ((int) $versions->max('version')) + 1;
            $id = $versions->insertGetId([...$request->safe()->except('options'), 'registry_id' => $record, 'version' => $next,
                'base_version' => $row->current_version, 'author_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            if ($type === RegistryType::Campaign) {
                $published = $type->revisions()->where('registry_id', $record)->where('version', $row->current_version)->first();
                $options = $request->has('options') ? $request->validated('options') : (array) ($published ? $this->revisionView($published)['options'] : []);
                $this->storeOptions($id, $options);
            }
            return $this->revisionView($type->revisions()->where('id', $id)->firstOrFail());
        });

        return ApiResponse::success($request, $result, 201);
    }

    public function review(RegistryRequest $request, int $organization, int $record, int $version): JsonResponse
    {
        $type = RegistryType::for($request);
        $approve = $request->routeIs('*.approve');
        $result = $this->directory->change($request, $organization, 'own', $type->value.($approve ? '.version.approved' : '.version.published'), function () use ($request, $organization, $record, $version, $type, $approve) {
            $row = $this->record($type, $organization, $record, true);
            abort_if($row->archived_at, 409);
            $query = DB::table($type->versionsTable())->where('registry_id', $record)->where('version', $version);
            $revision = (clone $query)->firstOrFail();
            abort_unless($revision->base_version === $row->current_version, 409);
            if ($approve) {
                abort_unless($revision->review_state === 'draft', 409);
                abort_if($revision->author_id === $request->user()->id, 403);
                $query->update(['review_state' => 'approved', 'reviewer_id' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now()]);
            } else {
                abort_unless($revision->review_state === 'approved', 409);
                $query->update(['review_state' => 'published', 'published_at' => now(), 'updated_at' => now()]);
                $row->current_version = $version;
                $row->save();
            }
            return $this->revisionView($type->revisions()->where('id', $revision->id)->firstOrFail());
        });

        return ApiResponse::success($request, $result);
    }

    public function comparison(RegistryRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $type = RegistryType::for($request);
        $row = $this->record($type, $organization, $record);
        $desired = DB::table($type->versionsTable())->where('registry_id', $record)->where('version', $row->current_version)->value('desired_state');
        $observation = null;
        $operations = null;
        try {
            if ($type === RegistryType::Carrier) {
                $observation = $this->provider->infrastructureHealth($organization)[$row->provider_key] ?? null;
            } else {
                $items = $this->provider->snapshot($organization)['campaigns'];
                $observation = collect($items)->firstWhere('provider_id', 'mock:'.$organization.':'.$row->provider_key);
                if ($observation && $request->user()->hasPermission('monitoring.read', $organization)) {
                    $operations = $this->provider->campaignOperations($organization, $observation['provider_id']);
                    if ($operations && !$request->user()->hasPermission('leads.read', $organization)) $operations['hopper'] = null;
                }
            }
        } catch (ProviderUnavailable) {
            // Unknown covers disconnected or unobserved records. Offline requires explicit evidence.
        }
        $observed = $observation['state'] ?? 'unknown';

        return ApiResponse::success($request, ['source' => 'synthetic', 'native_status' => 'unverified',
            'observed_state' => $observed, 'observed_at' => $observation['observed_at'] ?? null,
            'desired_state' => $desired, 'comparison' => $desired === null || $observed === 'unknown' ? 'unknown' : ($observed === $desired ? 'match' : 'different'),
            'capability_gaps' => ['native_read_unverified', 'native_write_unavailable'],
            ...($type === RegistryType::Campaign ? ['operations'=>$operations] : [])]);
    }

    private function revisionView(object $row): array
    {
        $data = (array) $row;
        if (array_key_exists('options', $data)) {
            $data['options'] = json_decode($data['options'] ?? '{}', flags: JSON_THROW_ON_ERROR);
        }
        return $data;
    }

    /** Saving a campaign applies it straight away: the saved version becomes the published one. */
    private function applyNow(RegistryRecord $row, int $revision, int $version, int $author): void
    {
        DB::table('campaign_configuration_versions')->where('id', $revision)->update([
            'review_state' => 'published', 'reviewer_id' => $author, 'approved_at' => now(), 'published_at' => now(), 'updated_at' => now(),
        ]);
        $row->current_version = $version;
        $row->save();
    }

    private function storeOptions(int $revision, array $options): void
    {
        DB::table('campaign_version_options')->insert(['version_id' => $revision, 'options' => json_encode((object) $options, JSON_THROW_ON_ERROR)]);
    }

    private function record(RegistryType $type, int $organization, int $record, bool $lock = false): RegistryRecord
    {
        $query = $type->model()::where('organization_id', $organization)->whereKey($record);
        if (request()->routeIs('carriers.*.key')) {
            $query->where('kind', 'endpoint');
        }
        $row = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        // Another campaign's records stay invisible: the same response as a campaign that does not exist.
        abort_if($type === RegistryType::Campaign && !$this->campaigns->allows(request()->user(), $organization, $row->id), 404);
        return $row;
    }
}
