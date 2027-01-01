<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use App\Modules\Dialing\MachineDisposition;
use App\Modules\Dialing\LeadDialState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns call-server events into the workspace's call records and legs, so Live Calls and the softphone can follow a
 * real call as it rings, is answered and ends. Only PJSIP channels of a known extension are tracked, and only
 * identifiers and times are stored: never phone numbers.
 */
final class LiveCallTracker
{
    /** Channel names look like PJSIP/1001-0000000a (an agent) or PJSIP/connectivo-0000000b (the carrier trunk). */
    private const CHANNEL = '/^PJSIP\/([A-Za-z0-9_-]+)-[0-9a-f]{8}$/D';

    /** @var array<string, int|null> extension number => organization id */
    private array $owners = [];

    public function __construct(private readonly CallEventBroadcaster $stream, private readonly ?ConferenceHangup $conference = null, private readonly ?\App\Modules\Provider\CallProvider $provider = null) {}

    /** @param array<string, string> $event */
    public function handle(array $event): void
    {
        match ($event['Event'] ?? '') {
            'QueueCallerJoin' => $this->queueJoin($event),
            'DialBegin' => $this->dialBegin($event),
            'DialState' => $this->dialState($event),
            'DialEnd' => $this->dialEnd($event),
            'HangupRequest' => $this->hangupRequest($event),
            'Hangup' => $this->hangup($event),
            'ConfbridgeJoin' => $this->room($event, true),
            'ConfbridgeLeave' => $this->room($event, false),
            'UserEvent' => $this->userEvent($event),
            'ChannelTalkingStart', 'ChannelTalkingStop' => $this->customerHeard($event),
            default => null,
        };
    }

    /**
     * The dialplan reports an answering machine with UserEvent(AmdMachine,Queue: ${EXTEN},Number: ${AUTO_DEST}) just before it hangs up.
     * The auto-dial attempt becomes "machine" and gets the campaign's machine disposition, since no agent will ever see the call.
     *
     * @param array<string, string> $event
     */
    private function userEvent(array $event): void
    {
        if (($event['UserEvent'] ?? '') === 'AmdResult') {
            $this->amdResult($event);

            return;
        }
        if (($event['UserEvent'] ?? '') === 'AmdMessage') {
            // The Answering Machine Message started on this machine: it counts for the lead's Voicemail Message Daily Limit.
            $digits = preg_replace('/\D/', '', (string) ($event['Number'] ?? '')) ?? '';
            if (strlen($digits) >= 7 && preg_match('/^org([1-9][0-9]*)(?:support|a[1-9][0-9]*)$/D', (string) ($event['Queue'] ?? ''), $match) === 1) {
                $attempt = DB::table('auto_dial_attempts')->where('organization_id', (int) $match[1])->where('outcome', 'machine')->whereNull('amd_message_at')
                    ->whereRaw('right(number, 10) = ?', [substr($digits, -10)])->where('created_at', '>', now()->subMinutes(5))->orderByDesc('id')->value('id');
                if ($attempt !== null) {
                    DB::table('auto_dial_attempts')->where('id', $attempt)->update(['amd_message_at' => now()]);
                }
            }

            return;
        }
        if (($event['UserEvent'] ?? '') === 'AutoDrop') {
            // Nobody took the customer within the campaign's Drop Call Seconds (dialer-autowait): dropped now, whatever the Drop Action does next.
            if (preg_match('/^org([1-9][0-9]*)(?:support|a[1-9][0-9]*)$/D', (string) ($event['Queue'] ?? ''), $match) === 1) {
                $this->markDropped((int) $match[1], preg_replace('/\D/', '', (string) ($event['Number'] ?? '')) ?? '');
            }

            return;
        }
        if (($event['UserEvent'] ?? '') === 'DeadAirWatch') {
            // The dialplan switched TALK_DETECT on for this call's customer channel: only such calls are judged for dead air.
            if (($linked = (string) ($event['Linkedid'] ?? '')) !== '') {
                Cache::put('dead_air.watch.'.$linked, true, 14400);
            }

            return;
        }
        // The workspace queue, or a campaign's own auto dialer queue (VICIdial rules).
        if (($event['UserEvent'] ?? '') !== 'AmdMachine' || preg_match('/^org([1-9][0-9]*)(?:support|a[1-9][0-9]*)$/D', (string) ($event['Queue'] ?? ''), $match) !== 1) {
            return;
        }
        $digits = preg_replace('/\D/', '', (string) ($event['Number'] ?? '')) ?? '';
        if (strlen($digits) < 7) {
            return;
        }
        $organization = (int) $match[1];
        // The ring timer may have called the attempt "no answer" just before the machine was recognised, so that counts as well.
        $attempt = DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('outcome', ['placed', 'no_answer'])
            ->whereRaw('right(number, 10) = ?', [substr($digits, -10)])->where('created_at', '>', now()->subMinutes(3))->orderByDesc('id')->first(['id', 'campaign_id']);
        if ($attempt === null) {
            return;
        }
        DB::table('auto_dial_attempts')->where('id', $attempt->id)->update(['outcome' => 'machine',
            'disposition' => MachineDisposition::label($organization, $attempt->campaign_id === null ? null : (int) $attempt->campaign_id)]);
        LeadDialState::set([(int) DB::table('auto_dial_attempts')->where('id', $attempt->id)->value('lead_record_id')],
            MachineDisposition::code($organization, $attempt->campaign_id === null ? null : (int) $attempt->campaign_id));
        Log::info('auto_dial.machine', ['organization' => $organization, 'attempt' => (int) $attempt->id]);
    }

