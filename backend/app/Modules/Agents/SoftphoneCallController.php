<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** A member's own softphone rehearsal history. Nothing here contacts a telephony provider. */
final class SoftphoneCallController
{
    public function __construct(private readonly AgentDialerPolicy $dialer, private readonly CampaignAccess $access,
        private readonly \App\Modules\Campaigns\CampaignSettings $settings) {}

    public function dispositions(SoftphoneRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        $allowCallbacks = ! $actor->isAgent() || in_array('callback_disposition', $this->dialer->state($organization, $actor)['permissions'], true);
        // The campaign's Scheduled Callbacks setting: N hides callback outcomes.
        $settings = $this->settings->effective($actor, $organization)['settings'];
        $allowCallbacks = $allowCallbacks && ($settings['scheduled_callbacks'] ?? 'Y') !== 'N';
        $includeCampaigns = $actor->isSuperAdmin();
        // Besides the shared dispositions, a member gets the statuses of the campaigns they work on.
        $campaigns = $includeCampaigns ? null : SoftphoneDispositions::campaignsFor($this->access, $actor, $organization);
        $choices = SoftphoneDispositions::available($organization, $allowCallbacks, $includeCampaigns, $campaigns)
            ->select('configuration_records.id', 'configuration_records.name')->selectRaw("configuration_records.fields->>'shortcut' as shortcut")
            ->selectRaw("(configuration_records.fields->>'category' = 'Callback' or coalesce(configuration_records.fields->>'callback', 'No') = 'Yes') as is_callback");
        if ($includeCampaigns) {
            $choices->addSelect('campaigns.name as campaign_name');
        }
        $page = $choices->orderByRaw("(fields->>'position')::integer")
            ->orderBy('configuration_records.name')->orderBy('configuration_records.id')
            ->paginate($request->integer('per_page', 25));
        return ApiResponse::page($request, $page, static fn ($row): array => [
            'id' => $row->id, 'label' => $row->name, 'campaign_name' => $row->campaign_name ?? null,
            'shortcut' => is_string($row->shortcut) && preg_match('/^[1-9]$/D', $row->shortcut) === 1 ? $row->shortcut : null,
            'callback' => (bool) $row->is_callback,
        ]);
    }

