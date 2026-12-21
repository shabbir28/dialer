<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use App\Modules\Dialing\CampaignDialerSettings;
use Illuminate\Support\Facades\DB;

/** The voice bots of a workspace: who may call in as a bot, and which campaign's answered calls a bot takes first. */
final class VoiceBots
{
    public const MODES = ['auto_dial', 'outbound_transfer', 'inbound'];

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
     * The call server endpoint of a bot that calls from one public IPv4 address: the SIP Trunk Inventory (IP allowlist) makes it as trk-<address>.
     * A range or an IPv6 address has no single endpoint to dial, so such a bot cannot take the dialer's calls.
     */
    public static function endpointFor(string $address): ?string
    {
        return preg_match('/^(?:[0-9]{1,3}\.){3}[0-9]{1,3}$/D', $address) === 1 && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? 'trk-'.str_replace('.', '-', $address) : null;
    }

    /**
     * Whether calls may be sent to the bot now: the bot dialplan is on the call server and the bot's address has been let in.
     * Cached for a few seconds so a round of the dialer asks the call server once.
     */
    public static function ready(string $endpoint, \App\Modules\Provider\CallProvider $provider): bool
    {
        if (! config('dialer.bot_dialplan')) {
            return false;
        }
        if (! $provider instanceof \App\Modules\Provider\AsteriskCallProvider) {
            return true;
        }

        return \Illuminate\Support\Facades\Cache::remember('bot-ready:'.$endpoint, 15, fn (): bool => $provider->endpointExists($endpoint));
    }

    /** The address as it is compared with the caller's: IPv6 in its short form, a range keeps its mask. */
    public static function normalizeAddress(string $value): string
    {
        [$base, $bits] = array_pad(explode('/', $value, 2), 2, null);
        $packed = @inet_pton($base);

        return $packed === false ? $value : inet_ntop($packed).($bits === null ? '' : '/'.$bits);
    }

    /**
     * The bot that takes a campaign's answered calls first: the one chosen for this campaign or group in the campaign listing; with no choice made,
     * the active bot of the whole campaign. A bot must be active, with a number to reach it and one address to dial.
     *
     * @return array{id: int, name: string, did: string, endpoint: string}|null
     */
    public static function forCampaign(int $organization, int $campaign): ?array
    {
        $chosen = DB::table('campaign_bots')->where('organization_id', $organization)->where('campaign_id', $campaign)->first(['bot_id']);
        $query = DB::table('voice_bots')->where('organization_id', $organization)->where('active', true)->where('mode', 'auto_dial')->whereNotNull('did');
        if ($chosen !== null) {
            $bot = $chosen->bot_id === null ? null : $query->where('id', $chosen->bot_id)->first(['id', 'name', 'did', 'ip']);
        } else {
            $bot = $query->where('campaign_id', CampaignDialerSettings::root($organization, $campaign))->orderBy('id')->first(['id', 'name', 'did', 'ip']);
        }
        $endpoint = $bot === null ? null : self::endpointFor((string) $bot->ip);

        return $bot === null || $endpoint === null ? null : ['id' => (int) $bot->id, 'name' => (string) $bot->name, 'did' => (string) $bot->did, 'endpoint' => $endpoint];
    }

    /**
     * The bot an agent may send the customer of an outbound call to: active, in "outbound transfer" mode, with its number, working for a campaign the agent is in.
     *
     * @return array{id: int, name: string, did: string, endpoint: string}|null
     */
    public static function transferBotFor(int $organization, int $user): ?array
    {
        $roots = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')->where('a.organization_id', $organization)->where('a.user_id', $user)
            ->selectRaw('coalesce(c.parent_id, c.id) as root')->pluck('root')->all();
        $bots = DB::table('voice_bots')->where('organization_id', $organization)->where('active', true)->where('mode', 'outbound_transfer')->whereNotNull('did')->whereIn('campaign_id', $roots ?: [0])->orderBy('id')->get(['id', 'name', 'did', 'ip']);
        foreach ($bots as $bot) {
            if (($endpoint = self::endpointFor((string) $bot->ip)) !== null) {
                return ['id' => (int) $bot->id, 'name' => (string) $bot->name, 'did' => (string) $bot->did, 'endpoint' => $endpoint];
            }
        }

        return null;
    }
}