    /**
     * What AMD decided on a call, for the AMD screen while it is being tested: UserEvent(AmdResult,Kind: auto|manual,Org: <id> or Queue: org<N>support,
     * Campaign: <id>,Number: <digits>,Status: HUMAN|MACHINE,Cause: ...). Only the last four digits of the number are kept.
     *
     * @param array<string, string> $event
     */
    private function amdResult(array $event): void
    {
        $kind = (string) ($event['Kind'] ?? '');
        $status = strtoupper((string) ($event['Status'] ?? ''));
        $organization = preg_match('/^org([1-9][0-9]*)(?:support|a[1-9][0-9]*)$/D', (string) ($event['Queue'] ?? ''), $match) === 1 ? (int) $match[1] : (int) ($event['Org'] ?? 0);
        if (! in_array($kind, ['auto', 'manual'], true) || ! in_array($status, ['HUMAN', 'MACHINE', 'UNSURE'], true) || $organization < 1 || ! DB::table('organizations')->where('id', $organization)->exists()) {
            return;
        }
        $digits = preg_replace('/\D/', '', (string) ($event['Number'] ?? '')) ?? '';
        $campaign = (int) ($event['Campaign'] ?? 0);
        if ($campaign < 1 && $kind === 'auto' && strlen($digits) >= 7) {
            $campaign = (int) DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereRaw('right(number, 10) = ?', [substr($digits, -10)])->orderByDesc('id')->value('campaign_id');
        }
        DB::table('amd_results')->insert(['organization_id' => $organization, 'campaign_id' => $campaign > 0 ? $campaign : null, 'kind' => $kind, 'status' => $status,
            'cause' => substr(preg_replace('/[^A-Za-z0-9_ -]/', '', (string) ($event['Cause'] ?? '')) ?? '', 0, 40) ?: null, 'number_tail' => $digits !== '' ? substr($digits, -4) : null, 'created_at' => now()]);
    }

    /** The call server heard the customer's side of a call (ChannelTalkingStart/Stop on the carrier channel). Nothing but the time is kept. */
    private function customerHeard(array $event): void
    {
        $name = $this->channel((string) ($event['Channel'] ?? ''));
        $linked = (string) ($event['Linkedid'] ?? '');
        if ($name === null || ! $this->isTrunk($name) || $linked === '') {
            return;
        }
        Cache::put('dead_air.spoke.'.$linked, time(), 14400);
        Cache::put('dead_air.heard', time(), 86400);
    }

