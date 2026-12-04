<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Provider\MockProvider;
use App\Modules\Provider\ObservationProjector;
use App\Modules\Provider\ProviderUnavailable;
use PHPUnit\Framework\TestCase;

final class ProviderReadTest extends TestCase
{
    public function test_mock_projection_is_deterministic_scoped_and_handles_unknown_offline_duplicate_and_stale(): void
    {
        $source = new MockProvider(new ObservationProjector());
        $snapshot = $source->snapshot(19);
        self::assertSame($snapshot, $source->snapshot(19));
        self::assertSame("synthetic", $snapshot["source"]);
        self::assertSame("unverified", $snapshot["native_status"]);
        self::assertSame(["connected", "offline", "unknown"], array_column($snapshot["agents"], "state"));
        self::assertSame(["paused", "active"], array_column($snapshot["campaigns"], "state"));
        self::assertSame(1, $snapshot["ignored_duplicates"]);
        self::assertSame(1, $snapshot["ignored_stale"]);
        self::assertSame("2026-12-01T09:30:00Z", $snapshot["agents"][0]["observed_at"]);
        self::assertNotSame(
            $snapshot["agents"][0]["provider_id"],
            $source->snapshot(20)["agents"][0]["provider_id"],
        );
    }

    public function test_malformed_cross_scope_and_conflicting_events_are_safely_rejected(): void
    {
        $projector = new ObservationProjector();
        $event = (new MockProvider($projector))->events(19)[0];
        foreach (
            [
                [null],
                [array_replace($event, ["organization_id" => 20])],
                [array_replace($event, ["observed_at" => "2026-02-31T10:00:00Z"])],
                [array_replace($event, ["event_id" => "invalid secret"])],
                [$event, array_replace($event, ["state" => "paused"])],
            ]
            as $events
        ) {
            try {
                $projector->project($events, 19);
                self::fail("An invalid observation was accepted");
            } catch (ProviderUnavailable $e) {
                self::assertSame(503, $e->getStatusCode());
                self::assertSame("The provider observation is unavailable.", $e->getMessage());
            }
        }
    }

    public function test_timeout_and_access_denial_fixtures_discard_private_upstream_metadata(): void
    {
        $projector = new ObservationProjector();
        foreach (["timeout", "access_denied", "invalid_response"] as $failure) {
            try {
                $projector->readResult([
                    "status" => $failure,
                    "diagnostic" => "synthetic-private-marker",
                    "events" => [],
                ], 19);
                self::fail("Expected failed read fixture to be rejected");
            } catch (ProviderUnavailable $error) {
                self::assertSame(503, $error->getStatusCode());
                self::assertSame("The provider observation is unavailable.", $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }
}
