<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's Call Menus screens: list, add, modify (settings and key options) and delete. */
final class CallMenuController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function catalog(CallMenuRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, CallMenu::catalog());
    }

    public function index(CallMenuRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization)->orderBy('m.code')->paginate($request->integer('per_page', 25), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function show(CallMenuRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code), true));
    }

    public function store(CallMenuRequest $request, int $organization): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'call_menu.created', function () use ($request, $organization): array {
            $input = $request->validated();
            if (DB::table('call_menus')->where('organization_id', $organization)->where('code', $input['code'])->exists()) {
                throw ValidationException::withMessages(['code' => ['A call menu with this ID already exists.']]);
            }
            $this->checkGroup($organization, $input['user_group_id'] ?? null);
            CallMenu::checkOptions($organization, $input['code'], $input['options'] ?? []);

            return ['id' => DB::table('call_menus')->insertGetId($this->values($input) + ['code' => $input['code'], 'organization_id' => $organization, 'revision' => 1, 'created_at' => now()])];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $request->validated('code')), true), 201);
    }

    public function update(CallMenuRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'call_menu.updated', function () use ($request, $organization, $code): array {
            $menu = $this->find($request, $organization, $code);
            abort_unless((int) $menu->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->checkGroup($organization, $input['user_group_id'] ?? null);
            CallMenu::checkOptions($organization, $code, $input['options'] ?? []);
            DB::table('call_menus')->where('id', $menu->id)->update($this->values($input) + ['revision' => $menu->revision + 1]);

            return ['id' => $menu->id];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code), true));
    }

    public function destroy(CallMenuRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'call_menu.deleted', function () use ($request, $organization, $code): array {
            $menu = $this->find($request, $organization, $code);
            $user = CallMenu::usedBy($organization, $code);
            if ($user !== null) {
                throw ValidationException::withMessages(['code' => ['Still used by '.$user.'. Change that first.']]);
            }
            DB::table('call_menus')->where('id', $menu->id)->delete();

            return ['id' => $menu->id];
        });

        return ApiResponse::success($request, ['code' => $code]);
    }

    /** @return array<string, mixed> */
    private function values(array $input): array
    {
        return ['name' => $input['name'], 'user_group_id' => $input['user_group_id'] ?? null, 'settings' => json_encode($input['settings'] ?? new \stdClass()),
            'options' => json_encode(array_values($input['options'] ?? [])), 'updated_at' => now()];
    }

    private function checkGroup(int $organization, ?int $group): void
    {
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
        }
    }

    /** Menus of another Admin User Group are not visible to an Admin of this group (a Super Admin sees all). */
    private function visible(CallMenuRequest $request, int $organization): Builder
    {
        $actor = $request->user();
        $query = DB::table('call_menus as m')->leftJoin('organization_teams as t', 't.id', '=', 'm.user_group_id')->where('m.organization_id', $organization);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('m.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('m.user_group_id', $team)));
        }

        return $query;
    }

    private function find(CallMenuRequest $request, int $organization, string $code): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,50}$/D', $code) === 1, 404);

        return $this->visible($request, $organization)->where('m.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['m.id', 'm.code', 'm.name', 'm.user_group_id', 't.name as user_group', 'm.settings', 'm.options', 'm.revision', 'm.updated_at'];
    }

    private function row(object $m, bool $detail = false): array
    {
        $settings = CallMenu::resolve(json_decode((string) $m->settings, true) ?: []);
        $options = json_decode((string) $m->options, true) ?: [];
        $row = ['code' => $m->code, 'name' => $m->name, 'user_group_id' => $m->user_group_id === null ? null : (int) $m->user_group_id, 'user_group' => $m->user_group,
            'prompt' => $settings['menu_prompt'], 'timeout' => (int) $settings['menu_timeout'], 'option_count' => count($options),
            'options_summary' => implode(', ', array_map(fn (array $o): string => $o['value'].'='.$o['route'], $options)),
            'revision' => (int) $m->revision, 'updated_at' => \Carbon\CarbonImmutable::parse($m->updated_at)->toIso8601String()];

        return $detail ? $row + ['settings' => $settings, 'options' => array_map(fn (array $o): array => ['value' => $o['value'], 'description' => $o['description'] ?? '', 'route' => $o['route'],
            'route_value' => $o['route_value'] ?? '', 'context' => $o['context'] ?? ''], $options)] : $row;
    }
}
