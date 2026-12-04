<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class LeadFieldRules
{
    public static function forList(LeadList $list): array
    {
        return ConfigurationRecord::where('organization_id',$list->organization_id)->where('kind','custom-fields')
            ->whereIn('fields->key',$list->fields)->orderBy('id')->get()->mapWithKeys(fn ($r)=>[$r->fields['key']=>$r->fields])->all();
    }

    public static function validValue(string $value, array $field): bool
    {
        if (mb_strlen($value)>120) return false;
        return match ($field['type']) {
            'Number' => is_numeric($value) && is_finite((float) $value),
            'Date' => Validator::make(['v'=>$value],['v'=>'date_format:Y-m-d'])->passes(),
            'Choice' => empty($field['choices']) || in_array($value,self::choices($field['choices']),true),
            'Yes / no' => in_array($value, ['Yes', 'No'], true),
            'Email address' => Validator::make(['v' => $value], ['v' => 'email:rfc'])->passes(),
            'Phone number' => preg_match('/^\+?[0-9][0-9 ().-]{2,31}$/D', $value) === 1,
            'Web address' => Validator::make(['v' => $value], ['v' => 'url:http,https'])->passes(),
            default => true,
        };
    }

    public static function choices(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim',preg_split('/\R/u',$value)),fn ($s)=>$s!=='')));
    }

    public static function apply(array $definitions, array $input, ?array $existing, bool $administrator): array
    {
        foreach ($definitions as $key=>$field) {
            $value=$input[$key]??null;
            $default=$field['default_value']??null;
            $previous=$existing[$key]??null;
            if (($field['read_only']??'No')==='Yes' && !$administrator) {
                $fixed=$existing===null?$default:$previous;
                if ($value!==null && $value!=='' && $value!==$fixed) {
                    throw ValidationException::withMessages(['attributes.'.$key=>['This field is read-only.']]);
                }
                $value=$fixed;
            } elseif (($value===null || $value==='') && $existing===null) {
                $value=$default;
            }
            if ($value===null || $value==='') {
                if (($field['required']??'No')==='Yes') {
                    throw ValidationException::withMessages(['attributes.'.$key=>['This field is required.']]);
                }
                unset($input[$key]);
            } else {
                if (!self::validValue($value,$field)) {
                    throw ValidationException::withMessages(['attributes.'.$key=>['Enter a valid field value.']]);
                }
                $input[$key]=$value;
            }
        }
        return $input;
    }
}
