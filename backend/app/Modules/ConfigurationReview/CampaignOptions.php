<?php

declare(strict_types=1);

namespace App\Modules\ConfigurationReview;

use Illuminate\Validation\Rule;

final class CampaignOptions
{
    public static function rules(int $org): array
    {
        $groups = json_decode(file_get_contents(resource_path('campaign-options.json')), true, flags: JSON_THROW_ON_ERROR);
        $rules = [];
        $keys = [];
        foreach ($groups as $fields) {
            foreach ($fields as $field) {
                $key = $field['key'];
                $keys[] = $key;
                $rules['options.'.$key] = match ($field['type']) {
                    'toggle' => ['sometimes', 'boolean:strict'],
                    'number' => ['sometimes', 'integer:strict', 'min:0', 'max:'.$field['max']],
                    'decimal' => ['sometimes', 'numeric:strict', 'min:0', 'max:'.$field['max']],
                    'choice' => ['sometimes', Rule::in($field['options'])],
                    'text' => ['sometimes', 'string', 'max:'.$field['max']],
                    'reference' => ['sometimes', 'integer:strict', 'min:1', self::reference($field['source'], $org)],
                    'references' => ['sometimes','array','list','max:'.$field['max']],
                };
                if ($field['type'] === 'references') {
                    $rules['options.'.$key.'.*'] = ['integer:strict','min:1','distinct',self::reference($field['source'],$org)];
                }
                if (isset($field['pattern'])) $rules['options.'.$key][] = 'regex:~'.$field['pattern'].'~D';
            }
        }
        return ['options' => ['sometimes', 'array:'.implode(',', $keys)], ...$rules];
    }

    private static function reference(string $source, int $org): object
    {
        $rule = match ($source) {
            'trunk' => Rule::exists('carrier_assets', 'id')->where('kind', 'carrier')->whereNull('archived_at'),
            'team' => Rule::exists('organization_teams', 'id'),
            'list' => Rule::exists('lead_lists', 'id')->whereNull('deleted_at'),
            'ivr' => Rule::exists('inbound_flows','id'),
            'queue' => Rule::exists('inbound_destinations','id')->where('kind','queue')->where('status','approved'),
            'agent-scripts' => Rule::exists('configuration_records', 'id')->where('kind', $source)->whereNull('deleted_at')
                ->where(fn ($query) => $query->where(fn ($q) => $q->whereNull('fields->offered')->orWhere('fields->offered', '<>', 'No'))),
            default => Rule::exists('configuration_records', 'id')->where('kind', $source)->whereNull('deleted_at'),
        };
        return $rule->where('organization_id', $org);
    }
}
