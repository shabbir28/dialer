<?php

declare(strict_types=1);

namespace App\Modules\Scripts;

use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Leads\ListVicidial;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Organizations\GroupVicidial;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's Scripts screens and the script an agent reads during a call. */
final class ScriptController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly ScriptRenderer $renderer) {}

    public function index(ScriptRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization)->orderBy('s.code')->paginate($request->integer('per_page', 25), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function variables(ScriptRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['variables' => ScriptRenderer::VARIABLES]);
    }

    public function show(ScriptRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code), true));
    }

    public function store(ScriptRequest $request, int $organization): JsonResponse
    {
        $id = $this->access->change($request, $organization, 'manage', 'script.created', function () use ($request, $organization): array {
            $input = $request->validated();
            if (DB::table('scripts')->where('organization_id', $organization)->where('code', $input['code'])->exists()) {
                throw ValidationException::withMessages(['code' => ['A script with this ID already exists.']]);
            }
            $this->checkGroup($request, $organization, $input['user_group_id'] ?? null);

            return ['id' => DB::table('scripts')->insertGetId($this->values($organization, $input) + ['code' => $input['code'], 'organization_id' => $organization,
                'revision' => 1, 'created_at' => now()])];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $request->validated('code')), true), 201);
    }

    public function update(ScriptRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'script.updated', function () use ($request, $organization, $code): array {
            $script = $this->find($request, $organization, $code);
            abort_unless((int) $script->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->checkGroup($request, $organization, $input['user_group_id'] ?? null);
            DB::table('scripts')->where('id', $script->id)->update($this->values($organization, $input) + ['revision' => $script->revision + 1]);

            return ['id' => $script->id];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code), true));
    }

    public function destroy(ScriptRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'script.deleted', function () use ($request, $organization, $code): array {
            $script = $this->find($request, $organization, $code);
            DB::table('scripts')->where('id', $script->id)->delete();

            return ['id' => $script->id];
        });

        return ApiResponse::success($request, ['code' => $code]);
    }

    /** "Preview Script": the typed text with the values of a lead (or empty ones). */
    public function preview(ScriptRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $values = $this->renderer->values($organization, $request->user(), $request->validated('lead_id'));

        return ApiResponse::success($request, ['html' => $this->renderer->render($request->validated('text'), $values)]);
    }

    /**
     * The script the agent reads on this call: the lead's list override first, then the user group's override, then the campaign's.
     * Null when none applies or the chosen script is inactive.
     */
    public function agent(ScriptRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $user = $request->user();
        $leadId = $request->has('lead_id') ? $request->integer('lead_id') : null;
        if ($leadId === null && $request->filled('number')) {
            // The softphone knows the number it dialed: the lead is the one holding that number (the newest when several do).
            $digits = substr((string) preg_replace('/\D/', '', (string) $request->query('number')), -10);
            $leadId = $digits === '' ? null : DB::table('lead_records')->where('organization_id', $organization)->whereNull('deleted_at')
                ->whereRaw("right(regexp_replace(attributes->>'phone_number', '[^0-9]', '', 'g'), 10) = ?", [$digits])->orderByDesc('id')->value('id');
        }
        $listId = $leadId === null ? null : DB::table('lead_records')->where('organization_id', $organization)->where('id', $leadId)->value('list_id');
        $engine = app(CampaignSettings::class)->engine($user, $organization);
        $candidates = [];
        if ($listId !== null) {
            $candidates['list'] = ListVicidial::view($organization, (int) $listId)['settings']['agent_script_override'];
        }
        $candidates['group'] = GroupVicidial::forMember($organization, $user->id)['settings']['script_id'] ?? '';
        $candidates['campaign'] = $engine['settings']['script_id'] ?? '';
        $found = null;
        foreach ($candidates as $source => $code) {
            $code = trim((string) $code);
            if ($code === '' || in_array(strtoupper($code), ['NONE', '-', '---NONE---'], true)) {
                continue;
            }
            $found = DB::table('scripts')->where('organization_id', $organization)->where('code', $code)->where('active', true)->first();
            if ($found !== null) {
                $found->source = $source;
                break;
            }
        }
        if ($found === null) {
            return ApiResponse::success($request, ['script' => null]);
        }
        $campaign = $engine === null ? null : (string) DB::table('campaigns')->where('id', $engine['campaign_id'])->value('name');

        return ApiResponse::success($request, ['script' => ['code' => $found->code, 'name' => $found->name, 'color' => $found->color, 'source' => $found->source,
            'html' => $this->renderer->render($found->text, $this->renderer->values($organization, $user, $leadId, $campaign))]]);
    }

    /** @return array<string, mixed> */
    private function values(int $organization, array $input): array
    {
        return ['name' => $input['name'], 'comments' => $input['comments'] ?? null, 'active' => $input['active'] === 'Y', 'user_group_id' => $input['user_group_id'] ?? null,
            'color' => $input['color'] ?? 'white', 'text' => $input['text'], 'updated_at' => now()];
    }

    private function checkGroup(ScriptRequest $request, int $organization, ?int $group): void
    {
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
        }
    }

    /** Scripts whose Admin User Group is another group are not visible to an Admin of this group (a Super Admin sees all). */
    private function visible(ScriptRequest $request, int $organization): Builder
    {
        $actor = $request->user();
        $query = DB::table('scripts as s')->leftJoin('organization_teams as t', 't.id', '=', 's.user_group_id')->where('s.organization_id', $organization);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('s.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('s.user_group_id', $team)));
        }

        return $query;
    }

    private function find(ScriptRequest $request, int $organization, string $code): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_]{1,20}$/D', $code) === 1, 404);

        return $this->visible($request, $organization)->where('s.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['s.id', 's.code', 's.name', 's.comments', 's.active', 's.user_group_id', 't.name as user_group', 's.color', 's.text', 's.revision', 's.updated_at'];
    }

    private function row(object $s, bool $withText = false): array
    {
        return ['code' => $s->code, 'name' => $s->name, 'comments' => $s->comments, 'active' => $s->active ? 'Y' : 'N', 'user_group_id' => $s->user_group_id === null ? null : (int) $s->user_group_id,
            'user_group' => $s->user_group, 'color' => $s->color, 'revision' => (int) $s->revision, 'updated_at' => \Carbon\CarbonImmutable::parse($s->updated_at)->toIso8601String()]
            + ($withText ? ['text' => $s->text] : []);
    }
}
