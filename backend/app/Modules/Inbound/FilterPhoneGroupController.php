<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's Filter Phone Groups screens: the groups and the Add-Delete FPG Number screen for their caller numbers. */
final class FilterPhoneGroupController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(FilterPhoneGroupRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization)->orderBy('g.code')->paginate($request->integer('per_page', 25), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function show(FilterPhoneGroupRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code)));
    }

    public function store(FilterPhoneGroupRequest $request, int $organization): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'filter_phone_group.created', function () use ($request, $organization): array {
            $input = $request->validated();
            if (DB::table('filter_phone_groups')->where('organization_id', $organization)->where('code', $input['code'])->exists()) {
                throw ValidationException::withMessages(['code' => ['A filter phone group with this ID already exists.']]);
            }
            $this->checkGroup($organization, $input['user_group_id'] ?? null);

            return ['id' => DB::table('filter_phone_groups')->insertGetId($this->values($input) + ['code' => $input['code'], 'organization_id' => $organization, 'revision' => 1, 'created_at' => now()])];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $request->validated('code'))), 201);
    }

    public function update(FilterPhoneGroupRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'filter_phone_group.updated', function () use ($request, $organization, $code): array {
            $group = $this->find($request, $organization, $code);
            abort_unless((int) $group->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->checkGroup($organization, $input['user_group_id'] ?? null);
            DB::table('filter_phone_groups')->where('id', $group->id)->update($this->values($input) + ['revision' => $group->revision + 1]);

            return ['id' => $group->id];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code)));
    }

    public function destroy(FilterPhoneGroupRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'filter_phone_group.deleted', function () use ($request, $organization, $code): array {
            $group = $this->find($request, $organization, $code);
            foreach (DB::table('configuration_records')->where('organization_id', $organization)->where('kind', DidVicidial::KIND)->pluck('fields') as $fields) {
                $f = json_decode((string) $fields, true) ?: [];
                if (in_array($code, [$f['filter_phone_group_id'] ?? null, $f['pre_filter_phone_group_id'] ?? null], true)) {
                    throw ValidationException::withMessages(['code' => ['A DID still uses this group. Change that DID first.']]);
                }
            }
            DB::table('filter_phone_groups')->where('id', $group->id)->delete();

            return ['id' => $group->id];
        });

        return ApiResponse::success($request, ['code' => $code]);
    }

    public function numbers(FilterPhoneGroupRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $group = $this->find($request, $organization, $code);
        $page = DB::table('filter_phone_numbers')->where('filter_phone_group_id', $group->id)
            ->when($request->filled('search'), fn ($q) => $q->where('number', 'like', $request->query('search').'%'))
            ->orderBy('number')->paginate($request->integer('per_page', 100), ['number']);

        return ApiResponse::page($request, $page, fn ($row): array => ['number' => $row->number]);
    }

    /** "Add-Delete FPG Number": numbers are kept as digits (3 to 20), duplicates are skipped and the rest are counted. */
    public function addNumbers(FilterPhoneGroupRequest $request, int $organization, string $code): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'manage', 'filter_phone_group.numbers_added', function () use ($request, $organization, $code): array {
            $group = $this->find($request, $organization, $code);
            [$valid, $invalid, $entries] = $this->digits($request->validated('numbers'));
            $have = DB::table('filter_phone_numbers')->where('filter_phone_group_id', $group->id)->whereIn('number', $valid)->pluck('number')->all();
            $new = array_values(array_diff($valid, $have));
            foreach (array_chunk($new, 500) as $chunk) {
                DB::table('filter_phone_numbers')->insert(array_map(fn (string $n): array => ['filter_phone_group_id' => $group->id, 'number' => $n, 'created_at' => now()], $chunk));
            }

            return ['added' => count($new), 'duplicates' => $entries - count($new), 'invalid' => $invalid];
        });

        return ApiResponse::success($request, $result);
    }

    public function deleteNumbers(FilterPhoneGroupRequest $request, int $organization, string $code): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'manage', 'filter_phone_group.numbers_deleted', function () use ($request, $organization, $code): array {
            $group = $this->find($request, $organization, $code);
            [$valid, $invalid] = $this->digits($request->validated('numbers'));
            $removed = DB::table('filter_phone_numbers')->where('filter_phone_group_id', $group->id)->whereIn('number', $valid)->delete();

            return ['deleted' => $removed, 'not_found' => count($valid) - $removed, 'invalid' => $invalid];
        });

        return ApiResponse::success($request, $result);
    }

    /** @param list<string> $numbers @return array{0: list<string>, 1: int, 2: int} the distinct valid numbers, how many entries were not numbers and how many were numbers */
    private function digits(array $numbers): array
    {
        $valid = [];
        $invalid = 0;
        $entries = 0;
        foreach ($numbers as $entry) {
            $digits = (string) preg_replace('/\D/', '', $entry);
            if (strlen($digits) < 3 || strlen($digits) > 20) {
                $invalid++;
            } else {
                $entries++;
                $valid[$digits] = true;
            }
        }

        return [array_map('strval', array_keys($valid)), $invalid, $entries];
    }

    /** @return array<string, mixed> */
    private function values(array $input): array
    {
        return ['name' => $input['name'], 'description' => $input['description'] ?? null, 'user_group_id' => $input['user_group_id'] ?? null, 'updated_at' => now()];
    }

    private function checkGroup(int $organization, ?int $group): void
    {
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
        }
    }

    /** Groups of another Admin User Group are not visible to an Admin of this group (a Super Admin sees all). */
    private function visible(FilterPhoneGroupRequest $request, int $organization): Builder
    {
        $actor = $request->user();
        $query = DB::table('filter_phone_groups as g')->leftJoin('organization_teams as t', 't.id', '=', 'g.user_group_id')->where('g.organization_id', $organization);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('g.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('g.user_group_id', $team)));
        }

        return $query;
    }

    private function find(FilterPhoneGroupRequest $request, int $organization, string $code): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_]{1,20}$/D', $code) === 1, 404);

        return $this->visible($request, $organization)->where('g.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<mixed> */
    private function columns(): array
    {
        return ['g.id', 'g.code', 'g.name', 'g.description', 'g.user_group_id', 't.name as user_group', 'g.revision', 'g.updated_at',
            DB::raw('(select count(*) from filter_phone_numbers n where n.filter_phone_group_id = g.id) as phones_count')];
    }

    private function row(object $g): array
    {
        return ['code' => $g->code, 'name' => $g->name, 'description' => $g->description, 'user_group_id' => $g->user_group_id === null ? null : (int) $g->user_group_id,
            'user_group' => $g->user_group, 'phones_count' => (int) $g->phones_count, 'revision' => (int) $g->revision,
            'updated_at' => \Carbon\CarbonImmutable::parse($g->updated_at)->toIso8601String()];
    }
}
