<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SyntheticReceiver implements EventReceiver
{
    public function accept(Subscription $subscription, string $eventId, int $timestamp, string $body, string $signature): void
    {
        if (abs(now()->timestamp - $timestamp) > 300
            || !hash_equals(hash_hmac('sha256',$timestamp.'.'.$eventId.'.'.$body,$subscription->signing_key),$signature)) {
            throw new RuntimeException('Synthetic signature rejected.');
        }
        $message=json_decode($body,true, flags: JSON_THROW_ON_ERROR);
        if (array_keys($message)!==['event','event_id','resource_id','source'] || $message['event']!=='call.completed'
            || $message['source']!=='synthetic' || $message['event_id']!==$eventId || !is_int($message['resource_id'])) {
            throw new RuntimeException('Synthetic event schema rejected.');
        }
        DB::table('integration_receipts')->insertOrIgnore(['event_id'=>$eventId,
            'subscription_id'=>$subscription->id,'accepted_at'=>now()]);
    }
}
