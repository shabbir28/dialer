<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use Carbon\CarbonImmutable;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

final class ContactEligibility
{
    /** Evaluate the current decision at read time. Real jurisdiction policy is pending legal review. */
    public function evaluate(int $organization, string $subject, string $scope, CarbonImmutable $at): array
    {
        if (self::isSuppressed($organization, $subject)) {
            $reason = 'suppressed';
        } else {
            $consent = Consent::query()
                ->where('organization_id', $organization)
                ->where('subject_ref', $subject)
                ->where('scope', $scope)
                ->where('granted_at', '<=', $at)
                ->orderByDesc('granted_at')
                ->orderByDesc('id')
                ->first();
            $reason = match (true) {
                $consent === null || $consent->evidence_ref === '' => 'missing_evidence',
                $consent->revoked_at !== null => 'revoked',
                $at->greaterThanOrEqualTo($consent->expires_at) => 'expired',
                default => 'policy_unavailable',
            };
        }

        return ['eligible' => false, 'reason' => $reason, 'evaluated_at' => $at->toISOString()];
    }

    public function suppress(int $organization, array $subjects, string $source): int
    {
        $now = now()->format('Y-m-d H:i:s.uP');
        $rows = array_map(
            static fn(string $ref): array => [
                'organization_id' => $organization,
                'subject_ref' => $ref,
                'source' => $source,
                'recorded_at' => $now,
            ],
            array_values(array_unique($subjects)),
        );

        $added = DB::table('contact_suppressions')->insertOrIgnore($rows);
        $inactive = ConfigurationRecord::where('organization_id',$organization)->where('kind','suppression-lift')
            ->whereIn('name', DB::table('contact_suppressions')->where('organization_id',$organization)
                ->whereIn('subject_ref',$subjects)->pluck('id')->map(strval(...)))->get();
        if ($inactive->isNotEmpty()) {
            DB::table('contact_suppressions')->where('organization_id',$organization)
                ->whereIn('id',$inactive->pluck('name')->map(intval(...)))
                ->update(['recorded_at'=>$now,'source'=>$source]);
            foreach ($inactive as $marker) {
                ConfigurationRecord::where('organization_id',$organization)->where('kind','suppression-reason')->where('name',$marker->name)->delete();
                $marker->delete();
            }
        }
        return $added + $inactive->count();
    }

    public static function isSuppressed(int $organization, string $subject): bool
    {
        return self::activeSuppressions($organization)
            ->where('subject_ref', $subject)->exists()
            || ConfigurationRecord::where('organization_id', $organization)->where('kind', 'blacklist')
                ->where('fields->subject_ref', $subject)->exists();
    }

    public static function activeSuppressions(int $organization): \Illuminate\Database\Query\Builder
    {
        return DB::table('contact_suppressions')->where('organization_id', $organization)
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from('configuration_records as lift')
                ->whereColumn('lift.organization_id','contact_suppressions.organization_id')
                ->where('lift.kind','suppression-lift')->whereNull('lift.deleted_at')
                ->whereRaw('lift.name = CAST(contact_suppressions.id AS text)'));
    }
}
