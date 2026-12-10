<?php

declare(strict_types=1);

namespace App\Modules\Chat;

use App\Modules\Foundation\Http\ApiRequest;

final class ChatRequest extends ApiRequest
{
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'chat.conversations.store' => ['title' => ['sometimes', 'string', 'max:120']],
            'chat.messages.store' => ['content' => ['required', 'string', 'min:1', 'max:2000']],
            'chat.actions.confirm' => ['password' => ['sometimes', 'string', 'min:8', 'max:72']],
            default => [],
        };
    }
}
