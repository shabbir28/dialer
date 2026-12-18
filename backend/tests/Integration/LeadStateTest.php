<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\CallControl\OriginateGuard;
use App\Modules\Leads\LeadBulkImport;
use App\Modules\Leads\LeadList;
use App\Modules\Leads\LeadStateRepair;
use App\Modules\Leads\UsStates;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LeadStateTest extends WorkspaceTestCase
{
    public function test_states_are_recognised_by_code_or_name_and_numbers_give_their_area_code_state(): void
    {
        self::assertSame('TX', UsStates::normalise(' tx '));
        self::assertSame('NY', UsStates::normalise('New York'));
        self::assertNull(UsStates::normalise('State'));
        self::assertNull(UsStates::normalise('N/A'));
        self::assertNull(UsStates::normalise(''));
        self::assertSame('TX', UsStates::fromPhone('12145550100'));
        self::assertSame('CA', UsStates::fromPhone('(415) 555-0100'));
        self::assertSame('FL', UsStates::fromPhone('+1 305 555 0100'));
        self::assertNull(UsStates::fromPhone('18005550100'), 'toll-free numbers belong to no state');
        self::assertNull(UsStates::fromPhone('4412345678'));
    }

    public function test_an_import_never_keeps_a_heading_as_the_state_and_fills_a_missing_one_from_the_area_code(): void
    {
        [, $organization] = $this->member();
        $list = LeadList::findOrFail(DB::table('lead_lists')->insertGetId(['organization_id' => $organization->id, 'name' => 'States', 'fields' => '[]']));
        $report = app(LeadBulkImport::class)->run($list, [
            ['phone_number' => '2145550101', 'state' => 'State'],
            ['phone_number' => '4155550102', 'state' => 'Nevada'],
            ['phone_number' => '3055550103'],
            ['phone_number' => '8005550104', 'state' => 'State'],
        ], true, false, 'authorized-import');
        self::assertSame(4, $report['accepted']);
        $state = fn (string $digits) => DB::table('lead_records')->where('list_id', $list->id)->whereRaw("attributes->>'phone_number' = ?", [$digits])->value(DB::raw("attributes->>'state'"));
        self::assertSame('TX', $state('12145550101'));
        self::assertSame('NV', $state('14155550102'), 'a state given in the file wins over the area code');
        self::assertSame('FL', $state('13055550103'));
        self::assertNull($state('18005550104'));
    }

    public function test_leads_loaded_with_a_heading_as_their_state_are_repaired_and_then_follow_the_calling_hours_of_their_state(): void
    {
        [, $organization] = $this->member();
        $list = LeadList::findOrFail(DB::table('lead_lists')->insertGetId(['organization_id' => $organization->id, 'name' => 'Heading', 'fields' => '[]']));
        $add = fn (string $phone, ?string $state) => DB::table('lead_records')->insertGetId(['organization_id' => $organization->id, 'list_id' => $list->id,
            'subject_ref' => 'sub_'.bin2hex(random_bytes(6)), 'attributes' => json_encode(['phone_number' => $phone] + ($state === null ? [] : ['state' => $state])), 'provenance' => 'authorized-import']);
        $heading = $add('12145550101', 'State');
        $tollFree = $add('18005550102', 'State');
        $real = $add('14155550103', 'CA');
        $none = $add('13055550104', null);

        self::assertSame(['fixed' => 1, 'removed' => 1], LeadStateRepair::run(2));
        $attributes = fn (int $id): array => json_decode((string) DB::table('lead_records')->where('id', $id)->value('attributes'), true);
        self::assertSame('TX', $attributes($heading)['state']);
        self::assertArrayNotHasKey('state', $attributes($tollFree));
        self::assertSame('CA', $attributes($real)['state']);
        self::assertArrayNotHasKey('state', $attributes($none), 'a lead with no state is left alone');
        self::assertSame(['fixed' => 0, 'removed' => 0], LeadStateRepair::run(), 'repeating it changes nothing');

        // A Texas rule that is closed right now now applies to the Texas number (it used to be skipped because of the heading).
        DB::table('state_call_times')->insert(['organization_id' => $organization->id, 'state' => 'TX', 'name' => 'Texas', 'zone' => 'America/Chicago', 'opens' => '00:00', 'closes' => '00:01',
            'days' => json_encode([1, 2, 3, 4, 5, 6, 7]), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->travelTo(now()->setTimezone('America/Chicago')->setTime(12, 0));
        try {
            app(OriginateGuard::class)->check($organization->id, '12145550101');
            self::fail('Texas calling hours are closed, the call must be refused.');
        } catch (ValidationException $refusal) {
            self::assertStringContainsString('calling hours', $refusal->errors()['destination'][0]);
        }
    }
}
