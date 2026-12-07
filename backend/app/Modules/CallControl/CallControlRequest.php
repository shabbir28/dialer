<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Foundation\Http\ApiRequest;

/** Validates every call-control operation by its route name: key.cc.<operation>. */
final class CallControlRequest extends ApiRequest
{
    private const ID = ['required', 'integer', 'min:1'];
    private const CALL = 'regex:/^[A-Za-z0-9._:-]{1,120}$/D';

    public function authorize(): bool
    {
        // The key middleware already admitted the operation; this only requires a signed-in key owner.
        return $this->user() !== null;
    }

    public function operation(): string
    {
        return substr((string) $this->route()->getName(), strlen('key.cc.'));
    }

    public function rules(): array
    {
        $operation = $this->operation();
        $actions = ControlOperations::all();
        if (isset($actions[$operation])) {
            return $actions[$operation]['rules'];
        }

        return match ($operation) {
            'recordings', 'voicemails', 'dids' => self::paginationRules(),
            'voicemail-update' => ['state' => ['required', 'in:Heard,Unheard']],
            'did-update' => [
                'voice_url' => ['sometimes', 'nullable', 'url:https', 'max:300'],
                'voice_method' => ['sometimes', 'in:GET,POST'],
                'status_callback_url' => ['sometimes', 'nullable', 'url:https', 'max:300'],
            ],
            'queue-update' => ['name' => ['sometimes', 'string', 'max:100'], 'code' => ['sometimes', 'string', 'regex:/^[a-z][a-z0-9_-]{0,47}$/D']],
            'queue-members-replace' => ['agent_ids' => ['present', 'array', 'list', 'max:100'], 'agent_ids.*' => ['integer', 'min:1', 'distinct']],
            'ivr-actions-replace' => [
                'actions' => ['present', 'array', 'list', 'max:10'],
                'actions.*' => ['array:digit,to'],
                'actions.*.digit' => ['required', 'string', 'regex:/^[0-9]$/D', 'distinct'],
                'actions.*.to' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,47}$/D'],
                'fallback' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z][a-z0-9_-]{0,47}$/D'],
            ],
            'leads-lookup' => [
                'phone_numbers' => ['required', 'array', 'list', 'min:1', 'max:100'],
                'phone_numbers.*' => ['string', 'regex:/^\+?[0-9]{3,20}$/D', 'distinct'],
            ],
            'events-config-save' => [
                'url' => ['required', 'url:https', 'max:300'],
                'events' => ['required', 'array', 'list', 'min:1', 'max:4'],
                'events.*' => ['in:call.started,call.answered,call.updated,call.ended', 'distinct'],
                'enabled' => ['sometimes', 'boolean:strict'],
                'secret' => ['sometimes', 'string', 'min:12', 'max:64'],
            ],
            'events-auth' => [
                'channel_name' => ['required', 'string', 'max:150'],
                'socket_id' => ['required', 'string', 'regex:/^\d{1,20}\.\d{1,20}$/D'],
            ],
            'events-poll' => [
                'cursor' => ['sometimes', 'string', 'regex:/^[0-9T:.+Z-]{10,40}\|[A-Za-z0-9._:-]{1,120}$/D'],
                'limit' => ['sometimes', 'integer', 'between:1,100'],
            ],
            default => [],
        };
    }
}
