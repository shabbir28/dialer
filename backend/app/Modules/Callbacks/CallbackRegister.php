<?php

declare(strict_types=1);

namespace App\Modules\Callbacks;

use App\Modules\Compliance\ContactEligibility;
use App\Modules\Leads\LeadRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CallbackRegister
{
    public function __construct(private ContactEligibility $eligibility) {}

    public function lead(int $org, int $id): LeadRecord
    {
        return LeadRecord::where('organization_id', $org)
            ->whereIn('list_id', DB::table('lead_lists')->whereNull('deleted_at')->select('id'))
            ->findOrFail($id);
    }

    public function describe(int $org, object $record): array
    {
        return [
            'id' => $record->id,
            'subject_ref' => $record->subject_ref,
            'requested_at' => CarbonImmutable::parse($record->requested_at)->toISOString(),
            'timezone' => $record->timezone,
            'scope' => 'callback',
            'cancelled_at' => $record->cancelled_at
                ? CarbonImmutable::parse($record->cancelled_at)->toISOString()
                : null,
            'eligibility' => $this->eligibility->evaluate(
                $org,
                $record->subject_ref,
                'callback',
                CarbonImmutable::now(),
            ),
        ];
    }

    public function outcomes(int $org): \Illuminate\Database\Query\Builder
    {
        return DB::table('call_dispositions as d')
            ->join('disposition_categories as c', 'd.category_id', '=', 'c.id')
            ->where('d.organization_id', $org)
            ->select(
                'd.id',
                'd.subject_ref',
                'd.call_id',
                'd.category_id',
                'c.name as category',
                'c.effect',
                'd.recorded_at',
            );
    }

    /** Called inside the caller's organization-locked and audited transaction. */
    public function record(int $org, array $input): array
    {
        $lead = $this->lead($org, $input['lead_id']);
        DB::table('call_records')
            ->where('organization_id', $org)
            ->where('id', $input['call_id'])
            ->firstOrFail();
        $category = DB::table('disposition_categories')
            ->where('organization_id', $org)
            ->where('id', $input['category_id'])
            ->firstOrFail();
        $key = [
            'organization_id' => $org,
            'list_id' => $lead->list_id,
            'subject_ref' => $lead->subject_ref,
            'category_id' => $category->id,
            'call_id' => $input['call_id'],
        ];
        $inserted = DB::table('call_dispositions')->insertOrIgnore($key + ['recorded_at' => now()]);
        if ($inserted && $category->effect === 'opt_out') {
            $this->eligibility->suppress($org, [$lead->subject_ref], 'disposition');
        }
        $id = DB::table('call_dispositions')->where($key)->value('id');
        return (array) $this->outcomes($org)->where('d.id', $id)->firstOrFail();
    }
}