    public function index(SoftphoneCallRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        DirectoryAccess::scope($actor, $organization, 'useSoftphone');
        if ($actor->isAgent()) {
            $this->dialer->authorize($this->dialer->state($organization, $actor), 'call_history');
        }
        $calls = SoftphoneCall::where('organization_id', $organization)->where('user_id', $actor->getKey());
        $page = DateWindow::apply($calls, $request, 'started_at')->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, static fn (SoftphoneCall $call): array => $call->summary());
    }

    public function store(SoftphoneCallRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validated();
        $input['started_at'] = CarbonImmutable::parse($input['started_at'])->utc();
        $call = DB::transaction(function () use ($actor, $organization, $input, $extensions): SoftphoneCall {
            DirectoryAccess::scope($actor, $organization, 'useSoftphone', $actor->isAgent());
            $allowCallbacks = true;
            if ($actor->isAgent()) {
                $actions = [$input['direction'] === 'outbound' ? 'manual_dial' : 'inbound_calls'];
                if (isset($input['transferred_to'])) {
                    $actions[] = 'transfer';
                }
                if (in_array($input['outcome'], ['declined', 'cancelled'], true)) {
                    $actions[] = 'hangup';
                }
                if ($input['disposition'] === 'callback_requested') {
                    $actions[] = 'callback_disposition';
                }
                $state = $this->dialer->state($organization, $actor);
                $this->dialer->authorize($state, ...$actions);
                $allowCallbacks = in_array('callback_disposition', $state['permissions'], true);
            }

            return SoftphoneCall::firstOrCreate(
                ['organization_id' => $organization, 'user_id' => $actor->getKey(), 'client_ref' => $input['client_ref']],
                function () use ($input, $organization, $actor, $allowCallbacks, $extensions): array {
                    $id = $input['disposition_id'] ?? null;
                    $auto = $input['auto_status'] ?? null;
                    unset($input['disposition_id'], $input['auto_status']);
                    if ($auto !== null) {
                        // Only the statuses the campaign itself sets are accepted here.
                        $effective = $this->settings->effective($actor, $organization);
                        $allowed = array_filter([$effective['settings']['dispo_max_dispo'] ?? '', $effective['settings']['disable_dispo_status'] ?? '',
                            $effective['settings']['dead_max_dispo'] ?? '']);
                        if (! in_array(strtoupper($auto), array_map('strtoupper', $allowed), true)) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['auto_status' => ['This status is not set by your campaign.']]);
                        }
                        $input['disposition_snapshot'] = ['id' => null, 'code' => strtoupper($auto), 'label' => strtoupper($auto), 'campaign_id' => $effective['campaign']['id'] ?? null];
                    }
                    if ($id !== null) {
                        $input['disposition_snapshot'] = SoftphoneDispositions::snapshot($organization, $allowCallbacks, $id, $actor->isSuperAdmin(),
                            $actor->isSuperAdmin() ? null : SoftphoneDispositions::campaignsFor($this->access, $actor, $organization));
                    }
                    return [...$input, 'extension' => $extensions->resolve($organization, $actor)?->fields['number'] ?? null];
                },
            );
        }, 3);

        if ($call->wasRecentlyCreated) {
            $this->suppressWhenDoNotCall($request, $organization, $call);
            $this->leadStatus($organization, $call);
        }

        if ($call->wasRecentlyCreated && $call->direction === 'outbound') {
            // Handling the lead ends the callback this agent had started on it.
            // An answered call by a human ends it; otherwise an ANYONE callback may be set again (Auto Reschedule).
            $snapshot = $call->disposition_snapshot ?? [];
            $human = $call->outcome === 'completed' && (isset($snapshot['id'])
                ? DB::table('configuration_records')->where('id', $snapshot['id'])->value(DB::raw("fields->>'answered'")) === 'Yes'
                : in_array($call->disposition, ['information_provided', 'callback_requested', 'not_interested', 'wrong_number'], true));
            app(AgentCallbacks::class)->finishFor($actor, $organization, (string) $call->number, $human);
        }

        return ApiResponse::success($request, $call->summary(), $call->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * The lead's dial status follows the agent's call, as on VICIdial's list: the disposition code, or what the call came to
     * (A answered, NA not answered, B declined). A customer the auto dialer put through is that call's lead; a call the agent
     * dialed counts as a call to every lead with that number.
     */
    private function leadStatus(int $organization, SoftphoneCall $call): void
    {
        $code = $call->disposition_snapshot['code'] ?? $call->disposition;
        $status = $code ?? match ((string) $call->outcome) { 'completed' => 'A', 'cancelled' => 'NA', 'declined' => 'B', default => null };
        if ($status === null) {
            return;
        }
        $auto = \App\Modules\Dialing\LeadDialState::autoDialed($organization, (string) $call->number, ['answered']);
        if ($auto !== null) {
            \App\Modules\Dialing\LeadDialState::set([$auto], (string) $status);

            return;
        }
        if ($call->direction !== 'outbound') {
            return;
        }
        $leads = \App\Modules\Dialing\LeadDialState::byPhone($organization, (string) $call->number);
        foreach ($leads as $lead) {
            \App\Modules\Dialing\LeadDialState::placed($lead);
        }
        \App\Modules\Dialing\LeadDialState::set($leads, (string) $status);
    }

    /**
     * A call saved with a "Do not call" disposition puts its number on the internal DNC list, so it is never dialed again
     * (manual dial, Active mode and callbacks all check that list). The call itself stays in call history with its disposition.
     */
    private function suppressWhenDoNotCall(SoftphoneCallRequest $request, int $organization, SoftphoneCall $call): void
    {
        $id = $call->disposition_snapshot['id'] ?? null;
        if ($id === null || DB::table('configuration_records')->where('id', $id)->where('organization_id', $organization)->value(DB::raw("fields->>'category'")) !== 'Do not call') {
            return;
        }
        $phone = \App\Modules\Compliance\DncNumbers::normalize((string) $call->number);
        if ($phone === null) {
            return;
        }
        $added = DB::table('dnc_numbers')->insertOrIgnore(['organization_id' => $organization, 'campaign_id' => null, 'phone' => $phone, 'added_by' => $request->user()->getKey(), 'created_at' => now()]);
        if ($added > 0) {
            \App\Modules\Identity\AuditTrail::record($request, 'compliance.dnc.added_by_disposition', 'organization:'.$organization, $call->id);
        }
        // The number is also listed on the DNC list of the campaign the agent worked for, so the campaign's DNC screen shows where it came from.
        // The internal list above stays as well: a Do Not Call request still holds in every campaign.
        $campaign = app(\App\Modules\Campaigns\CampaignSettings::class)->effective($request->user(), $organization)['campaign']['id'] ?? null;
        if ($campaign !== null) {
            $campaign = (int) (DB::table('campaigns')->where('organization_id', $organization)->where('id', (int) $campaign)->value('parent_id') ?? $campaign);
            DB::table('dnc_numbers')->insertOrIgnore(['organization_id' => $organization, 'campaign_id' => $campaign, 'phone' => $phone, 'added_by' => $request->user()->getKey(), 'created_at' => now()]);
        }
        // The lead records that carry this number are suppressed too, so callbacks, the hopper and the lead queue never offer them again.
        $subjects = DB::table('lead_records')->where('organization_id', $organization)->whereNull('deleted_at')
            ->whereRaw("right(regexp_replace(coalesce(attributes->>'phone_number', ''), '\\D', '', 'g'), 10) = ?", [substr($phone, -10)])->pluck('subject_ref')->all();
        if ($subjects !== []) {
            app(\App\Modules\Compliance\ContactEligibility::class)->suppress($organization, $subjects, 'dnc_disposition');
        }
    }
}
