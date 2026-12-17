<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Agents\SoftphoneDids;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's DIDs screens over the inbound numbers: the DID list and the Modify DID settings. */
final class DidVicidialController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function catalog(DidVicidialRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['sections' => DidVicidial::sections()]);
    }

    public function index(DidVicidialRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization)->orderBy('d.name')->orderBy('d.id')->paginate($request->integer('per_page', 25), ['d.id', 'd.name', 'd.code', 'd.status']);
        $records = ConfigurationRecord::where('organization_id', $organization)->where('kind', DidVicidial::KIND)
            ->whereIn('name', $page->getCollection()->pluck('id')->map(strval(...))->all())->get()->keyBy('name');
        $teams = DB::table('organization_teams')->where('organization_id', $organization)->pluck('name', 'id');
        // The name given to a number when it was added to a campaign is its description until one is typed here.
        $named = [];
        foreach (DB::table('campaign_dids')->where('organization_id', $organization)->whereNotNull('name')->get(['did', 'name']) as $number) {
            $named[SoftphoneDids::national((string) $number->did)] = (string) $number->name;
        }

        return ApiResponse::page($request, $page, function ($row) use ($records, $teams, $named): array {
            $f = $records->get((string) $row->id)?->fields ?? [];
            $group = isset($f['user_group_id']) ? (int) $f['user_group_id'] : null;

            return $this->summary($row) + ['description' => (string) (($f['did_description'] ?? '') !== '' ? $f['did_description'] : ($named[SoftphoneDids::national(substr((string) $row->code, 4))] ?? $row->name)), 'carrier' => (string) ($f['did_carrier_description'] ?? ''),
                'active' => (string) ($f['did_active'] ?? 'Y'), 'user_group' => $group === null ? null : ($teams[$group] ?? null), 'route' => (string) ($f['did_route'] ?? 'AGENT'),
                'record_call' => (string) ($f['record_call'] ?? 'N')];
        });
    }

    public function show(DidVicidialRequest $request, int $organization, int $destination): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $row = $this->find($request, $organization, $destination);

        return ApiResponse::success($request, $this->summary($row) + DidVicidial::view($organization, $destination));
    }

    public function update(DidVicidialRequest $request, int $organization, int $destination): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'did.vicidial.updated', function () use ($request, $organization, $destination): array {
            $this->find($request, $organization, $destination);
            $record = DidVicidial::record($organization, $destination);
            abort_unless(($record?->version ?? 0) === $request->integer('expected_version'), 409);
            $group = $request->validated('user_group_id');
            if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
                throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
            }
            $fields = $record?->fields ?? [];
            foreach ($request->validated('settings') ?? [] as $key => $value) {
                $fields[$key] = (string) $value;
            }
            DidVicidial::check($organization, $this->merged($organization, $destination, $fields));
            if ($request->has('user_group_id')) {
                $fields['user_group_id'] = $group;
            }
            $record ??= new ConfigurationRecord();
            $record->organization_id = $organization;
            $record->kind = DidVicidial::KIND;
            $record->name = (string) $destination;
            $record->fields = $fields;
            $record->version = ($record->version ?? 0) + 1;
            $record->save();

            return ['id' => $destination];
        });

        return ApiResponse::success($request, $this->summary($this->find($request, $organization, $destination)) + DidVicidial::view($organization, $destination));
    }

    /** @param array<string, mixed> $stored @return array<string, string> the settings as they will read after saving */
    private function merged(int $organization, int $destination, array $stored): array
    {
        $settings = [];
        foreach (DidVicidial::catalog() as $key => $field) {
            $settings[$key] = (string) ($stored[$key] ?? $field['default']);
        }

        return $settings;
    }

    private function summary(object $row): array
    {
        return ['id' => (int) $row->id, 'name' => $row->name, 'number' => preg_match('/^did_([1-9][0-9]{6,14})$/D', $row->code, $m) === 1 ? '+'.$m[1] : $row->code, 'status' => $row->status];
    }

    /** Numbers of another Admin User Group are not visible to an Admin of this group (a Super Admin sees all). */
    private function visible(DidVicidialRequest $request, int $organization): Builder
    {
        $query = DB::table('inbound_destinations as d')->where('d.organization_id', $organization)->where('d.kind', 'did');
        $actor = $request->user();
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(function ($q) use ($organization, $team): void {
                $q->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('configuration_records as c')->where('c.organization_id', $organization)->where('c.kind', DidVicidial::KIND)
                    ->whereRaw('c.name = d.id::text')->whereNotNull(DB::raw("c.fields->>'user_group_id'")))
                    ->when($team !== null, fn ($w) => $w->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('configuration_records as c')->where('c.organization_id', $organization)
                        ->where('c.kind', DidVicidial::KIND)->whereRaw('c.name = d.id::text')->whereRaw("c.fields->>'user_group_id' = ?", [(string) $team])));
            });
        }

        return $query;
    }

    private function find(DidVicidialRequest $request, int $organization, int $destination): object
    {
        return $this->visible($request, $organization)->where('d.id', $destination)->firstOrFail(['d.id', 'd.name', 'd.code', 'd.status']);
    }
}
