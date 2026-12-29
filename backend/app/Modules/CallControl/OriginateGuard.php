<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Compliance\ContactEligibility;
use App\Modules\Leads\LeadList;
use App\Modules\Leads\LeadRecord;
use App\Modules\StateCallTimes\StateCallWindow;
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

    public function __construct(private readonly ContactEligibility $eligibility, private readonly StateCallWindow $stateWindow) {}

    /** The lead record this organization holds for a number, if any. */
    public function lead(int $organization, string $destination): ?LeadRecord
    {
        return LeadRecord::where('organization_id', $organization)
            ->whereIn('list_id', LeadList::select('id')->where('organization_id', $organization))
            ->where(fn ($query) => $query->whereIn(DB::raw("attributes->>'phone_number'"), $this->spellings($destination)))
            ->orderBy('id')->first();
    }

    /** @return array{eligible: bool, reason: string, subject_known: bool} */
    public function check(int $organization, string $destination, string $field = 'destination', bool $allowUnlisted = false): array
    {
        if (\App\Modules\Compliance\DncNumbers::contains($organization, $destination)) {
            throw ValidationException::withMessages([$field => ['This number cannot be contacted: suppressed.']]);
        }
        $labNumber = in_array(PhoneNumber::digits($destination), array_map(PhoneNumber::digits(...), config('dialer.lab_destinations', [])), true);
        $lead = $this->lead($organization, $destination);
        if ($lead === null) {
            // A listed lab number (the owner's own phone) may be dialed without a lead record.
            if ($labNumber) {
                return ['eligible' => true, 'reason' => 'lab_allowlist', 'subject_known' => false];
            }

            // An agent dialing by hand may call a number that is on no list. The internal DNC list and the blacklist were checked above.
            return $allowUnlisted ? ['eligible' => true, 'reason' => 'manual_unlisted', 'subject_known' => false]
                : ['eligible' => false, 'reason' => 'no_subject_record', 'subject_known' => false];
        }
        $decision = $this->eligibility->evaluate($organization, (string) $lead->subject_ref, 'outbound', CarbonImmutable::now());
        if (in_array($decision['reason'], self::REFUSED, true)) {
            throw ValidationException::withMessages([$field => ['This number cannot be contacted: '.$decision['reason'].'.']]);
        }

        // A list a Super Admin attested as consented stands in for the missing per-person consent record (suppressed, revoked and
        // expired subjects were refused above, and Do Not Call and the calling hours still apply).
        if ($decision['reason'] === 'missing_evidence' && \App\Modules\Leads\ListConsent::attested($organization, (int) $lead->list_id)) {
            $decision = ['eligible' => true, 'reason' => 'list_attested'] + $decision;
        }

        // The owner turned the consent-evidence gate off: a lead with no consent record is dialable (the refusals above still apply).
        if ($decision['reason'] === 'missing_evidence' && ! config('dialer.consent_evidence_required')) {
            $decision = ['eligible' => true, 'reason' => 'consent_not_required'] + $decision;
        }

        // A state that is not a real one (a heading such as "State" loaded into the file) is replaced by the state of the area code.
        $window = $this->stateWindow->check($organization, \App\Modules\Leads\UsStates::normalise(((array) $lead->attributes)['state'] ?? null) ?? \App\Modules\Leads\UsStates::fromPhone($destination));
        if (! $window['allowed']) {
            throw ValidationException::withMessages([$field => ['This number cannot be called now: outside the permitted calling hours for '.$window['state'].'.']]);
        }

        return $labNumber ? ['eligible' => true, 'reason' => 'lab_allowlist', 'subject_known' => true]
            : ['eligible' => $decision['eligible'], 'reason' => $decision['reason'], 'subject_known' => true];
    }

    /** @return list<string> the ways a stored lead number may be written */
    private function spellings(string $destination): array
    {
        $digits = PhoneNumber::digits($destination);
        $national = strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;

        return array_values(array_unique([$destination, $digits, '+'.$digits, $national, '1'.$national]));
    }
}
