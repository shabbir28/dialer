<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\CallControl\PhoneNumber;
use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Compliance\DncNumbers;
use App\Modules\DialPolicy\AreaCodeCallerId;
use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Validation\ValidationException;

/**
 * Checks a transfer to a number outside the workspace (a mobile or landline that the agent dials on the transfer pad)
 * and picks what the carrier is asked to dial. The outside leg is a manual outbound call through the trunk, so it needs
 * manual dialing, is refused for a suppressed number, and shows the caller id the agent's own manual calls would show.
 */
final class OutsideTransfer
{
    /**
     * The outside person sees the customer's number as the caller id (10 digits for a US number) instead of the agent's own manual-call
     * number. Turned off with DIALER_TRANSFER_SHOWS_CUSTOMER=false when the carrier refuses calls whose caller id is not one of ours.
     *
     * @param array{destination: string, caller_id: string} $outside
     * @return array{destination: string, caller_id: string}
     */
    public static function showingCustomer(array $outside, ?string $customer): array
    {
        $digits = PhoneNumber::digits((string) $customer);
        if (! config('dialer.transfer_shows_customer', true) || preg_match('/^[0-9]{10,15}$/D', $digits) !== 1) {
            return $outside;
        }
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        return ['caller_id' => $digits] + $outside;
    }

    public function __construct(
        private readonly CampaignSettings $settings,
        private readonly SoftphoneDids $dids,
        private readonly AreaCodeCallerId $areaCodes,
        private readonly SoftphoneExtension $extensions,
    ) {}

    /** @return array{destination: string, caller_id: string} */
    public function prepare(User $user, int $organization, ConfigurationRecord $line, string $number): array
    {
        // The call server needs the [dialer-xfer-out] context (infrastructure/asterisk) before a customer can be sent there.
        abort_unless((bool) config('dialer.outside_transfer_dialplan'), 409, 'Transfers to outside numbers are not set up on the call server yet.');
        abort_unless($this->settings->allows($user, $organization, 'manual_dial'), 403, 'Transfers to an outside number need manual dialing, which is turned off for your account.');
        if (DncNumbers::contains($organization, $number)) {
            throw ValidationException::withMessages(['number' => ['This number cannot be contacted: suppressed.']]);
        }
        $effective = $this->settings->effective($user, $organization)['settings'] ?? [];
        $callerId = CidGroup::pick($organization, (string) ($effective['cid_group_id'] ?? ''), $number)
            ?: $this->dids->picked($organization, $user, $line)
            ?: ($this->areaCodes->for($organization, $number)
                ?? ($this->dids->selected($organization, $user, $line) ?: $this->extensions->callerId($organization, (string) $line->fields['number'])));

        return [
            // The same number the agent's manual call to it would dial: the campaign's dial prefix, then digits only.
            'destination' => PhoneNumber::digits(CampaignSettings::dialPrefix($effective).$number),
            'caller_id' => preg_replace('/\D/', '', (string) $callerId) ?? '',
        ];
    }
}