    /**
     * Dead air: a call with an agent (or bot) and the customer both connected, where the customer has not been heard since the call
     * connected. The agent's row turns black after dead_air_show_seconds and the customer's channel is hung up after dead_air_hangup_seconds.
     * Only calls the dialplan armed are judged, and only while the call server is known to report talking at all, so a missing
     * permission or dialplan never hangs up a call.
     */
    public function deadAirSweep(): void
    {
        $show = (int) config('dialer.dead_air_show_seconds');
        $hangup = (int) config('dialer.dead_air_hangup_seconds');
        if ($show <= 0 || (int) Cache::get('dead_air.heard', 0) < time() - 86400) {
            return;
        }
        foreach (DB::table('call_records')->where('state', 'active')->where('started_at', '>=', now()->subHours(3))->get(['id', 'organization_id', 'correlation_id', 'dead_air_at']) as $call) {
            $linked = (string) $call->correlation_id;
            if (! Cache::has('dead_air.watch.'.$linked)) {
                continue;
            }
            // The call server marks answered_at on the leg that was dialed: the customer's trunk leg on a call the agent placed, the agent's leg
            // on a call that came in or was queued. Either way the call is connected from the latest answer, and needs two open legs.
            $open = DB::table('call_legs')->where('call_id', $call->id)->whereNull('ended_at')->get(['leg_ref', 'answered_at', 'started_at']);
            $customer = $open->first(fn (object $leg): bool => ($peer = $this->channel((string) $leg->leg_ref)) !== null && $this->isTrunk($peer));
            $answered = $open->filter(fn (object $leg): bool => $leg->answered_at !== null);
            if ($customer === null || $open->count() < 2 || $answered->isEmpty()) {
                continue;
            }
            $since = $answered->map(fn (object $leg): int => Carbon::parse($leg->answered_at)->timestamp)->max();
            $silent = time() - $since;
            // Once the customer has said anything since they answered (even a "hello" before the agent connected), the call is never dead air.
            $dead = $silent >= $show && (int) Cache::get('dead_air.spoke.'.$linked, 0) < Carbon::parse($customer->answered_at ?? $customer->started_at)->timestamp - 1;
            if ($dead && $call->dead_air_at === null) {
                DB::table('call_records')->where('id', $call->id)->update(['dead_air_at' => now()]);
                Log::info('call.dead_air', ['organization' => (int) $call->organization_id, 'call' => (int) $call->id, 'silent_seconds' => $silent]);
                $this->touchById((int) $call->id);
            } elseif (! $dead && $call->dead_air_at !== null) {
                DB::table('call_records')->where('id', $call->id)->update(['dead_air_at' => null]);
                $this->touchById((int) $call->id);
            }
            if ($dead && $hangup > 0 && $silent >= $hangup && $this->provider !== null && ! Cache::has('dead_air.hung.'.$linked)) {
                Cache::put('dead_air.hung.'.$linked, true, 600);
                try {
                    $this->provider->perform((int) $call->organization_id, 'queue-hangup', ['channel' => (string) $customer->leg_ref]);
                    Log::info('call.dead_air_hangup', ['organization' => (int) $call->organization_id, 'call' => (int) $call->id]);
                } catch (\Throwable $failure) {
                    Log::warning('call.dead_air_hangup_failed', ['reason' => class_basename($failure)]);
                }
            }
        }
    }

    /** Closes calls that were never reported as finished, for example when the listener was stopped mid-call. */
    public function closeStale(int $seconds = 7200): void
    {
        $limit = now()->subSeconds($seconds);
        DB::table('call_legs')->whereNull('ended_at')->whereIn('call_id', DB::table('call_records')->where('last_event_at', '<', $limit)->where('state', 'active')->select('id'))
            ->update(['ended_at' => now(), 'state' => 'completed']);
        DB::table('call_records')->where('state', 'active')->where('last_event_at', '<', $limit)->update(['state' => 'completed', 'ended_at' => now()]);
    }

    /**
     * A caller who enters the workspace queue is a waiting call, even before an agent is rung. Only the workspace's own
     * queues (org<N>support, the campaign queues org<N>c<id> and the in-groups org<N>i<id>) are followed, and the customer number is kept so the agents' Queue list can show it masked.
     *
     * @param array<string, string> $event
     */
    private function queueJoin(array $event): void
    {
        $linked = (string) ($event['Linkedid'] ?? '');
        $channel = (string) ($event['Channel'] ?? '');
        if (preg_match('/^org([1-9][0-9]*)(?:support|in|c[1-9][0-9]*|a[1-9][0-9]*|i[1-9][0-9]*)$/D', (string) ($event['Queue'] ?? ''), $match) !== 1 || $linked === '' || $this->channel($channel) === null) {
            return;
        }
        $organization = (int) $match[1];
        if (! DB::table('organizations')->where('id', $organization)->exists()) {
            return;
        }
        $call = $this->record($organization, $linked, 'inbound');
        $digits = preg_replace('/\D/', '', (string) ($event['CallerIDNum'] ?? '')) ?? '';
        DB::table('call_records')->where('id', $call)->update(['queue_code' => $match[0], 'customer_number' => $digits !== '' ? substr($digits, 0, 16) : null]);
        if ($digits !== '') {   // the customer picked up: the dialer stops counting this call as still ringing, so the next number can go out at once
            $answered = DB::table('auto_dial_attempts')->where('organization_id', $organization)->where('outcome', 'placed')->whereRaw('right(number, 10) = ?', [substr($digits, -10)]);
            $leads = (clone $answered)->pluck('lead_record_id')->map(fn ($id): int => (int) $id)->all();
            $answered->update(['outcome' => 'answered']);
            // The lead is on a call (VICIdial's INCALL) until the agent's disposition, or DROP if nobody takes it.
            LeadDialState::set($leads, 'INCALL');
            // The call holds one of its campaign's lines until this customer's line hangs up (a bot's hand-over keeps the same line).
            $attempt = DB::table('auto_dial_attempts')->where('organization_id', $organization)->where('outcome', 'answered')->whereNull('ended_at')
                ->whereRaw('right(number, 10) = ?', [substr($digits, -10)])->where('created_at', '>', now()->subMinutes(10))->orderByDesc('id')->value('id');
            if ($attempt !== null) {
                $this->holdsLine($channel, (int) $attempt);
                // A customer the bot had answered who now waits for an agent: the bot handed the call over.
                DB::table('auto_dial_attempts')->where('id', $attempt)->whereNotNull('bot_answered_at')->whereNull('handed_over_at')->update(['handed_over_at' => now()]);
            }
        }
        $this->leg($call, $channel, false);
        $this->touch($organization, $call);
    }

