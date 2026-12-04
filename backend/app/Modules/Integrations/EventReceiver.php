<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use Illuminate\Container\Attributes\Bind;

#[Bind(SyntheticReceiver::class)]
interface EventReceiver
{
    public function accept(Subscription $subscription, string $eventId, int $timestamp, string $body, string $signature): void;
}
