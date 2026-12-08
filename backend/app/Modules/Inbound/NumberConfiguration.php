<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Identity\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NumberConfiguration
{
    private const READ_ABILITIES = [
        'extension' => 'carriers.read',
        'ivr' => 'inbound.read',
        'queue' => 'inbound.read',
        'voicemail' => 'carriers.read',
        'conference' => 'inbound.read',
        'time-condition' => 'routing.read',
        'webhook' => 'inbound.read',
    ];

    /** Programmable voice: a document fetched from the owner's own endpoint decides what happens to the call. */
    private const VOICE_KEYS = ['voice_url', 'voice_method', 'voice_fallback_url', 'voice_secret', 'voice_secret_set', 'voice_timeout_ms'];

    public function options(User $actor, int $organization): array
    {
        $options = [];
        foreach (self::READ_ABILITIES as $type => $permission) {
            if ($type === 'webhook') {
                continue; // Not a list of records: the destination is an address typed into the number.
            }
            $options[$type] = $actor->hasPermission($permission, $organization) && $actor->tokenCan($permission)
                ? $this->targets($organization, $type)->orderBy('name')->orderBy('id')->get()->all()
                : [];
        }
        return $options;
    }

    public static function screeningRules(): array
    {
        return [
            'settings.screening_rules.*' => ['required', 'array:field,decision,enabled,value'],
            'settings.screening_rules.*.field' => ['required', 'in:anonymous,dnc,area-code,state,caller-prefix'],
            'settings.screening_rules.*.decision' => ['required', 'in:Block,Allow'],
            'settings.screening_rules.*.enabled' => ['required', 'boolean:strict'],
            'settings.screening_rules.*.value' => ['sometimes', 'required', 'string', 'max:120'],
        ];
    }

    public static function captureRules(): array
    {
        return [
            'settings.capture_headers.*' => ['required', 'array:header,kind,field'],
            'settings.capture_headers.*.header' => ['required', 'string', 'regex:/^[Xx]-[A-Za-z0-9][A-Za-z0-9-]{0,61}$/D'],
            'settings.capture_headers.*.kind' => ['required', 'in:custom,lead'],
            'settings.capture_headers.*.field' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D'],
        ];
    }

    public function validate(User $actor, int $organization, array $next, array $previous): void
    {
        $type = $next['route_type'] ?? null;
        $target = $next['route_id'] ?? null;
        $webhook = $type === 'webhook';
        if ($webhook ? $target !== null : ($type === null) !== ($target === null) || ($type !== null && isset($next['queue_id']))) {
            throw ValidationException::withMessages(['settings.route_id' => [$webhook
                ? 'A webhook route has no destination record.' : 'Choose one route type and its destination.']]);
        }
        $this->validateVoice($actor, $organization, $next, $previous, $webhook);
        if ($type !== null && !$webhook) {
            $changed = $type !== ($previous['route_type'] ?? null) || $target !== ($previous['route_id'] ?? null);
            $permission = self::READ_ABILITIES[$type];
            abort_if($changed && (!$actor->hasPermission($permission, $organization) || !$actor->tokenCan($permission)), 403);
            if ($changed || (($previous['active'] ?? true) === false && ($next['active'] ?? true))) {
                $id = in_array($type, ['extension', 'voicemail'], true) ? 'profile.id' : 'id';
                if (!$this->targets($organization, $type)->where($id, $target)->exists()) {
                    throw ValidationException::withMessages(['settings.route_id' => ['Choose an eligible destination in this organization.']]);
                }
            }
        }
        foreach ($next['screening_rules'] ?? [] as $index => $rule) {
            $value = $rule['value'] ?? '';
            $valid = match ($rule['field']) {
                'anonymous', 'dnc' => $value === '',
                'area-code' => preg_match('/^[0-9]{3}(?: *, *[0-9]{3})*$/D', $value) === 1,
                'state' => preg_match('/^[A-Z]{2}(?: *, *[A-Z]{2})*$/iD', $value) === 1,
                'caller-prefix' => preg_match('/^\+?[0-9]{1,15}$/D', $value) === 1,
            };
            if (!$valid) {
                throw ValidationException::withMessages([
                    'settings.screening_rules.'.$index.'.value' => ['Check the value for this screening rule.'],
                ]);
            }
        }
        $fields = [];
        foreach ($next['capture_headers'] ?? [] as $index => $mapping) {
            $field = $mapping['kind'].':'.strtolower($mapping['field']);
            if (isset($fields[$field]) || ($mapping['kind'] === 'lead'
                && !in_array($mapping['field'], ['first_name','last_name','company','city','state','postal_code'], true))) {
                throw ValidationException::withMessages([
                    'settings.capture_headers.'.$index.'.field' => ['Choose a supported destination field once.'],
                ]);
            }
            $fields[$field] = true;
        }
    }

    private function validateVoice(User $actor, int $organization, array $next, array $previous, bool $webhook): void
    {
        if (!$webhook) {
            foreach (self::VOICE_KEYS as $key) {
                if (isset($next[$key])) {
                    throw ValidationException::withMessages(['settings.'.$key => ['Webhook settings only apply to the programmable voice route.']]);
                }
            }
            return;
        }
        abort_if(($previous['route_type'] ?? null) !== 'webhook' && (!$actor->hasPermission('inbound.read', $organization) || !$actor->tokenCan('inbound.read')), 403);
        if (!isset($next['voice_url'])) {
            throw ValidationException::withMessages(['settings.voice_url' => ['Enter the address of your voice endpoint.']]);
        }
        foreach (['voice_url', 'voice_fallback_url'] as $key) {
            if (isset($next[$key]) && !self::publicHttpsUrl($next[$key])) {
                throw ValidationException::withMessages(['settings.'.$key => ['Use a public https:// address without a user name, password or fragment.']]);
            }
        }
    }

    /** https only, no embedded credentials, and never a loopback, private or reserved address or an internal host name. */
    public static function publicHttpsUrl(string $value): bool
    {
        $parts = parse_url($value);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host) === 1
            && !preg_match('/\.(local|localhost|internal|lan|home|corp|test|invalid|example)$/D', $host);
    }

    private function targets(int $organization, string $type): Builder
    {
        if (in_array($type, ['extension', 'voicemail'], true)) {
            return DB::table('configuration_records as profile')
                ->join('carrier_assets as asset', function ($join): void {
                    $join->on('asset.organization_id', '=', 'profile.organization_id')
                        ->on('asset.code', '=', DB::raw("profile.fields->>'asset_code'"));
                })
                ->where('profile.organization_id', $organization)->where('profile.kind', 'extension-profiles')
                ->where('asset.kind', 'endpoint')->whereNull('asset.archived_at')->whereNull('profile.deleted_at')
                ->where('profile.fields->status', 'Active')
                ->when($type === 'voicemail', fn (Builder $query) => $query->where('profile.fields->voicemail', 'Yes'))
                ->select('profile.id', 'profile.name', DB::raw("profile.fields->>'number' as number"));
        }
        $query = match ($type) {
            'ivr' => DB::table('inbound_flows'),
            'queue' => DB::table('inbound_destinations')->where('kind', 'queue')->where('status', 'approved'),
            'conference' => DB::table('configuration_records')->where('kind', 'conferences')->whereNull('deleted_at')
                ->whereRaw("fields->>'open' IS DISTINCT FROM ?", ['No']),
            'time-condition' => DB::table('configuration_records')->where('kind', 'time-conditions')->whereNull('deleted_at'),
        };
        return $query->where('organization_id', $organization)->select('id', 'name');
    }
}
