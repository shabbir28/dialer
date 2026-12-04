<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Consent */
final class ConsentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,
            'subject_ref' => $this->subject_ref,
            'scope' => $this->scope,
            'source' => $this->source,
            'evidence_ref' => $this->evidence_ref,
            'granted_at' => $this->granted_at->toISOString(),
            'expires_at' => $this->expires_at->toISOString(),
            'revoked_at' => $this->revoked_at?->toISOString(),
            'retention_review_at' => $this->retention_review_at->toISOString(),
        ];
    }
}
