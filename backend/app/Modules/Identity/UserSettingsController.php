<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The VICIdial user screen for one account: its user level (which sets the role, as in VICIdial), the agent options
 * listed in resources/user-vicidial.json, the campaign ranks and the custom fields.
 */
final class UserSettingsController
{
    public function __construct(private readonly UserAdmin $admin) {}

    public function show(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);
        $target = $this->visible($request, $user);

        return ApiResponse::success($request, $this->view($target));
    }

    public function update(Request $request, int $user): JsonResponse
    {
        $catalog = self::catalog();
        $rules = ['user_level' => ['sometimes', 'integer:strict', 'between:1,8'], 'vicidial' => ['sometimes', 'array:'.implode(',', array_keys($catalog))],
            'campaign_ranks' => ['sometimes', 'array'], 'campaign_ranks.*' => ['integer:strict', 'between:-9,9'],
            'campaign_grades' => ['sometimes', 'array'], 'campaign_grades.*' => ['integer:strict', 'between:1,10']];
        foreach ($catalog as $key => $field) {
            $rules['vicidial.'.$key] = $field['type'] === 'choice' ? ['sometimes', 'string', Rule::in($field['options'])] : ['sometimes', 'nullable', 'string', 'max:'.$field['max']];
        }
        $input = IdentityInput::read($request, $rules);
        $target = $this->visible($request, $user);
        Gate::authorize('update', $target);
        foreach (array_merge(array_keys($input['campaign_ranks'] ?? []), array_keys($input['campaign_grades'] ?? [])) as $campaign) {
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', (string) $campaign) === 1, 422, 'Campaign ranks and grades are keyed by campaign id.');
        }
        // Admin Interface Options change what an Admin may do: only full user management, and never on your own account.
        $current = $this->view($target)['vicidial'];
        $changedAdmin = array_filter(array_keys($input['vicidial'] ?? []), fn (string $key): bool => self::isAdminOption($key)
            && (string) $input['vicidial'][$key] !== (string) ($current[$key] ?? ''));
        if ($changedAdmin !== []) {
            abort_unless($request->user()->hasPermission('identity.users.manage') && ! $request->user()->is($target), 403, 'Only a Super Admin can change another account\'s admin options.');
        }
        $level = $input['user_level'] ?? null;
        if ($level !== null) {
            $wanted = User::roleForLevel($level);
            if ($wanted === null) {
                throw ValidationException::withMessages(['user_level' => ['The '.UserLevels::NAMES[$level].' role does not exist yet. Create it under Roles first.']]);
            }
            if ($wanted !== $this->roleCode($target)) {
                // The level decides what the account may do: it changes the role (full user management only).
                $target = $this->admin->change($request, $user, 'update', ['role' => $wanted]);
            }
        }
        $stored = $target->vicidial ?? [];
        $settings = array_merge($stored['settings'] ?? [], $input['vicidial'] ?? []);
        unset($settings['user_level']);
        $next = ['user_level' => $level ?? ($stored['user_level'] ?? $target->userLevel()), 'settings' => $settings,
            'campaign_ranks' => array_key_exists('campaign_ranks', $input) ? $input['campaign_ranks'] : ($stored['campaign_ranks'] ?? []),
            'campaign_grades' => array_key_exists('campaign_grades', $input) ? $input['campaign_grades'] : ($stored['campaign_grades'] ?? [])];
        DB::table('users')->where('id', $target->id)->update(['vicidial' => json_encode($next, JSON_THROW_ON_ERROR), 'user_level' => (int) $next['user_level'], 'updated_at' => now()]);
        AuditTrail::record($request, 'identity.user.settings.updated', 'platform', $target->id);

        return ApiResponse::success($request, $this->view($target->refresh()));
    }

    public static function isAdminOption(string $key): bool
    {
        static $keys = null;
        $keys ??= collect(json_decode((string) file_get_contents(resource_path('user-vicidial.json')), true)['sections'])
            ->filter(fn (array $s): bool => isset($s['min_level']))->flatMap(fn (array $s) => array_column($s['fields'], 'key'))->all();

        return in_array($key, $keys, true);
    }

    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        $fields = [];
        foreach (json_decode((string) file_get_contents(resource_path('user-vicidial.json')), true)['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $fields[$field['key']] = $field;
            }
        }

        return $fields;
    }

    private function visible(Request $request, int $user): User
    {
        Gate::authorize('viewAny', User::class);

        return User::query()->visibleInIdentityDirectory($request->user())->whereKey($user)->firstOrFail();
    }

    private function roleCode(User $user): string
    {
        return $user->isCustomRole() ? 'custom:'.$user->platform_role_id : (array_search($user->platform_role, User::ROLES, true) ?: 'agent');
    }

    private function view(User $user): array
    {
        $stored = $user->vicidial ?? [];
        $values = [];
        foreach (self::catalog() as $key => $field) {
            $values[$key] = (string) ($stored['settings'][$key] ?? $field['default']);
        }
        $values['user_level'] = (string) $user->userLevel();

        return ['id' => $user->id, 'user_level' => $user->userLevel(), 'vicidial' => $values, 'campaign_ranks' => (object) ($stored['campaign_ranks'] ?? []),
            'campaign_grades' => (object) ($stored['campaign_grades'] ?? [])];
    }
}
