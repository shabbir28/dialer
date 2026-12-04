<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AgentObservation
{
    private const TRANSITIONS = [
        "unknown" => ["available", "paused", "connected", "wrap_up", "offline"],
        "offline" => ["available"],
        "available" => ["paused", "connected", "offline"],
        "paused" => ["available", "offline"],
        "connected" => ["wrap_up", "offline"],
        "wrap_up" => ["available", "paused", "offline"],
    ];

    public static function states(): array
    {
        return array_keys(self::TRANSITIONS);
    }

    /** Caller holds the organization write lock in this transaction. */
    public function apply(RegisteredAgent $agent, string $event, string $state, string $time): string
    {
        $observed = Carbon::parse($time)->utc();
        $existing = DB::table("agent_observation_events")
            ->where(["agent_id" => $agent->id, "event_id" => $event])
            ->first();
        if ($existing) {
            abort_unless(
                $existing->state === $state && Carbon::parse($existing->observed_at)->equalTo($observed),
                409,
            );
            return "duplicate";
        }
        $stale = $agent->observed_at && $observed->lessThanOrEqualTo($agent->observed_at);
        if (
            !$stale &&
            $state !== "unknown" &&
            $state !== $agent->state &&
            !in_array($state, self::TRANSITIONS[$agent->state], true)
        ) {
            throw ValidationException::withMessages([
                "state" => ["The observed state transition is invalid."],
            ]);
        }
        DB::table("agent_observation_events")->insert([
            "agent_id" => $agent->id,
            "event_id" => $event,
            "state" => $state,
            "observed_at" => $observed->format("Y-m-d H:i:s.uP"),
        ]);
        if ($stale) {
            return "stale";
        }
        $agent->forceFill(["state" => $state, "observed_at" => $observed])->save();
        return "applied";
    }
}