    /** @param array<string, string> $event */
    private function dialBegin(array $event): void
    {
        $from = $this->channel($event['Channel'] ?? '');
        $to = $this->channel($event['DestChannel'] ?? '');
        $linked = (string) ($event['Linkedid'] ?? '');
        if ($from === null || $to === null || $linked === '') {
            return;
        }
        $agent = $this->isTrunk($from) ? $to : $from;
        $organization = $this->owner($agent);
        if ($organization === null) {
            return;
        }
        $call = $this->record($organization, $linked, $this->isTrunk($from) ? 'inbound' : 'outbound');
        $caller = preg_replace('/\D/', '', (string) ($event['CallerIDNum'] ?? '')) ?? '';
        if ($this->isTrunk($from) && $caller !== '') {
            DB::table('call_records')->where('id', $call)->whereNull('customer_number')->update(['customer_number' => substr($caller, 0, 16)]);
        }
        if (! $this->isTrunk($from) && ($dialed = $this->dialedNumber($event)) !== '') {
            // An outbound call keeps the number the agent dialed as its customer number, like an inbound call keeps the caller's.
            DB::table('call_records')->where('id', $call)->whereNull('customer_number')->update(['customer_number' => $dialed]);
        }
        $this->leg($call, $event['Channel'], false);
        $this->leg($call, $event['DestChannel'], false);
        $this->touch($organization, $call);
    }

    /** The number dialed on an outbound call: the dialed extension, or the dial string without the carrier prefix. Short internal numbers are not customers. */
    private function dialedNumber(array $event): string
    {
        $digits = preg_replace('/\D/', '', (string) ($event['Exten'] ?? '')) ?? '';
        if (strlen($digits) < 7) {
            $string = (string) ($event['DialString'] ?? '');
            $string = basename(explode('@', $string)[0]);
            $digits = preg_replace('/\D/', '', $string) ?? '';
            foreach (array_unique([\App\Modules\Carriers\TechPrefix::carrier(), \App\Modules\Carriers\TechPrefix::DEFAULT]) as $prefix) {
                if (str_starts_with($digits, $prefix) && strlen($digits) >= strlen($prefix) + 7) {
                    $digits = substr($digits, strlen($prefix));
                    break;
                }
            }
        }

        return strlen($digits) >= 7 ? substr($digits, 0, 16) : '';
    }

    /**
     * The far end's progress while it is being dialed: RINGING (a 180) or PROGRESS (a 183 with early media). The first of
     * each is kept, so a failed call can say whether the customer's phone was ever reported ringing.
     *
     * @param array<string, string> $event
     */
    private function dialState(array $event): void
    {
        $column = match ($event['DialStatus'] ?? '') { 'RINGING' => 'ringing_at', 'PROGRESS' => 'progress_at', default => null };
        $dest = (string) ($event['DestChannel'] ?? '');
        if ($column === null || $dest === '') {
            return;
        }
        $leg = DB::table('call_legs')->where('leg_ref', $dest)->whereNull('ended_at')->orderByDesc('call_id')->first();
        if ($leg !== null) {
            DB::table('call_legs')->where('call_id', $leg->call_id)->where('leg_ref', $dest)->whereNull($column)->update([$column => now()]);
        }
    }

