<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use App\Modules\CallControl\PhoneNumber;
use RuntimeException;
use Illuminate\Support\Str;

/**
 * Live adapter for click-to-call through a local Asterisk. Asterisk first rings the agent's extension; when the
 * agent answers, the dialplan context dials the destination through the carrier trunk. Every other operation is
 * still a simulation. The caller must already have passed the contact check; this class never decides eligibility.
 */
final class AsteriskCallProvider implements CallProvider
{
    public function __construct(private readonly AsteriskManager $manager, private readonly MockCallProvider $simulation, private readonly string $context) {}

    public function supports(string $operation): bool
    {
        return in_array($operation, ['click-to-call', 'auto-dial', 'transfer', 'transfer-out', 'warm-start', 'warm-merge', 'warm-cancel', 'queue-transfer', 'bot-transfer', 'queue-hangup', 'recording', 'monitor'], true);
    }

    public function perform(int $organizationId, string $operation, array $parameters): array
    {
        if (! $this->supports($operation)) {
            return $this->simulation->perform($organizationId, $operation, $parameters);
        }
        if ($operation === 'auto-dial') {
            return $this->autoDial($organizationId, $parameters);
        }
        if ($operation !== 'click-to-call') {
            return $this->control($operation, $parameters);
        }
        $extension = (string) ($parameters['extension'] ?? '');
        $destination = PhoneNumber::digits((string) ($parameters['destination'] ?? ''));
        if (! preg_match('/^[0-9]{2,8}$/D', $extension) || ! preg_match('/^[0-9]{7,15}$/D', $destination)) {
            throw new RuntimeException('Click-to-call needs a numeric extension and destination.');
        }
        $endpoint = $parameters['browser_endpoint'] ?? $extension;
        if ($endpoint !== $extension && !preg_match("/^sa-{$organizationId}-[1-9][0-9]*-{$extension}$/D", $endpoint)) {
            throw new RuntimeException('Invalid browser endpoint.');
        }
        $actionId = 'dialer-'.Str::uuid();
        $response = $this->manager->action('Originate', [
            'Channel' => 'PJSIP/'.$endpoint,
            'Context' => $this->context,
            'Exten' => $destination,
            'Priority' => '1',
            'CallerID' => 'Dialer <'.$destination.'>',
            'Variable' => 'DIALER_CID='.preg_replace('/\D/', '', (string) ($parameters['caller_id'] ?? '')).',TECH_PREFIX='.\App\Modules\Carriers\TechPrefix::carrier(),
            'Timeout' => '30000',
            'Async' => 'true',
            'ActionID' => $actionId,
        ]);
        if (($response['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('The call server did not accept the call.');
        }

        return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => $actionId];
    }

    /**
     * Dials a customer through the carrier trunk and, once they answer, puts them in the workspace queue (context dialer-auto), or in
     * the campaign's own queue (org<N>a<campaign>) when the application names it. No agent extension rings first: the queue rings
     * the agent who has waited longest.
     *
     * @param array<string, mixed> $parameters
     * @return array{mode: string, dispatched: bool, provider_ref: string}
     */
    private function autoDial(int $organizationId, array $parameters): array
    {
        $destination = PhoneNumber::digits((string) ($parameters['destination'] ?? ''));
        if (! preg_match('/^[0-9]{7,15}$/D', $destination)) {
            throw new RuntimeException('Auto dial needs a numeric destination.');
        }
        $actionId = 'dialer-'.Str::uuid();
        // A campaign with an active bot (with its DID) hands the answered customer to the bot first; the bot hands the call to an agent.
        $botDid = PhoneNumber::digits((string) ($parameters['bot_did'] ?? ''));
        $botEndpoint = (string) ($parameters['bot_endpoint'] ?? '');
        // Only this workspace's own queues: its campaign queue (org<N>a<id>) or, by default, the workspace queue.
        $queue = (string) ($parameters['queue'] ?? '');
        if ($queue === '' || preg_match('/^org'.$organizationId.'a[1-9][0-9]{0,9}$/D', $queue) !== 1) {
            $queue = 'org'.$organizationId.'support';
        }
        if ($botDid !== '' && (! preg_match('/^[0-9]{3,15}$/D', $botDid) || ! preg_match('/^trk-[0-9]{1,3}(-[0-9]{1,3}){3}$/D', $botEndpoint))) {
            throw new RuntimeException('The bot number or address is not valid.');
        }
        $response = $this->manager->action('Originate', [
            'Channel' => 'PJSIP/'.\App\Modules\Carriers\TechPrefix::carrier().$destination.'@connectivo',
            'Context' => $botDid === '' ? 'dialer-auto' : 'dialer-auto-bot',
            // The campaign's Drop Call Seconds and Drop Action go with the call too (see dialer-autowait).
            'Exten' => $botDid === '' ? $queue : 's',
            'Priority' => '1',
            'CallerID' => preg_replace('/\D/', '', (string) ($parameters['caller_id'] ?? '')) ?: '4425293660',
            // AUTO_QUEUE stays on the customer's channel: a bot that hands the customer over (SIP REFER) sends them to this queue.
            'Variable' => 'AUTO_DEST='.$destination.',AUTO_QUEUE='.$queue.($botDid === '' ? (($parameters['amd'] ?? false) === true ? ',AMD_ON=1'.$this->amdVariables($organizationId, $parameters, $queue) : '') : ',BOT_DID='.$botDid.',BOT_ENDPOINT='.$botEndpoint.',BOT_QUEUE='.$queue)
                .$this->dropVariables($organizationId, $parameters, $queue),
            'Timeout' => (string) (max(10, min(90, (int) ($parameters['ring_seconds'] ?? 37))) * 1000),
            'Async' => 'true',
            'ActionID' => $actionId,
        ]);
        if (($response['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('The call server did not accept the call.');
        }

        return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => $actionId];
    }

    /**
     * DROP_SECONDS (how long the answered customer waits in the queue), DROP_ACTION (HANGUP, AUDIO or IN_GROUP), DROP_AUDIO (the file
     * played, its path without extension) and DROP_QUEUE (another campaign queue of this workspace). Anything not valid is left out:
     * the dialplan then waits 120 seconds and hangs up, as before.
     *
     * @param array<string, mixed> $parameters
     */
    private function dropVariables(int $organizationId, array $parameters, string $queue): string
    {
        $seconds = $parameters['drop_seconds'] ?? null;
        if (! is_int($seconds) || $seconds < 1 || $seconds > 99) {
            return '';
        }
        $text = ',DROP_SECONDS='.$seconds;
        $action = (string) ($parameters['drop_action'] ?? 'HANGUP');
        $audio = (string) ($parameters['drop_audio'] ?? '');
        $other = (string) ($parameters['drop_queue'] ?? '');
        if ($action === 'AUDIO' && preg_match('#^/[A-Za-z0-9/_.-]{1,200}$#D', $audio) === 1 && ! str_contains($audio, '..')) {
            return $text.',DROP_ACTION=AUDIO,DROP_AUDIO='.$audio;
        }
        if ($action === 'IN_GROUP' && $other !== $queue && preg_match('/^org'.$organizationId.'a[1-9][0-9]{0,9}$/D', $other) === 1) {
            return $text.',DROP_ACTION=IN_GROUP,DROP_QUEUE='.$other;
        }

        return $text.',DROP_ACTION=HANGUP';
    }

    /**
     * What the dialplan does with a machine (AMD_ACTION) and with an unsure result (AMD_UNKNOWN; none: an agent takes it): HANGUP,
     * MESSAGE (AMD_AUDIO, after WaitForSilence AMD_WFS "ms^times^seconds") or INGROUP (AMD_QUEUE, another campaign queue of this
     * workspace). Anything not valid is left out, and a machine is then hung up on as before.
     *
     * @param array<string, mixed> $parameters
     */
    private function amdVariables(int $organizationId, array $parameters, string $queue): string
    {
        $audio = (string) ($parameters['amd_audio'] ?? '');
        $other = (string) ($parameters['amd_queue'] ?? '');
        $audioOk = preg_match('#^/[A-Za-z0-9/_.-]{1,200}$#D', $audio) === 1 && ! str_contains($audio, '..');
        $queueOk = $other !== $queue && preg_match('/^org'.$organizationId.'a[1-9][0-9]{0,9}$/D', $other) === 1;
        $valid = fn (string $action): bool => $action === 'HANGUP' || ($action === 'MESSAGE' && $audioOk) || ($action === 'INGROUP' && $queueOk);
        $text = '';
        foreach (['amd_action' => 'AMD_ACTION', 'amd_unknown' => 'AMD_UNKNOWN'] as $key => $variable) {
            $action = (string) ($parameters[$key] ?? '');
            if ($valid($action)) {
                $text .= ','.$variable.'='.$action;
            }
        }
        if ($audioOk && str_contains($text, '=MESSAGE')) {
            $text .= ',AMD_AUDIO='.$audio;
            $wait = (string) ($parameters['amd_wfs'] ?? '');
            if (preg_match('/^[0-9]{3,5}\^[0-9]{1,2}\^[0-9]{1,2}$/D', $wait) === 1) {
                $text .= ',AMD_WFS='.$wait;
            }
        }
        if ($queueOk && str_contains($text, '=INGROUP')) {
            $text .= ',AMD_QUEUE='.$other;
        }

        return $text;
    }

    /** Whether the call server knows this PJSIP endpoint (a trunk or bot address that has been let in). */
    public function endpointExists(string $endpoint): bool
    {
        if (! preg_match('/^trk-[0-9]{1,3}(-[0-9]{1,3}){3}$/D', $endpoint)) {
            return false;
        }
        try {
            return ($this->manager->action('PJSIPShowEndpoint', ['Endpoint' => $endpoint])['Response'] ?? '') === 'Success';
        } catch (RuntimeException) {
            return false;
        }
    }

    /** Pauses or resumes one extension in the workspace queue so a paused agent is not rung. */
    public function pauseMember(int $organizationId, string $extension, bool $paused): void
    {
        if (! preg_match('/^[0-9]{2,8}$/D', $extension)) {
            return;
        }
        $this->manager->action('QueuePause', ['Interface' => 'PJSIP/'.$extension, 'Paused' => $paused ? 'true' : 'false', 'Reason' => 'dialer']);
    }

    /** Pauses or resumes one extension in one in-group queue of this workspace only (org<N>i<id>). */
    public function pauseInQueue(int $organizationId, string $queue, string $extension, bool $paused): void
    {
        if (! preg_match('/^[0-9]{2,8}$/D', $extension) || preg_match('/^org'.$organizationId.'i[1-9][0-9]{0,9}$/D', $queue) !== 1) {
            return;
        }
        $this->manager->action('QueuePause', ['Interface' => 'PJSIP/'.$extension, 'Queue' => $queue, 'Paused' => $paused ? 'true' : 'false', 'Reason' => 'dialer']);
    }

    /** Sets one extension's penalty in one campaign queue of this workspace (Next Agent Call: the lowest penalty rings first). */
    public function memberPenalty(int $organizationId, string $queue, string $extension, int $penalty): void
    {
        if (! preg_match('/^[0-9]{2,8}$/D', $extension) || preg_match('/^org'.$organizationId.'a[1-9][0-9]{0,9}$/D', $queue) !== 1 || $penalty < 0 || $penalty > 1000) {
            return;
        }
        $this->manager->action('QueuePenalty', ['Interface' => 'PJSIP/'.$extension, 'Penalty' => (string) $penalty, 'Queue' => $queue]);
    }

    /** The carrier trunk endpoint; its calls dial the tech prefix (default 11256, see TechPrefix) before the number (see [dialer-out] in infrastructure/asterisk). */
    public const TRUNK = 'connectivo';

    private const CHANNEL = '/^PJSIP\/[A-Za-z0-9_-]+-[0-9a-f]{8}$/D';
    private const ROOM = '/^[cw]-[0-9a-f]{6,16}$/D';
    /** The Local channel of an in-group consult (dialer-ingroup-consult), named after its queue and its consult room. */
    public const INGROUP_CONSULT = '/^Local\/org[0-9]{1,9}i[1-9][0-9]{0,9}-c-[0-9a-f]{6,16}@dialer-ingroup-consult-[0-9a-f]{8};[12]$/D';

    /**
     * Call-control operations on channels that the dialer already tracks. Every channel, room, extension and queue
     * is validated against a strict pattern before it reaches the call server.
     *
     * @param array<string, mixed> $parameters
     * @return array{mode: string, dispatched: bool, provider_ref: string}
     */
    private function control(string $operation, array $parameters): array
    {
        $channel = (string) ($parameters['channel'] ?? '');
        $extension = (string) ($parameters['extension'] ?? '');
        $room = (string) ($parameters['room'] ?? '');
        $valid = fn (string $value): bool => preg_match(self::CHANNEL, $value) === 1;
        $fail = fn () => throw new RuntimeException('The call server did not accept the request.');
        switch ($operation) {
            case 'transfer':
                if (! $valid($channel) || ! preg_match('/^[0-9]{2,8}$/D', $extension)) {
                    throw new RuntimeException('A transfer needs a call channel and a numeric extension.');
                }
                // The person who gets the call sees the customer's number: it is set on the customer's channel before the call moves.
                $this->showCustomer($channel, (string) ($parameters['customer_number'] ?? ''));
                $this->ok($this->manager->action('Redirect', ['Channel' => $channel, 'Context' => 'dialer-agent', 'Exten' => $extension, 'Priority' => '1']));
                break;
            case 'transfer-out':
                // The customer leaves the agent and the trunk rings the outside number ([dialer-xfer-out]), showing the caller id in XFER_CID.
                $destination = (string) ($parameters['destination'] ?? '');
                $callerId = (string) ($parameters['caller_id'] ?? '');
                if (! $valid($channel) || ! preg_match('/^[0-9]{7,20}$/D', $destination) || ! preg_match('/^[0-9]{0,15}$/D', $callerId)) {
                    throw new RuntimeException('A transfer to an outside number needs a call channel and a numeric number.');
                }
                if ($callerId !== '') {
                    $this->ok($this->manager->action('Setvar', ['Channel' => $channel, 'Variable' => 'XFER_CID', 'Value' => $callerId]));
                }
                $this->ok($this->manager->action('Setvar', ['Channel' => $channel, 'Variable' => 'TECH_PREFIX', 'Value' => \App\Modules\Carriers\TechPrefix::carrier()]));
                $this->ok($this->manager->action('Redirect', ['Channel' => $channel, 'Context' => 'dialer-xfer-out', 'Exten' => $destination, 'Priority' => '1']));
                break;
            case 'monitor':
                // The supervisor's own phone rings first; once it is answered the call server spies on the agent's call, quietly (nobody hears the supervisor).
                $endpoint = (string) ($parameters['endpoint'] ?? '');
                if (! $valid($channel) || ! preg_match('/^[A-Za-z0-9_-]{2,60}$/D', $endpoint)) {
                    throw new RuntimeException('Listening needs the agent\'s call channel and the supervisor\'s phone.');
                }
                $name = preg_replace('/[^A-Za-z0-9 ._-]/', '', (string) ($parameters['agent_name'] ?? 'agent')) ?: 'agent';
                $this->ok($this->manager->action('Originate', ['Channel' => 'PJSIP/'.$endpoint, 'Application' => 'ChanSpy', 'Data' => $channel.',qE',
                    'CallerID' => 'Listening: '.substr($name, 0, 30).' <0000>', 'Timeout' => '30000', 'Async' => 'true', 'ActionID' => 'dialer-'.Str::uuid()]));
                break;
            case 'queue-hangup':
                if (! $valid($channel)) {
                    throw new RuntimeException('A hangup needs a call channel.');
                }
                $this->ok($this->manager->action('Hangup', ['Channel' => $channel, 'Cause' => '16']));
                break;
            case 'queue-transfer':
                $queue = (string) ($parameters['queue'] ?? '');
                if ($valid($channel) && preg_match('/^org([0-9]{1,9})i[1-9][0-9]{0,9}$/D', $queue, $in) === 1) {
                    // An in-group (LOCAL CLOSER): the customer waits there for the in-group's Drop Call Seconds, then gets its Drop Action
                    // (dialer-ingroup runs dialer-autowait). Its drop settings replace any the call carried from its campaign.
                    $seconds = $parameters['drop_seconds'] ?? null;
                    $drop = (string) ($parameters['drop_queue'] ?? '');
                    $action = ($parameters['drop_action'] ?? '') === 'IN_GROUP' && $drop !== $queue && preg_match('/^org'.$in[1].'i[1-9][0-9]{0,9}$/D', $drop) === 1 ? 'IN_GROUP' : 'HANGUP';
                    if (! is_int($seconds) || $seconds < 1 || $seconds > 3600) {
                        throw new RuntimeException('An in-group transfer needs its drop seconds.');
                    }
                    foreach (['DROP_SECONDS' => (string) $seconds, 'DROP_ACTION' => $action, 'DROP_AUDIO' => '', 'DROP_QUEUE' => $action === 'IN_GROUP' ? $drop : ''] as $variable => $value) {
                        $this->ok($this->manager->action('Setvar', ['Channel' => $channel, 'Variable' => $variable, 'Value' => $value]));
                    }
                    $this->ok($this->manager->action('Redirect', ['Channel' => $channel, 'Context' => 'dialer-ingroup', 'Exten' => $queue, 'Priority' => '1']));
                    break;
                }
                if (! $valid($channel) || ! preg_match('/^org[0-9]{1,9}(?:support|a[1-9][0-9]{0,9})$/D', $queue)) {
                    throw new RuntimeException('A queue transfer needs a call channel and a queue.');
                }
                $this->ok($this->manager->action('Redirect', ['Channel' => $channel, 'Context' => 'dialer-queue', 'Exten' => $queue, 'Priority' => '1']));
                break;
            case 'bot-transfer':
                // The customer of an outbound call leaves the agent and goes to the campaign's bot; the bot hands the customer back through the hand-over.
                $did = PhoneNumber::digits((string) ($parameters['bot_did'] ?? ''));
                $endpoint = (string) ($parameters['bot_endpoint'] ?? '');
                if (! $valid($channel) || ! preg_match('/^[0-9]{3,15}$/D', $did) || ! preg_match('/^trk-[0-9]{1,3}(-[0-9]{1,3}){3}$/D', $endpoint)) {
                    throw new RuntimeException('A bot transfer needs a call channel and the bot\'s number and address.');
                }
                $this->ok($this->manager->action('Setvar', ['Channel' => $channel, 'Variable' => 'BOT_DID', 'Value' => $did]));
                $this->ok($this->manager->action('Setvar', ['Channel' => $channel, 'Variable' => 'BOT_ENDPOINT', 'Value' => $endpoint]));
                $this->ok($this->manager->action('Redirect', ['Channel' => $channel, 'Context' => 'dialer-bot-transfer', 'Exten' => 's', 'Priority' => '1']));
                break;
            case 'warm-start':
                // The agent and the customer leave their call together and both go into the consult room: the customer stays on the line (no hold, no music) and hears and speaks with the consulted person as soon as they join.
                $agent = (string) ($parameters['agent_channel'] ?? '');
                $destination = (string) ($parameters['destination'] ?? '');
                $callerId = (string) ($parameters['caller_id'] ?? '');
                $outside = $destination !== '';
                $inGroup = (string) ($parameters['queue'] ?? '');
                if ($inGroup !== '') {
                    // An in-group consult: the agent and the customer go into the room and keep talking; the in-group's first free agent
                    // is rung through its queue and joins the room on answering. No optimisation (/n): the room keeps this Local channel.
                    $wait = $parameters['wait_seconds'] ?? null;
                    if (! $valid($channel) || ! $valid($agent) || ! preg_match(self::ROOM, $room) || ! preg_match('/^org[0-9]{1,9}i[1-9][0-9]{0,9}$/D', $inGroup)
                        || ! is_int($wait) || $wait < 10 || $wait > 600) {
                        throw new RuntimeException('An in-group consult needs both call channels, a room, the in-group and how long it may wait.');
                    }
                    $this->ok($this->manager->action('Redirect', [
                        'Channel' => $agent, 'Context' => 'dialer-conf', 'Exten' => 'c-'.substr($room, 2), 'Priority' => '1',
                        'ExtraChannel' => $channel, 'ExtraContext' => 'dialer-conf', 'ExtraExten' => 'c-'.substr($room, 2), 'ExtraPriority' => '1',
                    ]));
                    $customer = preg_replace('/\D/', '', (string) ($parameters['customer_number'] ?? ''));
                    $this->ok($this->manager->action('Originate', [
                        'Channel' => 'Local/'.$inGroup.'-'.$room.'@dialer-ingroup-consult/n', 'Context' => 'dialer-conf', 'Exten' => 'c-'.substr($room, 2), 'Priority' => '1',
                        // The in-group's agent sees the customer's number.
                        'CallerID' => $customer !== '' && strlen($customer) >= 7 && strlen($customer) <= 15 ? 'Customer <'.$customer.'>' : 'Warm transfer <'.preg_replace('/\D/', '', (string) ($parameters['from'] ?? '')).'>',
                        'Timeout' => (string) ($wait * 1000), 'Async' => 'true', 'ActionID' => 'dialer-'.Str::uuid(),
                    ]));
                    break;
                }
                if (! $valid($channel) || ! $valid($agent) || ! preg_match(self::ROOM, $room)
                    || ! ($outside ? preg_match('/^[0-9]{7,20}$/D', $destination) && preg_match('/^[0-9]{0,15}$/D', $callerId) : preg_match('/^[0-9]{2,8}$/D', $extension))) {
                    throw new RuntimeException('A warm transfer needs both call channels, a room and an extension or outside number.');
                }
                $this->ok($this->manager->action('Redirect', [
                    'Channel' => $agent, 'Context' => 'dialer-conf', 'Exten' => 'c-'.substr($room, 2), 'Priority' => '1',
                    'ExtraChannel' => $channel, 'ExtraContext' => 'dialer-conf', 'ExtraExten' => 'c-'.substr($room, 2), 'ExtraPriority' => '1',
                ]));
                // The consulted person is rung into the consult room: an extension directly, an outside number through the trunk.
                $this->ok($this->manager->action('Originate', $outside ? [
                    'Channel' => 'PJSIP/'.\App\Modules\Carriers\TechPrefix::carrier().$destination.'@'.self::TRUNK, 'Context' => 'dialer-conf', 'Exten' => 'c-'.substr($room, 2), 'Priority' => '1',
                    'CallerID' => '<'.($callerId !== '' ? $callerId : '4425293660').'>', 'Timeout' => '45000', 'Async' => 'true',
                    'ActionID' => 'dialer-'.Str::uuid(),
                ] : [
                    'Channel' => 'PJSIP/'.$extension, 'Context' => 'dialer-conf', 'Exten' => 'c-'.substr($room, 2), 'Priority' => '1',
                    // The consulted extension sees the customer's number (the agent's own extension only when it is not known).
                    'CallerID' => ($customer = preg_replace('/\D/', '', (string) ($parameters['customer_number'] ?? ''))) !== '' && strlen($customer) >= 7 && strlen($customer) <= 15
                        ? 'Customer <'.$customer.'>'
                        : (($parameters['connect'] ?? '') === 'DIRECT' ? 'AutoDial' : 'Warm transfer').' <'.preg_replace('/\D/', '', (string) ($parameters['from'] ?? '')).'>', 'Timeout' => '30000', 'Async' => 'true',
                    'ActionID' => 'dialer-'.Str::uuid(),
                ]));
                break;
            case 'warm-merge':
            case 'warm-cancel':
                // The customer is already in the consult room (warm-start moved the agent and the customer in together), so
                // merging needs no move: the agent simply leaves and the customer stays with the consulted person. Moving
                // the customer into the room it is already in made its conference end at once and dropped the call.
                // Cancelling hangs up the consulted person; the agent and the customer stay together in the room.
                if (! $valid($channel) || ! preg_match(self::ROOM, $room)) {
                    throw new RuntimeException('A merge needs the customer channel and a room.');
                }
                if ($operation === 'warm-cancel' && ($valid((string) ($parameters['consult_channel'] ?? '')) || preg_match(self::INGROUP_CONSULT, (string) ($parameters['consult_channel'] ?? '')) === 1)) {
                    $this->manager->action('Hangup', ['Channel' => (string) $parameters['consult_channel']]);
                } elseif ($operation === 'warm-cancel' && preg_match('/^Local\/(org[0-9]{1,9}i[1-9][0-9]{0,9}-c-[0-9a-f]{6,16})@dialer-ingroup-consult-$/D', (string) ($parameters['consult_prefix'] ?? ''), $local) === 1) {
                    // An in-group consult still waiting in the queue: its Local channel (this room's only) is ended, so it leaves the queue.
                    $this->manager->action('Hangup', ['Channel' => '/^Local\\/'.$local[1].'@dialer-ingroup-consult-[0-9a-f]{8};[12]$/', 'Cause' => '16']);
                } elseif ($operation === 'warm-cancel' && preg_match('/^PJSIP\/([0-9]{2,8})-$/D', (string) ($parameters['consult_prefix'] ?? ''), $extension) === 1) {
                    // Still ringing: end the consulted extension's own channel so it stops ringing and cannot join the room later.
                    $this->manager->action('Hangup', ['Channel' => '/^PJSIP\\/'.$extension[1].'-[0-9a-f]{8}$/', 'Cause' => '16']);
                }
                break;
            case 'recording':
                if (! $valid($channel) || ! in_array($parameters['state'] ?? null, ['pause', 'resume'], true)) {
                    throw new RuntimeException('Recording control needs a call channel and pause or resume.');
                }
                $this->ok($this->manager->action('MixMonitorMute', ['Channel' => $channel, 'Direction' => 'both', 'State' => $parameters['state'] === 'pause' ? '1' : '0']));
                break;
            default:
                $fail();
        }

        return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => $operation.'-'.Str::uuid()];
    }

    /** Makes the customer's own number the caller id the next person sees; a number that is not usable leaves the channel as it is. */
    private function showCustomer(string $channel, string $number): void
    {
        $digits = PhoneNumber::digits($number);
        if (preg_match('/^[0-9]{7,15}$/D', $digits) !== 1) {
            return;
        }
        foreach (['CALLERID(num)', 'CALLERID(name)'] as $variable) {
            try {
                $this->manager->action('Setvar', ['Channel' => $channel, 'Variable' => $variable, 'Value' => $digits]);
            } catch (RuntimeException) {
                // The transfer itself still goes ahead.
            }
        }
    }

    /** @param array<string, string> $response */
    private function ok(array $response): void
    {
        if (($response['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('The call server did not accept the request.');
        }
    }
}
