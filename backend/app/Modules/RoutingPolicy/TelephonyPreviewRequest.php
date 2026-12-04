<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use App\Modules\Carriers\TrunkRoutingRules;
use App\Modules\Foundation\Http\ApiRequest;

final class TelephonyPreviewRequest extends ApiRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        foreach (['routing.read', 'carriers.read', ...($this->has('campaign_id') ? ['campaigns.read'] : [])] as $permission) {
            if (!$user->hasPermission($permission) || !$user->tokenCan($permission)) {
                return false;
            }
        }
        return true;
    }

    public function rules(): array
    {
        return [
            'context' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,47}$/D'],
            'extension' => ['required', 'string', 'regex:/^[0-9]{1,32}$/D'],
            'sequence' => ['required', 'integer:strict', 'between:0,1000000'],
            'campaign_id' => ['required_with:call_kind', 'integer:strict', 'min:1'],
            'call_kind' => ['required_with:campaign_id', 'in:manual,auto,transfer'],
            'opensips_sample' => ['sometimes', 'required', 'string', 'max:16384'],
            'peer_offer' => ['sometimes', 'required', 'array:codec,transport,media,dtmf'],
            'peer_offer.codec' => ['sometimes', 'required', 'in:PCMU,PCMA,G722,Opus'],
            'peer_offer.transport' => ['sometimes', 'required', 'in:UDP,TCP,TLS'],
            'peer_offer.media' => ['sometimes', 'required', 'in:RTP,SRTP-SDES'],
            'peer_offer.dtmf' => ['sometimes', 'required', 'in:RFC4733,SIP INFO,In-band'],
            ...TrunkRoutingRules::factRules(),
        ];
    }
}