    /**
     * A hang-up asked for from outside the call server, by the endpoint of that channel (a BYE or CANCEL from the agent's
     * phone or from the carrier). The first leg that asks is the side that ended the call.
     *
     * @param array<string, string> $event
     */
    private function hangupRequest(array $event): void
    {
        $channel = (string) ($event['Channel'] ?? '');
        if ($this->channel($channel) === null) {
            return;
        }
        $leg = DB::table('call_legs')->where('leg_ref', $channel)->whereNull('ended_at')->orderByDesc('call_id')->first();
        if ($leg !== null) {
            DB::table('call_legs')->where('call_id', $leg->call_id)->where('leg_ref', $channel)->whereNull('hangup_requested_at')->update(['hangup_requested_at' => now()]);
        }
    }

    /** @param array<string, string> $event */
    private function dialEnd(array $event): void
    {
        $this->answeredByBot($event);
        $this->answeredByAgent($event);
        $dest = (string) ($event['DestChannel'] ?? '');
        $leg = DB::table('call_legs')->where('leg_ref', $dest)->whereNull('ended_at')->orderByDesc('call_id')->first();
        if ($leg === null) {
            return;
        }
        if (($status = substr((string) ($event['DialStatus'] ?? ''), 0, 16)) !== '') {
            DB::table('call_legs')->where('call_id', $leg->call_id)->where('leg_ref', $dest)->update(['dial_status' => $status]);
        }
        if (($event['DialStatus'] ?? '') === 'ANSWER') {
            DB::table('call_legs')->where('call_id', $leg->call_id)->where('leg_ref', $dest)->update(['answered_at' => now()]);
            $this->recording((int) $leg->call_id, (string) ($event['Channel'] ?? ''), $dest, (string) ($event['Linkedid'] ?? ''));
        } else {
            DB::table('call_legs')->where('call_id', $leg->call_id)->where('leg_ref', $dest)->update(['ended_at' => now(), 'state' => 'completed']);
        }
        $this->touchById((int) $leg->call_id);
    }

    /** @param array<string, string> $event */
    private function hangup(array $event): void
    {
        $channel = (string) ($event['Channel'] ?? '');
        if ($this->inGroupConsult($channel)) {
            // The in-group agent of a consult left (the Local channel that carried them into the room hung up).
            $this->conferenceChannelHungUp($channel);

            return;
        }
        if ($this->channel($channel) === null) {
            return;
        }
        $this->customerLeftWhileWaiting($channel);
        $this->conferenceChannelHungUp($channel);
        $this->lineHungUp($channel);
        // The hangup cause (Q.850) says why the leg ended: busy, no answer, rejected, no route, network failure and so on. A leg the
        // dial result already closed (not answered) still gets it.
        $cause = isset($event['Cause']) && ctype_digit((string) $event['Cause']) ? (int) $event['Cause'] : null;
        $last = DB::table('call_legs')->where('leg_ref', $channel)->orderByDesc('call_id')->first(['call_id', 'hangup_cause']);
        if ($last !== null && $last->hangup_cause === null && $cause !== null) {
            DB::table('call_legs')->where('call_id', $last->call_id)->where('leg_ref', $channel)
                ->update(['hangup_cause' => $cause, 'hangup_cause_text' => isset($event['Cause-txt']) ? mb_substr((string) $event['Cause-txt'], 0, 64) : null]);
        }
        $leg = DB::table('call_legs')->where('leg_ref', $channel)->whereNull('ended_at')->orderByDesc('call_id')->first();
        if ($leg === null) {
            return;
        }
        DB::table('call_legs')->where('call_id', $leg->call_id)->where('leg_ref', $channel)->update(['ended_at' => now(), 'state' => 'completed']);
        if (! DB::table('call_legs')->where('call_id', $leg->call_id)->whereNull('ended_at')->exists()) {
            DB::table('call_records')->where('id', $leg->call_id)->update(['state' => 'completed', 'ended_at' => now()]);
            $this->droppedFromQueue((int) $leg->call_id);
        }
        $this->touchById((int) $leg->call_id);
        $this->listFinishedRecording((int) $leg->call_id);
    }

    /**
     * The customer hung up while waiting on hold in the waiting room during a consult: the agent and the person being consulted
     * are alone in the consult room, so they are hung up too. (Moving the customer into the consult room when the transfer is
     * completed is not a hang-up: the customer then belongs to the consult room and this does nothing.)
     */
    private function customerLeftWhileWaiting(string $channel): void
    {
        $name = $this->channel($channel);
        if ($name === null || ! $this->isTrunk($name)) {
            return;
        }
        $room = Cache::pull('confroom:'.$channel);
        if (! is_string($room) || ! str_starts_with($room, 'w-')) {
            return;
        }
        $this->conference?->channels(array_values((array) Cache::get('confbridge:c-'.substr($room, 2), [])));
    }

