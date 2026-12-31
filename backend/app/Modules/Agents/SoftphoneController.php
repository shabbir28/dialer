<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class SoftphoneController
{
    public function __construct(private readonly AgentDialerPolicy $dialer, private readonly SoftphoneDids $dids) {}

    public function __invoke(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $state = $this->dialer->state($organization, $request->user());
        $line = $extensions->resolve($organization, $request->user());

        return ApiResponse::success($request, [
            'mode' => 'simulation',
            'extension' => $line ? SoftphoneExtension::summary($line) : null,
            'dids' => $this->dids->available($organization, $request->user(), $line),
            'caller_id' => $this->dids->selected($organization, $request->user(), $line),
            'paused' => $state['paused'],
            'can_receive' => in_array('inbound_calls', $state['permissions'], true),
            'rehearsal' => config('dialer.call_provider') === 'mock',
            'can_pause' => in_array('pause', $state['permissions'], true),
            // A call from the workspace queue (the auto dialer's, or one taken from the Queue list) is waiting or being rung: the
            // browser phone connects the ring that follows without an Answer press.
            'queue_call' => ! $state['paused'] && ! $request->user()->isSuperAdmin() && DB::table('call_records as c')->where('c.organization_id', $organization)->where('c.direction', 'inbound')->where('c.state', 'active')
                ->whereIn('c.queue_code', ['org'.$organization.'support', ...\App\Modules\Dialing\CampaignDialerSettings::queuesOf($organization, (int) $request->user()->id)])->where('c.started_at', '>', now()->subSeconds(150))
                ->whereNotExists(fn ($legs) => $legs->selectRaw('1')->from('call_legs as l')->whereColumn('l.call_id', 'c.id')->whereNotNull('l.answered_at'))->exists(),
        ]);
    }

    public function select(SoftphoneRequest $request, int $organization, DirectoryAccess $directory,
        SoftphoneExtension $extensions, InventoryProfiles $inventory): JsonResponse
    {
        $personalSelection = $request->user()->isSuperAdmin();
        $result = $directory->change($request, $organization, $personalSelection ? 'useSoftphone' : 'manage', 'softphone.extension.selected',
            function () use ($organization, $request, $extensions, $inventory, $personalSelection): array {
                $id = $request->validated('extension_id');
                if ($personalSelection) {
                    $extensions->selectWorkspaceLine($organization, $request->user(), $id, $request->validated('previous_id'));
                } else {
                    $extensions->switchAssignment($organization, $request->user(), $id, $request->validated('previous_id'), $inventory);
                }
                return ['id' => $id];
            });
        return ApiResponse::success($request, $result);
    }

    public function choices(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $page = $extensions->activeProfiles($organization)->orderBy('id')->paginate($request->integer('per_page', 25));
        return ApiResponse::page($request, $page, SoftphoneExtension::summary(...));
    }

    /**
     * A super admin sets the numbers of the extension shown on the softphone: the one inbound number that rings it and the
     * outbound number (caller ID) its calls show. Agents cannot change either.
     */
    public function numbers(SoftphoneRequest $request, int $organization, DirectoryAccess $directory, SoftphoneExtension $extensions,
        \App\Modules\Workspace\ResourcePreferences $preferences): JsonResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $result = $directory->change($request, $organization, 'manage', 'softphone.numbers.changed', function () use ($organization, $request, $extensions, $preferences): array {
            $line = $extensions->resolve($organization, $request->user()) ?? throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
            $known = array_column($this->dids->available($organization, $request->user(), null), 'number');
            if ($request->filled('outbound')) {
                $number = SoftphoneDids::national((string) $request->validated('outbound'));
                if (! in_array($number, $known, true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['outbound' => ['Choose one of the numbers of the number inventory.']]);
                }
                $fields = $line->fields;
                $fields['caller_id'] = $number;
                $line->fields = $fields;
                $line->forceFill(['version' => $line->version + 1])->save();
            }
            if ($request->filled('inbound')) {
                $number = SoftphoneDids::national((string) $request->validated('inbound'));
                $destinations = DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')->get(['id', 'code']);
                $target = $destinations->first(fn (object $row): bool => SoftphoneDids::national(substr((string) $row->code, 4)) === $number);
                if ($target === null) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['inbound' => ['Choose an approved number of the number inventory.']]);
                }
                // The extension keeps one inbound number: numbers that rang it before are released, the chosen one is routed to it.
                foreach ($destinations as $row) {
                    $current = $preferences->read($organization, 'did', (int) $row->id);
                    $settings = (array) $current['settings'];
                    $routedHere = ($settings['route_type'] ?? null) === 'extension' && ($settings['route_id'] ?? null) === $line->id;
                    if ((int) $row->id !== (int) $target->id && ! $routedHere) {
                        continue;
                    }
                    foreach (['queue_id', 'route_id', 'route_type', 'voice_url', 'voice_method', 'voice_fallback_url', 'voice_secret', 'voice_secret_set', 'voice_timeout_ms'] as $key) {
                        unset($settings[$key]);
                    }
                    if ((int) $row->id === (int) $target->id) {
                        $settings += ['route_type' => 'extension', 'route_id' => $line->id];
                    }
                    $preferences->save($request->user(), $organization, 'did', (int) $row->id, (int) $current['version'], $settings);
                }
                DB::afterCommit(static fn () => app(ExtensionRouting::class)->sync());
            }

            return ['id' => $line->id];
        });

        return ApiResponse::success($request, $result);
    }

    /** Picks which of the member's numbers customers see on their outbound calls. */
    public function callerId(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $line = $extensions->resolve($organization, $request->user());
        if (!$this->dids->select($organization, $request->user(), $line, $request->validated('number'))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['number' => ['Choose one of the numbers shown on your softphone.']]);
        }

        return ApiResponse::success($request, ['caller_id' => $this->dids->selected($organization, $request->user(), $line)]);
    }

    public function presence(SoftphoneRequest $request, int $organization): JsonResponse
    {
        $state = $this->dialer->setPaused($organization, $request->user(), $request->validated('paused'), $request->validated('pause_code'));
        return ApiResponse::success($request, ['paused' => $state['paused'], 'pause_code' => $state['pause_code']]);
    }

    /** The VICIdial settings of the member's campaign that the softphone follows (null when none apply). */
    public function campaignSettings(SoftphoneRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        $group = \App\Modules\Organizations\GroupVicidial::forMember($organization, $request->user()->id)['settings'] ?? null;

        return ApiResponse::success($request, app(\App\Modules\Campaigns\CampaignSettings::class)->effective($request->user(), $organization)
            + ['validator' => \App\Modules\Agents\Validators::is($organization, (int) $request->user()->getKey()),
                // direct: a call that rings this extension connects at once; ring: it rings first and waits for Accept or Reject.
                'inbound_answer' => (string) ($request->user()->inbound_answer ?? 'direct'),
                'group' => $group === null ? null : array_intersect_key($group, array_flip(['agent_call_log_view', 'agent_status_view_time', 'agent_fullscreen', 'agent_xfer_consultative', 'agent_xfer_blind_transfer']))]);
    }

    /**
     * The Dead Call Trigger Audio of the member's campaign (an Audio Library clip), played on the agent's screen when the customer has
     * hung up and the call has stayed in wrap-up for Dead Call Trigger Seconds. Only the clip the campaign chose is served; 404 otherwise.
     */
    public function deadCallAudio(SoftphoneRequest $request, int $organization): \Symfony\Component\HttpFoundation\Response
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $settings = app(\App\Modules\Campaigns\CampaignSettings::class)->effective($request->user(), $organization)['settings'] ?? [];
        $clip = trim((string) ($settings['dead_trigger_filename'] ?? ''));
        $wave = ctype_digit($clip) && str_contains((string) ($settings['dead_trigger_action'] ?? ''), 'AUDIO')
            ? DB::table('local_audio_clips as c')->join('configuration_records as r', 'r.id', '=', 'c.record_id')->where('r.organization_id', $organization)
                ->where('r.kind', 'audio-library')->whereNull('r.deleted_at')->where('c.record_id', (int) $clip)->value('c.pcm_wave') : null;
        $bytes = $wave === null ? false : base64_decode((string) $wave, true);
        abort_if($bytes === false || $bytes === '', 404, 'No dead call audio is set for your campaign.');

        return response($bytes, 200, ['Content-Type' => 'audio/wav', 'Cache-Control' => 'private, max-age=300', 'Content-Disposition' => 'inline; filename="dead-call.wav"']);
    }

    /** The agent's scheduled callbacks and the rules the campaign sets for them. */
    public function callbacks(SoftphoneRequest $request, int $organization, \App\Modules\Agents\AgentCallbacks $callbacks): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        return ApiResponse::success($request, $callbacks->list($request->user(), $organization));
    }

    public function scheduleCallback(SoftphoneRequest $request, int $organization, \App\Modules\Agents\AgentCallbacks $callbacks): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        return ApiResponse::success($request, $callbacks->schedule($request->user(), $organization, $request->validated('number'),
            \Carbon\CarbonImmutable::parse($request->validated('scheduled_at')), $request->validated('comments'), $request->validated('user_only'), $request->validated('timezone')), 201);
    }

    public function moveCallback(SoftphoneRequest $request, int $organization, int $callback, \App\Modules\Agents\AgentCallbacks $callbacks): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $callbacks->move($request->user(), $organization, $callback, $request->validated('status'));

        return ApiResponse::success($request, ['id' => $callback, 'status' => $request->validated('status')]);
    }

    /** The agent screen counters the member's campaign shows (today's calls and talk, queue, leads). */
    public function agentStats(SoftphoneRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        return ApiResponse::success($request, app(\App\Modules\Campaigns\CampaignSettings::class)->agentStats($request->user(), $organization));
    }

    /** The pause codes of the member's campaigns, and whether one must be chosen to pause. */
    public function pauseCodes(SoftphoneRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');

        return ApiResponse::success($request, app(\App\Modules\Campaigns\CampaignSettings::class)->pauseCodes($request->user(), $organization));
    }

    public function callState(SoftphoneRequest $request, int $organization): JsonResponse
    {
        $phase = $request->validated('phase');
        $this->dialer->setCallState($organization, $request->user(), $phase, $request->validated('mode'));
        return ApiResponse::success($request, ['phase' => $phase]);
    }
}
