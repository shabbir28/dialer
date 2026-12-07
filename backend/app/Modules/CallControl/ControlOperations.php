<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

/** The simulated call-control actions an API key may request. Each one is recorded; none reaches a provider. */
final class ControlOperations
{
    private const NUMBER = 'regex:/^(?:\+?[0-9*#]{1,24}|[A-Za-z0-9_.-]{1,64})$/D';

    /** @return array<string, array{path: string, scope: string, summary: string, rules: array<string, mixed>, target: string}> */
    public static function all(): array
    {
        $calls = static fn (string $path, string $summary, array $rules = [], string $scope = 'calls:actions'): array =>
            ['path' => 'calls/{call}/'.$path, 'scope' => $scope, 'summary' => $summary, 'rules' => $rules, 'target' => 'call'];
        $moxml = static fn (string $path, string $summary, array $rules = []): array =>
            $calls($path, $summary, $rules, 'moxml:control');
        $id = ['required', 'integer', 'min:1'];

        return [
            'hangup' => $calls('hangup', 'Hang up a call', ['cause' => ['sometimes', 'in:normal,busy,rejected']]),
            'hold' => $calls('hold', 'Put a call on hold'),
            'unhold' => $calls('unhold', 'Take a call off hold'),
            'park' => $calls('park', 'Park a call'),
            'unbridge' => $calls('unbridge', 'Split two bridged calls'),
            'unpark' => $calls('unpark', 'Retrieve a parked call'),
            'transfer' => $calls('transfer', 'Transfer a call to a number', ['destination' => ['required', 'string', self::NUMBER]]),
            'bridge' => $calls('bridge', 'Bridge a call to another call', ['with_call' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{1,120}$/D']]),
            'transfer-to-queue' => $calls('transfer-to-queue', 'Transfer a call to a queue', ['queue_id' => $id]),
            'transfer-to-agent' => $calls('transfer-to-agent', 'Transfer a call to an agent', ['agent_id' => $id]),
            'join-conference' => $calls('join-conference', 'Move a call into a conference room', ['conference_id' => $id]),
            'disposition' => $calls('disposition', 'Record the disposition of a call', [
                'disposition' => ['required', 'string', 'max:64'], 'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            ]),
            'start-recording' => $calls('start-recording', 'Start recording a call'),
            'stop-recording' => $calls('stop-recording', 'Stop recording a call'),
            'pause-recording' => $calls('pause-recording', 'Pause recording a call'),
            'resume-recording' => $calls('resume-recording', 'Resume recording a call'),
            'originate' => ['path' => 'calls/originate', 'scope' => 'calls:originate', 'summary' => 'Originate a call', 'target' => 'organization',
                'rules' => ['destination' => ['required', 'string', self::NUMBER], 'caller_id' => ['sometimes', 'nullable', 'string', self::NUMBER],
                    'campaign_id' => ['sometimes', 'integer', 'min:1']]],
            'click-to-call' => ['path' => 'click-to-call', 'scope' => 'calls:originate', 'summary' => 'Click to call', 'target' => 'organization',
                'rules' => ['agent_id' => $id, 'destination' => ['required', 'string', self::NUMBER], 'extension' => ['sometimes', 'string', 'regex:/^[0-9]{2,8}$/D']]],
            'dial' => $moxml('dial', 'MoXML Dial', ['number' => ['required', 'string', self::NUMBER], 'timeout' => ['sometimes', 'integer', 'between:5,120']]),
            'answer' => $moxml('answer', 'MoXML Answer'),
            'record' => $moxml('record', 'MoXML Record', ['max_seconds' => ['sometimes', 'integer', 'between:1,3600'], 'transcribe' => ['sometimes', 'boolean:strict']]),
            'play' => $moxml('play', 'MoXML Play Audio', ['audio_id' => $id]),
            'leave' => $moxml('leave', 'MoXML Leave'),
            'refer' => $moxml('refer', 'MoXML Refer', ['to' => ['required', 'string', self::NUMBER]]),
            'gather' => $moxml('gather', 'MoXML Gather', ['digits' => ['sometimes', 'integer', 'between:1,20'],
                'timeout' => ['sometimes', 'integer', 'between:1,60'], 'prompt' => ['sometimes', 'string', 'max:200']]),
            'say' => $moxml('say', 'MoXML Say', ['text' => ['required', 'string', 'max:500'], 'voice' => ['sometimes', 'in:female,male']]),
            'reject' => $moxml('reject', 'MoXML Reject', ['reason' => ['sometimes', 'in:busy,declined']]),
            'amd-verdict' => $calls('amd-verdict', 'Force the answering-machine verdict', ['verdict' => ['required', 'in:human,machine,unknown']]),
            'member-action' => ['path' => 'conferences/{record}/members/member-action', 'scope' => 'conferences:members',
                'summary' => 'Act on a conference member', 'target' => 'conference',
                'rules' => ['member' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{1,64}$/D'], 'action' => ['required', 'in:mute,unmute,kick']]],
            'kick-all' => ['path' => 'conferences/{record}/kick-all', 'scope' => 'conferences:members', 'summary' => 'Remove everyone from a conference room',
                'rules' => [], 'target' => 'conference'],
        ];
    }
}