    /**
     * An auto-dialed customer the campaign's voice bot took ([dialer-auto-bot] dials the bot once the customer picks up): the call
     * was answered, so the ring timer does not call it "no answer", and its lead is on a call (INCALL) until an agent's disposition.
     * The customer's channel carries their number as its caller ID (the dialplan sets it).
     *
     * @param array<string, string> $event
     */
    private function answeredByBot(array $event): void
    {
        $from = $this->channel((string) ($event['Channel'] ?? ''));
        $to = $this->channel((string) ($event['DestChannel'] ?? ''));
        if (($event['DialStatus'] ?? '') !== 'ANSWER' || $from !== \App\Modules\Provider\AsteriskCallProvider::TRUNK || $to === null || ! str_starts_with($to, 'trk-')) {
            return;
        }
        $digits = preg_replace('/\D/', '', (string) ($event['CallerIDNum'] ?? '')) ?? '';
        if (strlen($digits) < 7) {
            return;
        }
        // The ring timer may already have closed it as "no answer" when the customer picked up late.
        $attempt = DB::table('auto_dial_attempts')->whereIn('outcome', ['placed', 'no_answer'])->whereRaw('right(number, 10) = ?', [substr($digits, -10)])
            ->where('created_at', '>', now()->subMinutes(3))->orderByDesc('id')->first(['id', 'organization_id', 'lead_record_id', 'bot_id']);
        if ($attempt === null) {
            return;
        }
        // Which bot took it: the one the dialer sent the call to, else the bot calling from this endpoint's address.
        $bot = $attempt->bot_id ?? DB::table('voice_bots')->where('organization_id', $attempt->organization_id)
            ->where('ip', str_replace('-', '.', substr($to, 4)))->orderBy('id')->value('id');
        DB::table('auto_dial_attempts')->where('id', $attempt->id)->update(['outcome' => 'answered', 'bot_id' => $bot, 'bot_answered_at' => now()]);
        if ($attempt->lead_record_id !== null) {
            LeadDialState::set([(int) $attempt->lead_record_id], 'INCALL');
        }
        $this->holdsLine((string) ($event['Channel'] ?? ''), (int) $attempt->id);
    }

    /**
     * An agent's phone answered an auto-dialed customer from the queue: the call reached an agent. The queue call is the customer's
     * own channel, or for a bot's hand-over the bot's new call carrying the customer's number (the bot keeps the customer and joins
     * them to the agent itself); either way it is the bot's transfer that connected.
     *
     * @param array<string, string> $event
     */
    private function answeredByAgent(array $event): void
    {
        $from = $this->channel((string) ($event['Channel'] ?? ''));
        $to = $this->channel((string) ($event['DestChannel'] ?? ''));
        if (($event['DialStatus'] ?? '') !== 'ANSWER' || $from === null || ($from !== \App\Modules\Provider\AsteriskCallProvider::TRUNK && ! str_starts_with($from, 'trk-')) || $to === null || ! ctype_digit($to)) {
            return;
        }
        $digits = preg_replace('/\D/', '', (string) ($event['CallerIDNum'] ?? '')) ?? '';
        if (strlen($digits) < 7) {
            return;
        }
        $attempt = DB::table('auto_dial_attempts')->where('outcome', 'answered')->whereNull('agent_answered_at')->whereRaw('right(number, 10) = ?', [substr($digits, -10)])
            ->where('created_at', '>', now()->subMinutes(30))->orderByDesc('id')->value('id');
        if ($attempt !== null) {
            DB::table('auto_dial_attempts')->where('id', $attempt)->update(['agent_answered_at' => now(), 'agent_extension' => substr($to, 0, 8)]);
        }
    }

    /** The answered auto-dialed call on this customer channel; its hang-up ends the call (see lineHungUp). */
    private function holdsLine(string $channel, int $attempt): void
    {
        if ($this->channel($channel) !== null) {
            Cache::put('autodial.line.'.$channel, $attempt, 14400);
        }
    }

    /** The customer of an answered auto-dialed call hung up: the call no longer holds one of its campaign's lines. */
    private function lineHungUp(string $channel): void
    {
        $attempt = Cache::pull('autodial.line.'.$channel);
        if (is_int($attempt) || ctype_digit((string) $attempt)) {
            DB::table('auto_dial_attempts')->where('id', (int) $attempt)->whereNull('ended_at')->update(['ended_at' => now()]);
        }
    }

