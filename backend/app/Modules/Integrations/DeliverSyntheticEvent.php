<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use App\Modules\Calls\CallRecord;
use App\Modules\Identity\User;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DeliverSyntheticEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public array $backoff = [2, 10];

    public function __construct(public readonly int $deliveryId, public readonly int $actorId) {}

    public function handle(EventReceiver $receiver): void
    {
        $failed = DB::transaction(function () use ($receiver): bool {
            $row = DB::table('integration_deliveries')->where('id',$this->deliveryId)->lockForUpdate()->firstOrFail();
            if (in_array($row->state,['delivered','rejected','failed'],true)) {
                return false;
            }
            $subscription = Subscription::findOrFail($row->subscription_id);
            $actor = User::find($this->actorId);
            $call = CallRecord::where('organization_id',$subscription->organization_id)->whereKey($row->call_id)->first();
            $permitted = $actor?->hasPermission('integrations.manage') && $call && !$call->has_gaps && $call->ended_at;
            if ($permitted) {
                try {
                    DirectoryAccess::scope($actor,$subscription->organization_id,'manage');
                } catch (\Illuminate\Auth\Access\AuthorizationException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                    $permitted = false;
                }
            }
            $query = DB::table('integration_deliveries')->where('id',$this->deliveryId);
            if (!$permitted) {
                $query->update(['state'=>'rejected','updated_at'=>now()]);
                return false;
            }
            $attempts = $row->attempts + 1;
            $timestamp = now()->timestamp;
            $body = json_encode(['event'=>'call.completed','event_id'=>$row->event_id,'resource_id'=>(int)$row->call_id,'source'=>'synthetic'], JSON_THROW_ON_ERROR);
            $signature = hash_hmac('sha256',$timestamp.'.'.$row->event_id.'.'.$body,$subscription->signing_key);
            try {
                DB::transaction(fn () => $receiver->accept($subscription,$row->event_id,$timestamp,$body,$signature));
            } catch (Throwable) {
                $query->update(['attempts'=>$attempts,'state'=>$attempts>=3?'failed':'retryable','updated_at'=>now()]);
                return true;
            }
            $query->update(['state'=>'delivered','attempts'=>$attempts,'delivered_at'=>now(),'updated_at'=>now()]);
            return false;
        });
        if ($failed) {
            throw new \RuntimeException('The local synthetic receiver could not accept the event.');
        }
    }
}
