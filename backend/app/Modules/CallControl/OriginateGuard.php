<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Compliance\ContactEligibility;
use App\Modules\Leads\LeadList;
use App\Modules\Leads\LeadRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fail-closed contact check (M06) for outbound calls. The number is matched to this organization's own lead records;
 * the lead's subject reference carries the consent and suppression evidence. Suppressed, revoked and expired
 * subjects are refused outright. Anything without usable evidence is never dispatched, even in simulation.
 */
final class OriginateGuard
{
    private const REFUSED = ['suppressed', 'revoked', 'expired'];

    public function __construct(private readonly ContactEligibility $eligibility) {}

    /** @return array{eligible: bool, reason: string, subject_known: bool} */
    public function check(int $organization, string $destination, string $field = 'destination'): array
    {
        $number = ltrim($destination, '+');
        $lead = LeadRecord::where('organization_id', $organization)
            ->whereIn('list_id', LeadList::select('id')->where('organization_id', $organization))
            ->where(fn ($query) => $query->whereIn(DB::raw("attributes->>'phone_number'"), [$destination, $number, '+'.$number]))
            ->orderBy('id')->first();
        if ($lead === null) {
            return ['eligible' => false, 'reason' => 'no_subject_record', 'subject_known' => false];
        }
        $decision = $this->eligibility->evaluate($organization, (string) $lead->subject_ref, 'outbound', CarbonImmutable::now());
        if (in_array($decision['reason'], self::REFUSED, true)) {
            throw ValidationException::withMessages([$field => ['This number cannot be contacted: '.$decision['reason'].'.']]);
        }

        return ['eligible' => $decision['eligible'], 'reason' => $decision['reason'], 'subject_known' => true];
    }
}
