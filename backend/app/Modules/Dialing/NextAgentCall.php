<?php

declare(strict_types=1);

namespace App\Modules\Dialing;

use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Identity\User;
use App\Modules\Identity\UserLevels;
use Illuminate\Support\Facades\DB;

/**
 * VICIdial's Next Agent Call: which free agent of a campaign gets its next answered customer. The campaign's queue (org<N>a<campaign>)
 * does the choosing, so each method becomes an Asterisk queue strategy plus a penalty per agent: among the free agents the queue rings
 * one with the lowest penalty first, and the strategy chooses between agents with the same penalty.
 *
 *   random                       random
 *   oldest_call_start            the agent whose last call started longest ago (penalty by that order), then the longest waiting
 *   oldest_call_finish           the agent whose last call ended longest ago (leastrecent)
 *   longest_wait_time            the agent who has been waiting longest (leastrecent)
 *   overall_user_level           the highest user level first (penalty 9 - level), random among equals
 *   campaign_rank                the highest rank for this campaign first (user screen, -9..9; penalty 9 - rank), random among equals
 *   campaign_grade_random        random, weighted by each agent's grade for this campaign (user screen, 1..10)
 *   fewest_calls                 the agent with the fewest calls of this campaign today first, random among equals
 *   *_wait_time                  the same, the longest waiting first among equals (leastrecent)
 */
final class NextAgentCall
{
    public const DEFAULT = 'longest_wait_time';

    /** Methods whose penalties change with every call or by chance: set while dialing, never written into the queues file. */
    public const MOVING = ['oldest_call_start', 'campaign_grade_random', 'fewest_calls', 'fewest_calls_wait_time'];

    public function __construct(private readonly CampaignSettings $settings) {}

    /** The campaign's Next Agent Call (its own campaign screen setting; a user group follows its campaign's queue). */
    public function method(int $organization, int $root): string
    {
        $method = strtolower(trim((string) ($this->settings->forCampaign($organization, $root)['next_agent_call'] ?? self::DEFAULT)));

        return in_array($method, ['random', 'oldest_call_start', 'oldest_call_finish', 'overall_user_level', 'campaign_rank', 'campaign_grade_random',
            'fewest_calls', 'longest_wait_time', 'overall_user_level_wait_time', 'campaign_rank_wait_time', 'fewest_calls_wait_time'], true) ? $method : self::DEFAULT;
    }

    /** The Asterisk queue strategy of a method. */
    public static function strategy(string $method): string
    {
        return match ($method) {
            'oldest_call_start', 'oldest_call_finish', 'longest_wait_time', 'overall_user_level_wait_time', 'campaign_rank_wait_time', 'fewest_calls_wait_time' => 'leastrecent',
            default => 'random',
        };
    }

    /**
     * Each agent's penalty in the campaign's queue (0 rings first).
     *
     * @param array<string, int> $members extension number => user id
     * @return array<string, int> extension number => penalty
     */
    public function penalties(int $organization, int $root, string $method, array $members): array
    {
        if ($members === []) {
            return [];
        }
        $base = str_replace('_wait_time', '', $method);
        $users = in_array($base, ['overall_user_level', 'campaign_rank', 'campaign_grade_random'], true)
            ? User::whereIn('id', array_values(array_unique($members)))->get()->keyBy('id') : collect();
        $penalties = [];
        switch ($base) {
            case 'overall_user_level':
                foreach ($members as $extension => $user) {
                    $penalties[(string) $extension] = isset($users[$user]) ? max(0, 9 - UserLevels::for($users[$user])) : 8;
                }
                break;
            case 'campaign_rank':
                foreach ($members as $extension => $user) {
                    $rank = $users[$user]->vicidial['campaign_ranks'][(string) $root] ?? 0;
                    $penalties[(string) $extension] = 9 - max(-9, min(9, is_numeric($rank) ? (int) $rank : 0));
                }
                break;
            case 'campaign_grade_random':
                // A weighted random order (each agent's chance grows with their grade), drawn again every time the penalties are set.
                $keys = [];
                foreach ($members as $extension => $user) {
                    $grade = $users[$user]->vicidial['campaign_grades'][(string) $root] ?? 1;
                    $grade = max(1, min(10, is_numeric($grade) ? (int) $grade : 1));
                    $keys[(string) $extension] = (mt_rand(1, mt_getrandmax()) / mt_getrandmax()) ** (1 / $grade);
                }
                arsort($keys);
                $penalties = array_flip(array_map('strval', array_keys($keys)));
                break;
            case 'fewest_calls':
                $today = DB::table('auto_dial_attempts')->where('organization_id', $organization)
                    ->whereIn('campaign_id', DB::table('campaigns')->where('organization_id', $organization)->where(fn ($q) => $q->where('id', $root)->orWhere('parent_id', $root))->select('id'))
                    ->whereIn('agent_extension', array_map('strval', array_keys($members)))->where('agent_answered_at', '>=', now()->startOfDay())
                    ->groupBy('agent_extension')->selectRaw('agent_extension, count(*) as calls')->pluck('calls', 'agent_extension');
                $penalties = self::ordered(array_map(fn ($extension): int => (int) ($today[(string) $extension] ?? 0), array_combine(array_map('strval', array_keys($members)), array_keys($members))));
                break;
            case 'oldest_call_start':
                $last = DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('agent_extension', array_map('strval', array_keys($members)))
                    ->where('agent_answered_at', '>', now()->subDay())->groupBy('agent_extension')->selectRaw('agent_extension, max(agent_answered_at) as last_start')->pluck('last_start', 'agent_extension');
                $penalties = self::ordered(array_map(fn ($extension): int => isset($last[(string) $extension]) ? (int) strtotime((string) $last[(string) $extension]) : 0,
                    array_combine(array_map('strval', array_keys($members)), array_keys($members))));
                break;
            default:
                foreach (array_keys($members) as $extension) {
                    $penalties[(string) $extension] = 0;
                }
        }

        return $penalties;
    }

    /**
     * Penalties from a value per agent, the lowest value first: equal values share a penalty.
     *
     * @param array<string, int> $values
     * @return array<string, int>
     */
    private static function ordered(array $values): array
    {
        $levels = array_values(array_unique($values));
        sort($levels);
        $rank = array_flip($levels);

        return array_map(fn (int $value): int => $rank[$value], $values);
    }
}
