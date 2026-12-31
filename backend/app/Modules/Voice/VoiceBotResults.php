<?php

declare(strict_types=1);

namespace App\Modules\Voice;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What each voice bot did with the auto dialer's customers in a period: the calls sent to it, those it answered, those it handed over
 * to an agent (the customer joined the campaign's queue after the bot) and those an agent then answered. Conversion is the share of the
 * bot's answered calls that reached an agent; transfer connect is the share of its hand-overs an agent answered.
 */
final class VoiceBotResults
{
    public const PERIODS = ['today', '7d', '30d'];

    /**
     * @param list<int> $bots
     * @return array<int, array{dialed: int, answered: int, transferred: int, connected: int, transfer_rate: float|null, connect_rate: float|null, conversion: float|null}>
     */
    public static function forBots(int $organization, array $bots, string $period, string $zone): array
    {
        $now = CarbonImmutable::now($zone);
        $since = match ($period) {
            '7d' => $now->subDays(6)->startOfDay(),
            '30d' => $now->subDays(29)->startOfDay(),
            default => $now->startOfDay(),
        };
        $rows = DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('bot_id', $bots ?: [0])->where('created_at', '>=', $since->utc())
            ->groupBy('bot_id')
            ->selectRaw("bot_id, count(*) filter (where outcome <> 'refused') as dialed, count(bot_answered_at) as answered, count(handed_over_at) as transferred,"
                .' count(*) filter (where handed_over_at is not null and agent_answered_at is not null) as connected')
            ->get()->keyBy('bot_id');
        $out = [];
        foreach ($bots as $bot) {
            $row = $rows->get($bot);
            $answered = (int) ($row->answered ?? 0);
            $transferred = (int) ($row->transferred ?? 0);
            $connected = (int) ($row->connected ?? 0);
            $out[$bot] = ['dialed' => (int) ($row->dialed ?? 0), 'answered' => $answered, 'transferred' => $transferred, 'connected' => $connected,
                'transfer_rate' => self::percent($transferred, $answered), 'connect_rate' => self::percent($connected, $transferred),
                'conversion' => self::percent($connected, $answered)];
        }

        return $out;
    }

    private static function percent(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : round(100 * $part / $whole, 1);
    }
}
