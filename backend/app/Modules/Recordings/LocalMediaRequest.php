<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use App\Modules\Foundation\Http\ApiRequest;

final class LocalMediaRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $domain = $this->routeIs('media.slots.*') ? 'agents' : 'recordings';
        $ability = $domain.'.'.($this->isMethodSafe() ? 'read' : 'manage');
        $actor = $this->user();
        return $actor && $actor->hasPermission($this->isMethodSafe() ? 'settings.read' : 'settings.manage')
            && $actor->hasPermission($ability) && $actor->tokenCan($ability)
            && ($domain !== 'agents' || ($actor->hasPermission('recordings.read') && $actor->tokenCan('recordings.read')));
    }

    public function rules(): array
    {
        if ($this->isMethodSafe()) return [];
        $fields = $this->routeIs('media.slots.*') ? [
            'clip_ids'=>['present','array','list','max:24'], 'clip_ids.*'=>['integer:strict','min:1','distinct'],
            'groups'=>['sometimes','array','list','max:12'],
            'groups.*'=>['required','array:name,clip_ids'],
            'groups.*.name'=>['required','string','max:64'],
            'groups.*.clip_ids'=>['present','array','list','max:24'],
            'groups.*.clip_ids.*'=>['required','integer:strict','min:1','distinct'],
        ] : ['audio'=>['required','string','max:349528']];
        return ['expected_version'=>['required','integer:strict','min:1'],...$fields];
    }
}
