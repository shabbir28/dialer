<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use App\Modules\Campaigns\Campaign;
use App\Modules\Carriers\CarrierAsset;
use App\Modules\ConfigurationReview\RegistryType;

final class CampaignRoutePreference
{
    public function read(int $organization, int $campaign, string $kind): array
    {
        $registry = Campaign::where('organization_id', $organization)->whereNull('archived_at')->findOrFail($campaign);
        $published = RegistryType::Campaign->revisions()->where('registry_id', $registry->id)
            ->where('version', $registry->current_version)->where('review_state', 'published')->first();
        $options = json_decode($published?->options ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $trunk = isset($options[$kind.'_trunk']) ? CarrierAsset::where('organization_id', $organization)
            ->where('kind', 'carrier')->whereKey($options[$kind.'_trunk'])->value('code') : null;
        $mode = $options['dial_mode'] ?? 'Manual';
        $active = $published?->desired_state === 'active'
            && !in_array($options['requested_status'] ?? null, ['Completed', 'Archived', 'Draft', 'Paused'], true);

        return [
            'revision' => $published === null ? null : (int) $published->version,
            'trunk' => $trunk,
            'configured' => isset($options[$kind.'_trunk']),
            'block' => !$active ? 'campaign_not_active' :
                ($kind === 'auto' && !in_array($mode, ['Ratio', 'Blended', 'Press-1'], true) ? 'campaign_call_kind_unavailable' : null),
        ];
    }
}
