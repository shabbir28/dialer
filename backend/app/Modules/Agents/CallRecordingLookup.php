<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pairs a softphone call with the recording the call server made for it. A browser phone call and its call-server record
 * share no identifier, so they are matched on the customer's number (last ten digits) and the closest start time.
 */
final class CallRecordingLookup
{
    /** A call-server record that carries the customer's number is matched on it within this window. */
    private const WINDOW_SECONDS = 900;
    /** Outbound records from the live tracker carry no number, so they are matched on direction and a very close start time. */
    private const CLOSE_SECONDS = 30;

    /**
     * @param  Collection<int, SoftphoneCall>  $calls
     * @return array<int, object{id: int, storage_ref: string, label: string}> keyed by softphone call id
     */
    public function forCalls(int $organization, Collection $calls): array
    {
        $calls = $calls->filter(fn (SoftphoneCall $call): bool => $this->tail($call->number) !== '')->values();
        if ($calls->isEmpty()) {
            return [];
        }
        $from = $calls->min(fn (SoftphoneCall $call): int => $call->started_at->getTimestamp()) - self::WINDOW_SECONDS;
        $to = $calls->max(fn (SoftphoneCall $call): int => $call->started_at->getTimestamp()) + self::WINDOW_SECONDS;
        $candidates = DB::table('recording_metadata as r')
            ->join('call_records as c', function ($join): void {
                $join->on('c.id', '=', 'r.call_id')->on('c.organization_id', '=', 'r.organization_id');
            })
            ->where('r.organization_id', $organization)
            ->whereRaw('coalesce(c.started_at, c.last_event_at) between to_timestamp(?) and to_timestamp(?)', [$from, $to])
            ->select('r.id', 'r.storage_ref', 'r.label', 'c.customer_number', 'c.direction', DB::raw('extract(epoch from coalesce(c.started_at, c.last_event_at)) as at'))
            ->get();
        $pairs = [];
        foreach ($calls as $call) {
            $tail = $this->tail($call->number);
            foreach ($candidates as $candidate) {
                $distance = abs((int) $candidate->at - $call->started_at->getTimestamp());
                $numbered = $candidate->customer_number !== null && $candidate->customer_number !== '';
                $fits = $numbered
                    ? $this->tail((string) $candidate->customer_number) === $tail && $distance <= self::WINDOW_SECONDS
                    : $candidate->direction === $call->direction && $distance <= self::CLOSE_SECONDS;
                if ($fits) {
                    $pairs[] = [$distance, (int) $call->id, $candidate];
                }
            }
        }
        usort($pairs, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $found = [];
        $taken = [];
        foreach ($pairs as [, $callId, $candidate]) {
            if (isset($found[$callId]) || isset($taken[$candidate->id])) {
                continue;
            }
            $found[$callId] = (object) ['id' => (int) $candidate->id, 'storage_ref' => (string) $candidate->storage_ref, 'label' => (string) $candidate->label];
            $taken[$candidate->id] = true;
        }

        return $found;
    }

    private function tail(?string $number): string
    {
        $digits = preg_replace('/\D+/', '', (string) $number) ?? '';

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }
}