    /**
     * An auto-dialed customer who reached the queue and left it before any agent answered (they hung up, or the queue gave up): the
     * lead is DROP, VICIdial's "Agent Not Available". A lead an agent already gave a disposition keeps it.
     */
    private function droppedFromQueue(int $call): void
    {
        $record = DB::table('call_records')->where('id', $call)->first(['organization_id', 'direction', 'queue_code', 'customer_number']);
        if ($record === null || $record->direction !== 'inbound' || preg_match('/^org[1-9][0-9]*(?:support|a[1-9][0-9]*)$/D', (string) $record->queue_code) !== 1
            || DB::table('call_legs')->where('call_id', $call)->whereNotNull('answered_at')->where('leg_ref', 'like', 'PJSIP/%')->whereRaw("leg_ref !~ '^PJSIP/(connectivo|trk-)'")->exists()) {
            return;
        }
        $this->markDropped((int) $record->organization_id, preg_replace('/\D/', '', (string) $record->customer_number) ?? '');
    }

    /** The answered auto-dial attempt of this number (in the last 30 minutes) counts as dropped, and its lead becomes DROP. */
    private function markDropped(int $organization, string $digits): void
    {
        if (strlen($digits) < 7) {
            return;
        }
        $attempt = DB::table('auto_dial_attempts')->where('organization_id', $organization)->where('outcome', 'answered')->whereNull('dropped_at')
            ->whereRaw('right(number, 10) = ?', [substr($digits, -10)])->where('created_at', '>', now()->subMinutes(30))->orderByDesc('id')->first(['id', 'lead_record_id']);
        if ($attempt === null) {
            return;
        }
        // The drop rate (VICIdial's dropped percentage) counts this call.
        DB::table('auto_dial_attempts')->where('id', $attempt->id)->update(['dropped_at' => now()]);
        if ($attempt->lead_record_id !== null) {
            LeadDialState::set([(int) $attempt->lead_record_id], 'DROP', ['INCALL']);
        }
    }

    /** A call that never connected (ringing, no answer) still has the file the dialplan started at the beginning; list it too. */
    private function listFinishedRecording(int $call): void
    {
        $directory = (string) config('dialer.recordings.directory');
        $record = DB::table('call_records')->where('id', $call)->first(['organization_id', 'correlation_id']);
        if ($directory === '' || $record === null || preg_match('/^[0-9]+\.[0-9]+$/D', (string) $record->correlation_id) !== 1) {
            return;
        }
        $file = rtrim($directory, '/').'/rec-'.$record->correlation_id.'.wav';
        if (! is_file($file) || filesize($file) <= 44 || DB::table('recording_metadata')->where('organization_id', $record->organization_id)->where('call_id', $call)->exists()) {
            return;
        }
        DB::table('recording_metadata')->insert([
            'organization_id' => $record->organization_id, 'call_id' => $call, 'label' => 'Call recording', 'subject_ref' => 'call-'.$call,
            'storage_ref' => 'file:rec-'.$record->correlation_id.'.wav', 'retain_until' => now()->addDays((int) config('dialer.recordings.retention_days')),
        ]);
    }

    /** The dialplan records the carrier side of a connected call; this lists that file against the call. */
    private function recording(int $call, string $from, string $to, string $linked): void
    {
        $directory = (string) config('dialer.recordings.directory');
        $peer = fn (string $name): ?string => $this->channel($name);
        $trunk = array_filter([$peer($from), $peer($to)], fn (?string $name): bool => $name !== null && $this->isTrunk($name));
        if ($directory === '' || $trunk === [] || preg_match('/^[0-9]+\.[0-9]+$/D', $linked) !== 1) {
            return;
        }
        $organization = DB::table('call_records')->where('id', $call)->value('organization_id');
        if ($organization === null || DB::table('recording_metadata')->where('organization_id', $organization)->where('call_id', $call)->exists()) {
            return;
        }
        DB::table('recording_metadata')->insert([
            'organization_id' => $organization, 'call_id' => $call, 'label' => 'Call recording', 'subject_ref' => 'call-'.$call,
            'storage_ref' => 'file:rec-'.$linked.'.wav', 'retain_until' => now()->addDays((int) config('dialer.recordings.retention_days')),
        ]);
    }

