<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Modules\Identity\User;
use App\Modules\Inbound\NumberConfiguration;

final class ResourcePreferences
{
    private const SCHEMAS = ['list'=>'LeadListPreferences', 'queue'=>'QueuePreferences', 'did'=>'NumberPreferences'];

    public function __construct(private readonly NumberConfiguration $numbers) {}

    public function kind(int $organization, int $id, bool $list, bool $includeArchived = false): string
    {
        if ($list) {
            DB::table('lead_lists')->where('organization_id', $organization)->when(!$includeArchived,fn ($query)=>$query->whereNull('deleted_at'))
                ->where('id', $id)->firstOrFail(['id']);
            return 'list';
        }
        return DB::table('inbound_destinations')->where('organization_id', $organization)->where('id', $id)->firstOrFail(['kind'])->kind;
    }

    private function record(int $organization, string $kind, int $id): ?ConfigurationRecord
    {
        return ConfigurationRecord::where('organization_id', $organization)
            ->where('kind', $kind.'-preferences')->where('name', (string) $id)->first();
    }

    private function view(string $kind, ?ConfigurationRecord $record): array
    {
        return ['kind'=>$kind, 'version'=>$record?->version ?? 0, 'settings'=>(object) self::publicFields($record?->fields ?? [])];
    }

    /** The signing secret is stored encrypted and never leaves the server: callers only learn that one is saved. */
    public static function publicFields(array $fields): array
    {
        if (isset($fields['voice_secret'])) {
            $fields['voice_secret_set'] = true;
        }
        unset($fields['voice_secret']);

        return $fields;
    }

    public function read(int $organization, string $kind, int $id): array
    {
        return $this->view($kind, $this->record($organization, $kind, $id));
    }

    /** The caller owns the organization's write lock and audit transaction. */
    public function save(User $actor, int $organization, string $kind, int $id, int $version, array $values): array
    {
        $record = $this->record($organization, $kind, $id);
        abort_unless(($record?->version ?? 0) === $version, 409);
        $properties = File::json(resource_path('openapi/modules/resource-settings.json'))['components']['schemas'][self::SCHEMAS[$kind]]['properties'];
        $rules = ['settings' => ['present', 'array:'.implode(',', array_keys($properties))]];
        foreach ($properties as $key => $spec) {
            $checks = match ($spec['type']) {
                'integer' => ['integer:strict', 'between:'.$spec['minimum'].','.$spec['maximum']],
                'boolean' => ['boolean:strict'],
                'array' => ['array','list','max:'.$spec['maxItems']],
                default => ['string','min:1','max:'.($spec['maxLength'] ?? 120)],
            };
            if (isset($spec['enum'])) $checks[] = Rule::in($spec['enum']);
            if (isset($spec['pattern'])) $checks[] = 'regex:~'.$spec['pattern'].'~D';
            if (($spec['format'] ?? null) === 'iana-timezone') $checks[] = 'timezone';
            if (($spec['format'] ?? null) === 'date') $checks[] = 'date_format:Y-m-d';
            $rules['settings.'.$key] = ['sometimes', ...$checks];
            if ($spec['type'] === 'array' && ($spec['items']['type'] ?? null) === 'integer') {
                $rules['settings.'.$key.'.*'] = ['integer:strict','distinct','between:1,2147483647'];
            }
        }
        if ($kind === 'did') {
            $rules += NumberConfiguration::screeningRules() + NumberConfiguration::captureRules();
        }
        Validator::make(['settings'=>$values], $rules)->validate();
        if ($kind === 'did') {
            $this->numbers->validate($actor, $organization, $values, $record?->fields ?? []);
        }
        if (isset($values['opens']) !== isset($values['closes']) ||
            (isset($values['opens']) && ($values['opens'] === $values['closes'] || !isset($values['timezone'])))) {
            throw ValidationException::withMessages(['settings.opens'=>['Set two distinct times and a time zone for the calling window.']]);
        }
        foreach ($properties as $key => $spec) {
            if (!isset($values[$key], $spec['x-reference'])) continue;
            $domain=match ($spec['x-reference']) {'agents'=>'agents','vendors'=>'leads','campaigns'=>'campaigns','queues'=>'inbound'};
            if ($values[$key]!==($record?->fields[$key]??null) && $values[$key]!==[]) {
                abort_unless($actor->hasPermission($domain.'.read',$organization),403);
            }
            $ids = (array) $values[$key];
            $query = match ($spec['x-reference']) {
                'agents' => DB::table('agent_registrations')->whereNull('deleted_at'),
                'vendors' => DB::table('configuration_records')->where('kind','lead-vendors')->whereNull('deleted_at'),
                'campaigns' => DB::table('campaigns')->whereNull('archived_at'),
                'queues' => DB::table('inbound_destinations')->where('kind','queue')->where('status','approved'),
            };
            if ($query->where('organization_id',$organization)->whereIn('id',$ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['settings.'.$key=>['Choose a current record from this organization.']]);
            }
        }
        if ($kind === 'did') {
            // A new secret is encrypted; a saved one is kept while the client still reports it as set; otherwise it is dropped.
            $keep = ($values['voice_secret_set'] ?? false) === true ? ($record?->fields['voice_secret'] ?? null) : null;
            unset($values['voice_secret_set']);
            if (isset($values['voice_secret'])) {
                $values['voice_secret'] = Crypt::encryptString($values['voice_secret']);
            } elseif ($keep !== null && ($values['route_type'] ?? null) === 'webhook') {
                $values['voice_secret'] = $keep;
            }
        }
        $record ??= new ConfigurationRecord();
        $record->organization_id = $organization;
        $record->kind = $kind.'-preferences';
        $record->name = (string) $id;
        $record->fields = $values;
        $record->version = $version + 1;
        $record->save();
        return $this->view($kind, $record);
    }
}
