<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Calls\CallRecord;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\CallProvider;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Call actions, programmable-voice (MoXML) steps, originate and conference moderation.
 * They are validated, checked against this organization's records and written to call_control_actions.
 * No telephony provider is contacted, so every answer says mode "simulation".
 */
final class CallActionController
{
    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly CallProvider $provider,
        private readonly OriginateGuard $guard,
        private readonly CallEventBroadcaster $stream,
    ) {}

    public function __invoke(CallControlRequest $request, int $organization, string|int|null $call = null): JsonResponse
    {
        $operation = $request->operation();
        $definition = ControlOperations::all()[$operation];
        $input = $request->validated();
        // Route values arrive by position: a call reference for call actions, a room id for conference actions.
        $record = $definition['target'] === 'conference' ? (int) $call : null;
        $result = $this->access->change($request, $organization, 'manage', 'call_control.'.$operation,
            function () use ($request, $organization, $operation, $definition, $input, $call, $record): array {
                $target = $definition['target'] === 'call' ? $this->call($organization, (string) $call) : null;
                if ($definition['target'] === 'conference') {
                    ConfigurationRecord::where('organization_id', $organization)->where('kind', 'conferences')->findOrFail($record);
                }
                $this->checkReferences($organization, $input);
                // Outbound dialing is checked for consent and suppression before anything is handed to the provider.
                $eligibility = in_array($operation, ['originate', 'click-to-call'], true)
                    ? $this->guard->check($organization, $input['destination'])
                    : null;
                if ($this->provider->supports($operation) && empty($input['extension'])) {
                    throw ValidationException::withMessages(['extension' => ['Choose the extension that should ring first.']]);
                }
                $outcome = $eligibility !== null && ! $eligibility['eligible']
                    ? ['mode' => 'simulation', 'dispatched' => false, 'provider_ref' => 'blocked']
                    : $this->provider->perform($organization, $operation, $input);
                $id = DB::table('call_control_actions')->insertGetId([
                    'organization_id' => $organization,
                    'call_id' => $target?->id,
                    'operation' => $operation,
                    'mode' => $outcome['mode'],
                    'parameters' => json_encode($input + ($definition['target'] === 'conference' ? ['conference_id' => $record] : []), JSON_THROW_ON_ERROR),
                    'key_id' => $request->user()->currentAccessToken()?->getKey(),
                    'created_at' => now(),
                ]);

                $this->stream->publish($organization, ['operation' => $operation, 'action_id' => $id,
                    'call_id' => $target?->id, 'correlation_id' => $target?->correlation_id, 'at' => now()->utc()->toISOString()]);

                return [
                    'id' => $id,
                    'operation' => $operation,
                    'mode' => $outcome['mode'],
                    'accepted' => true,
                    'dispatched' => $outcome['dispatched'],
                    'provider_ref' => $outcome['provider_ref'],
                    'eligibility' => $eligibility,
                    'call_id' => $target?->id,
                    'correlation_id' => $target?->correlation_id,
                    'parameters' => (object) $input,
                    'recorded_at' => now()->utc()->toISOString(),
                ];
            });

        return ApiResponse::success($request, $result);
    }

    private function call(int $organization, string $reference): CallRecord
    {
        return self::findCall($organization, $reference);
    }

    /** A call is addressed by its numeric id or by its correlation id (the uuid of the provider call). */
    public static function findCall(int $organization, string $reference): CallRecord
    {
        $query = CallRecord::where('organization_id', $organization);

        return ctype_digit($reference) && strlen($reference) < 19
            ? $query->findOrFail((int) $reference)
            : $query->where('correlation_id', $reference)->firstOrFail();
    }

    private function checkReferences(int $organization, array $input): void
    {
        $checks = [
            'queue_id' => fn (int $id): bool => DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'queue')->where('id', $id)->exists(),
            'agent_id' => fn (int $id): bool => DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $id)->exists(),
            'conference_id' => fn (int $id): bool => ConfigurationRecord::where('organization_id', $organization)->where('kind', 'conferences')->whereKey($id)->exists(),
            'campaign_id' => fn (int $id): bool => DB::table('campaigns')->where('organization_id', $organization)->where('id', $id)->whereNull('archived_at')->exists()
                && app(\App\Modules\Campaigns\CampaignAccess::class)->allows(request()->user(), $organization, $id),
            'extension' => fn (string $code): bool => DB::table('carrier_assets')->where('organization_id', $organization)->where('kind', 'endpoint')->where('code', $code)->whereNull('archived_at')->exists(),
            'audio_id' => fn (int $id): bool => ConfigurationRecord::where('organization_id', $organization)->where('kind', 'audio-library')->whereKey($id)->exists(),
        ];
        foreach ($checks as $field => $exists) {
            if (isset($input[$field]) && ! $exists($field === 'extension' ? (string) $input[$field] : (int) $input[$field])) {
                throw ValidationException::withMessages([$field => ['Choose a record that belongs to this organization.']]);
            }
        }
        if (isset($input['with_call'])) {
            self::findCall($organization, $input['with_call']);
        }
    }
}