    /** @param array<string, string> $event */
    private function room(array $event, bool $joined): void
    {
        $room = (string) ($event['Conference'] ?? '');
        $channel = (string) ($event['Channel'] ?? '');
        if (preg_match('/^[cw]-[0-9a-f]{6,16}$/D', $room) !== 1 || ($this->channel($channel) === null && ! $this->inGroupConsult($channel))) {
            return;
        }
        $members = array_values(array_diff((array) Cache::get('confbridge:'.$room, []), [$channel]));
        if ($joined) {
            $members[] = $channel;
        }
        Cache::put('confbridge:'.$room, $members, 7200);
        if ($joined && $this->isCustomer($channel)) {
            Cache::put('confroom:'.$channel, $room, 7200);
        }
        // Leaving a room is not a hang-up: the agent and the customer are also moved from one consult room to the next one
        // (a second consult), and cancelling a consult takes the consulted person out. Only a channel that really hangs up
        // decides what happens to the others (see conferenceChannelHungUp). Remember where the channel last was.
        if ($joined) {
            Cache::forget('confleft:'.$channel);
        } else {
            Cache::put('confleft:'.$channel, $room, 600);
        }
    }

    /**
     * A channel that was in a transfer consult room has hung up (a Hangup event follows its ConfbridgeLeave; a move to another
     * room has none). If it was the customer (a carrier leg), whoever is still in the room is on an empty call and is hung up. If it
     * was the agent or the person transferred to and only the customer is left, the customer is hung up as well. When the agent and
     * the person consulted are both there with the customer, nobody is hung up.
     */
    private function conferenceChannelHungUp(string $channel): void
    {
        $room = Cache::pull('confleft:'.$channel);
        if (! is_string($room) || ! str_starts_with($room, 'c-')) {
            return;
        }
        $members = array_values(array_diff((array) Cache::get('confbridge:'.$room, []), [$channel]));
        $trunk = $this->isCustomer($channel);
        if ($trunk && $members !== []) {
            $this->conference?->channels($members);
        } elseif (! $trunk && count($members) === 1 && $this->isCustomer($members[0])) {
            $this->conference?->channels($members);
        }
    }

    private function channel(string $name): ?string
    {
        return preg_match(self::CHANNEL, $name, $match) === 1 ? $match[1] : null;
    }

    /** The Local channel of an in-group consult in a consult room (see dialer-ingroup-consult). */
    private function inGroupConsult(string $channel): bool
    {
        return preg_match(\App\Modules\Provider\AsteriskCallProvider::INGROUP_CONSULT, $channel) === 1 && str_ends_with($channel, ';1');
    }

    /** A customer's channel (a carrier or trunk leg): never an agent's extension nor an in-group consult. */
    private function isCustomer(string $channel): bool
    {
        return $this->channel($channel) !== null && $this->isTrunk((string) $this->channel($channel));
    }

    private function isTrunk(string $peer): bool
    {
        return ! ctype_digit($peer) && ! str_starts_with($peer, 'sa-');
    }

    private function owner(string $extension): ?int
    {
        if (! array_key_exists($extension, $this->owners)) {
            // A workspace administrator's own browser line is named sa-<organization>-<user>-<number>.
            $this->owners[$extension] = preg_match('/^sa-([1-9][0-9]*)-[1-9][0-9]*-[0-9]+$/D', $extension, $match) === 1
                ? (int) $match[1]
                : ConfigurationRecord::where('kind', 'extension-profiles')->where('fields->number', $extension)->value('organization_id');
        }

        return $this->owners[$extension];
    }

    private function record(int $organization, string $linked, string $direction): int
    {
        $existing = DB::table('call_records')->where('organization_id', $organization)->where('correlation_id', $linked)->first();
        if ($existing !== null) {
            return (int) $existing->id;
        }

        return (int) DB::table('call_records')->insertGetId([
            'organization_id' => $organization, 'correlation_id' => $linked, 'state' => 'active', 'direction' => $direction,
            'started_at' => now(), 'last_event_at' => now(), 'leg_count' => 0, 'has_gaps' => false,
        ]);
    }

    private function leg(int $call, string $channel, bool $answered): void
    {
        DB::table('call_legs')->insertOrIgnore([
            'call_id' => $call, 'leg_ref' => $channel, 'state' => 'active', 'started_at' => now(), 'answered_at' => $answered ? now() : null,
        ]);
        DB::table('call_records')->where('id', $call)->update(['leg_count' => DB::table('call_legs')->where('call_id', $call)->count()]);
    }

    private function touchById(int $call): void
    {
        $organization = DB::table('call_records')->where('id', $call)->value('organization_id');
        if ($organization !== null) {
            $this->touch((int) $organization, $call);
        }
    }

    private function touch(int $organization, int $call): void
    {
        DB::table('call_records')->where('id', $call)->update(['last_event_at' => now()]);
        DB::afterCommit(fn () => event('calls.observations.changed', [$organization]));
        $this->stream->publish($organization, ['operation' => 'call-state', 'action_id' => null, 'call_id' => (string) $call, 'correlation_id' => null, 'at' => now()->utc()->toISOString()]);
    }
}
