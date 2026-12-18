<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use App\Modules\Dialing\CampaignDialerSettings;
use Illuminate\Support\Facades\DB;

/** The voice bots of a workspace: who may call in as a bot, and which campaign's answered calls a bot takes first. */
final class VoiceBots
{
    /** An IPv4 or IPv6 address, or a CIDR range of one. */
    public static function validAddress(string $value): bool
    {
        $parts = explode('/', $value);
        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (count($parts) === 1) {
            return true;
        }
        $max = str_contains($parts[0], ':') ? 128 : 32;

        return preg_match('/^[0-9]{1,3}$/D', $parts[1]) === 1 && (int) $parts[1] <= $max;
    }

    /**
     * The bot that takes a campaign's answered calls first: active, with a number to reach it, linked to the whole campaign.
     *
     * @return array{id: int, name: string, did: string}|null
     */
    public static function forCampaign(int $organization, int $campaign): ?array
    {
        $root = CampaignDialerSettings::root($organization, $campaign);
        $bot = DB::table('voice_bots')->where('organization_id', $organization)->where('campaign_id', $root)->where('active', true)->whereNotNull('did')->orderBy('id')->first(['id', 'name', 'did']);

        return $bot === null ? null : ['id' => (int) $bot->id, 'name' => (string) $bot->name, 'did' => (string) $bot->did];
    }
}
