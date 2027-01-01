<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the call server in step with the extension list. Every active extension gets its browser-phone endpoint, an
 * extension that has a DID (its caller ID) gets an inbound route, and every workspace gets a queue whose members are its
 * softphone extensions. So a number added through Add Extension rings that extension through the carrier trunk, and a
 * transfer to the queue reaches it, without anybody editing the call server by hand.
 */
final class ExtensionRouting
{
    public function __construct(
        private readonly WebRtcEndpoints $endpoints,
        private readonly string $routesFile,
        private readonly string $queuesFile = '',
        private readonly string $recordingsDirectory = '',
        private readonly string $voiceAgi = '',
    ) {}

    /** Never throws: a save must not fail because of the call server. */
    public function sync(): void
    {
        try {
            $rows = ConfigurationRecord::where('kind', 'extension-profiles')->where('fields->status', 'Active')->whereNotNull('fields->number')->orderBy('id')->get();
            $routes = [];
            $voice = $this->voiceRoutes();
            $assigned = $this->assignedRoutes();
            $members = [];
            // Super admins never get queue calls: the line a super admin uses is not a queue member.
            // Team leads are not part of the agent queues either.
            $superAdmins = DB::table('users')->whereIn('platform_role', ['admin', 'team_lead'])->pluck('id')->flip();
            $extensionOf = [];
            $ownerOf = [];
            $sharing = [];
            // Validators never take queue calls (auto-dialed customers or campaign lines): they get only calls to their own number and transfers.
            $validators = [];
            foreach ($rows->pluck('organization_id')->unique() as $organizationId) {
                $validators[(int) $organizationId] = array_flip(Validators::ids((int) $organizationId));
            }
            foreach ($rows as $row) {
                $number = (string) ($row->fields['number'] ?? '');
                $softphone = ($row->fields['softphone'] ?? '') === 'Yes';
                if ($softphone && $this->endpoints->supports($number)) {
                    $this->endpoints->ensure($number, $number);
                }
                if ($softphone && preg_match('/^[0-9]{2,8}$/D', $number) === 1 && ! isset($superAdmins[(int) ($row->fields['assigned_user_id'] ?? 0)])
                    && ! isset($validators[(int) $row->organization_id][(int) ($row->fields['assigned_user_id'] ?? 0)])) {
                    $members[(int) $row->organization_id][] = $number;
                    $extensionOf[(int) ($row->fields['assigned_user_id'] ?? 0)] = $number;
                    $ownerOf[$number] = [(int) $row->organization_id, (int) ($row->fields['assigned_user_id'] ?? 0)];
                }
                $did = $this->did((string) ($row->fields['caller_id'] ?? ''));
                if ($did !== null) {
                    $sharing[$did] = ($sharing[$did] ?? 0) + 1;
                }
                if ($did !== null && preg_match('/^[0-9]{2,8}$/D', $number) === 1) {
                    if (!isset($voice[$did]) && !isset($assigned[$did])) {
                        $routes[$did] ??= $number;
                    }
                }
            }
            [$queueDids, $campaignQueues] = $this->campaignRoutes($extensionOf);
            // A number that belongs to one person (assigned to their extension, or their own caller ID that nobody else uses) rings that person
            // first, even when the number is also listed on a campaign. Only a number shared by several extensions stays a campaign line.
            foreach (array_keys($queueDids) as $did) {
                if (isset($assigned[$did]) || (isset($routes[$did]) && ($sharing[$did] ?? 0) === 1)) {
                    unset($queueDids[$did]);
                }
            }
            // A call to an agent's number that the agent does not answer waits in the queue of the agent's own campaign only: never in
            // another campaign's queue. An agent without a campaign gets the "not available" message instead.
            $waiting = [];
            foreach ($ownerOf as $number => [$organization, $user]) {
                $queue = $this->campaignQueueOf($organization, $user);
                if ($queue !== null) {
                    $waiting[$number] = $queue;
                    $campaignQueues[$queue] ??= [];
                }
            }
            $this->write(array_diff_key($assigned, $voice) + $routes, $voice, $queueDids, $waiting);
            $this->writeQueues($members, $campaignQueues, $this->autoDialQueues($extensionOf), $this->inGroupQueues($extensionOf));
        } catch (Throwable) {
            Log::warning('extension_routing.sync_failed');
        }
    }

    /**
     * Numbers added to a campaign ring that campaign's agents only; inbound numbers ring the whole workspace queue.
     *
     * @param array<int, string> $extensionOf user id => softphone extension number
     * @return array{0: array<string, string>, 1: array<string, list<string>>} DID => queue name, and queue name => member extensions
     */
    private function campaignRoutes(array $extensionOf): array
    {
        $dids = [];
        $queues = [];
        foreach (DB::table('campaign_dids')->orderBy('id')->get() as $row) {
            if (preg_match('/^[0-9]{7,15}$/D', (string) $row->did) !== 1) {
                continue;
            }
            if ($row->scope === 'inbound') {
                $dids[$row->did] = 'org'.$row->organization_id.'in';
                continue;
            }
            $queue = 'org'.$row->organization_id.'c'.$row->campaign_id;
            $ids = DB::table('campaigns')->where('organization_id', $row->organization_id)->where(fn ($q) => $q->where('id', $row->campaign_id)->orWhere('parent_id', $row->campaign_id))->pluck('id')->all();
            $agents = DB::table('campaign_assignments')->where('organization_id', $row->organization_id)->whereIn('campaign_id', $ids)->pluck('user_id');
            $queues[$queue] = array_values(array_unique(array_filter($agents->map(fn ($id): ?string => $extensionOf[(int) $id] ?? null)->all())));
            $dids[$row->did] = $queue;
        }

        return [$dids, $queues];
    }

    /**
     * The auto dialer's queue of every whole campaign (org<N>a<campaign>): its members are the softphones of the people assigned to
     * the campaign or one of its groups. A campaign that follows VICIdial rules sends its answered calls here, so they ring its own
     * agents only. Super admins, team leads and validators are never members (see $extensionOf).
     *
     * @param array<int, string> $extensionOf user id => softphone extension number
     * @return array<string, array<string, int>> queue name => member extension => user id
     */
    private function autoDialQueues(array $extensionOf): array
    {
        $queues = [];
        $roots = DB::table('campaigns')->whereNull('archived_at')->whereNull('parent_id')->orderBy('id')->get(['id', 'organization_id']);
        foreach ($roots as $root) {
            $ids = DB::table('campaigns')->where('organization_id', $root->organization_id)->whereNull('archived_at')
                ->where(fn ($q) => $q->where('id', $root->id)->orWhere('parent_id', $root->id))->pluck('id')->all();
            $users = DB::table('campaign_assignments')->where('organization_id', $root->organization_id)->whereIn('campaign_id', $ids)->pluck('user_id');
            $members = [];
            foreach ($users as $id) {
                if (($extensionOf[(int) $id] ?? null) !== null) {
                    $members[$extensionOf[(int) $id]] = (int) $id;
                }
            }
            $queues[\App\Modules\Dialing\CampaignDialerSettings::queueName((int) $root->organization_id, (int) $root->id)] = $members;
        }

        return $queues;
    }

    /**
     * Every active in-group's queue (org<N>i<id>, see InGroupQueues): its strategy from the in-group's Next Agent Call, its music on
     * hold, and the softphones of the agents listed on the in-group, with a penalty from their in-group rank for the rank methods.
     *
     * @param array<int, string> $extensionOf user id => softphone extension number
     * @return array<string, array{strategy: string, music: string, members: array<string, int>}>
     */
    private function inGroupQueues(array $extensionOf): array
    {
        $queues = [];
        foreach (\App\Modules\Inbound\InGroupQueues::active() as $group) {
            $settings = \App\Modules\Inbound\InboundGroupSettings::resolve(json_decode((string) $group->settings, true) ?: []);
            $method = (string) $settings['next_agent_call'];
            $music = preg_match('/^[A-Za-z0-9_-]{1,50}$/D', (string) $settings['moh_context']) === 1 ? (string) $settings['moh_context'] : 'default';
            $queues[\App\Modules\Inbound\InGroupQueues::name((int) $group->organization_id, (int) $group->id)] = [
                'strategy' => \App\Modules\Inbound\InGroupQueues::strategy($method), 'music' => $music,
                'members' => \App\Modules\Inbound\InGroupQueues::penalties((int) $group->id, $method, $extensionOf),
            ];
        }

        return $queues;
    }

    /** The queue of the campaign this person works in (the top campaign when they sit in a user group), or null when they have none. */
    private function campaignQueueOf(int $organization, int $user): ?string
    {
        $campaign = DB::table('campaign_assignments as a')->join('campaigns as c', 'c.id', '=', 'a.campaign_id')
            ->where('a.organization_id', $organization)->where('a.user_id', $user)->whereNull('c.archived_at')->orderBy('a.campaign_id')
            ->first(['c.id', 'c.parent_id']);

        return $campaign === null ? null : 'org'.$organization.'c'.($campaign->parent_id ?? $campaign->id);
    }

    /**
     * Numbers that were assigned to an extension from the Numbers page ring that extension's softphone.
     *
     * @return array<string, string> national DID => extension number
     */
    private function assignedRoutes(): array
    {
        $found = [];
        foreach (ConfigurationRecord::where('kind', 'did-preferences')->where('fields->route_type', 'extension')->orderBy('id')->get() as $row) {
            if (($row->fields['active'] ?? true) === false || !is_int($row->fields['route_id'] ?? null)) {
                continue;
            }
            $destination = DB::table('inbound_destinations')->where('organization_id', $row->organization_id)->where('id', (int) $row->name)
                ->where('kind', 'did')->where('status', 'approved')->first(['code']);
            $extension = ConfigurationRecord::where('organization_id', $row->organization_id)->where('kind', 'extension-profiles')
                ->where('fields->status', 'Active')->find($row->fields['route_id']);
            $did = $destination === null ? null : $this->did(substr((string) $destination->code, 4));
            $number = (string) ($extension?->fields['number'] ?? '');
            if ($did !== null && preg_match('/^[0-9]{2,8}$/D', $number) === 1) {
                $found[$did] ??= $number;
            }
        }

        return $found;
    }

    /** @return array<string, true> National DIDs of approved, active numbers whose route is programmable voice. */
    private function voiceRoutes(): array
    {
        if ($this->voiceAgi === '') {
            return [];
        }
        $found = [];
        foreach (ConfigurationRecord::where('kind', 'did-preferences')->where('fields->route_type', 'webhook')->get() as $row) {
            if (($row->fields['active'] ?? true) === false || !isset($row->fields['voice_url'])) {
                continue;
            }
            $destination = DB::table('inbound_destinations')->where('organization_id', $row->organization_id)->where('id', (int) $row->name)
                ->where('kind', 'did')->where('status', 'approved')->first(['code']);
            $did = $destination === null ? null : $this->did(substr((string) $destination->code, 4));
            if ($did !== null) {
                $found[$did] = true;
            }
        }

        return $found;
    }

    /** The national form of a DID: digits only, without a leading + or 1 country code. */
    private function did(string $value): ?string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[0-9]{7,15}$/D', $digits) === 1 ? $digits : null;
    }

    /** @param array<string, string> $routes DID => extension number
     *  @param array<string, true> $voice DIDs that are handed to programmable voice
     *  @param array<string, string> $queueDids DID => queue name: the call waits in that queue for the agent free the longest
     *  @param array<string, string> $waiting extension number => queue its caller waits in when that extension is busy */
    private function write(array $routes, array $voice = [], array $queueDids = [], array $waiting = []): void
    {
        if ($this->routesFile === '') {
            return;
        }
        $text = "; Generated by the dialer from the extension list. Do not edit.\n";
        $record = $this->recordingsDirectory === '' ? '' : ' same => n,MixMonitor('.$this->recordingsDirectory.'/rec-${CHANNEL(linkedid)}.wav)'."\n";
        foreach ($queueDids as $did => $queue) {
            $text .= 'exten => '.$did.',1,NoOp(DID '.$did.' from ${CALLERID(num)} to queue '.$queue.')'."\n".$record
                .' same => n,Queue('.$queue.',,,,60)'."\n same => n,Hangup()\n";
            foreach (['1', '+1'] as $prefix) {
                $text .= 'exten => '.$prefix.$did.',1,Goto('.$did.",1)\n";
            }
        }
        $routes = array_diff_key($routes, $queueDids);
        $voice = array_diff_key($voice, $queueDids);
        foreach ($routes as $did => $number) {
            // The carrier side is recorded from the moment the call arrives, so ringing is kept as well.
            $record = $this->recordingsDirectory === '' ? '' : ' same => n,MixMonitor('.$this->recordingsDirectory.'/rec-${CHANNEL(linkedid)}.wav)'."\n";
            if (isset($waiting[$number])) {
                // A call to an agent's own number rings that agent first. If they do not answer (busy, paused, away) the caller waits in the
                // queue of that agent's campaign with music; only agents of that campaign see it in their Queue list.
                $text .= 'exten => '.$did.',1,NoOp(DID '.$did.' from ${CALLERID(num)} to extension '.$number.', then queue '.$waiting[$number].')'."\n".$record
                    .' same => n,Dial(PJSIP/'.$number.",30)\n"
                    .' same => n,Queue('.$waiting[$number].",,,,60)\n same => n,Hangup()\n";
            } else {
                $text .= 'exten => '.$did.',1,NoOp(DID '.$did.' from ${CALLERID(num)})'."\n".$record
                    .' same => n,Dial(PJSIP/'.$number.",40)\n same => n,Answer()\n same => n,Playback(vm-nobodyavail&vm-goodbye)\n same => n,Hangup()\n";
            }
            foreach (['1', '+1'] as $prefix) {
                $text .= 'exten => '.$prefix.$did.',1,Goto('.$did.",1)\n";
            }
        }
        foreach ($voice as $did => $_) {
            $text .= 'exten => '.$did.',1,NoOp(DID '.$did.' from ${CALLERID(num)} to programmable voice)'."
"
                .' same => n,AGI(agi://'.$this->voiceAgi.','.$did.")
 same => n,Hangup()
";
            foreach (['1', '+1'] as $prefix) {
                $text .= 'exten => '.$prefix.$did.',1,Goto('.$did.",1)
";
            }
        }
        $this->replace($this->routesFile, $text);
    }

    /** @param array<int, list<string>> $members organization id => extension numbers
     *  @param array<string, list<string>> $campaignQueues queue name => extension numbers of that campaign's agents */
    private function writeQueues(array $members, array $campaignQueues = [], array $autoQueues = [], array $inGroups = []): void
    {
        if ($this->queuesFile === '') {
            return;
        }
        $text = "; Generated by the dialer from the extension list. Do not edit.\n";
        foreach ($members as $organization => $numbers) {
            // leastrecent: the agent who has waited longest since the last call is rung first. Agents ring for 37 seconds.
            // ringinuse=no: an agent who is on another call is skipped, and the caller waits with music until one is free.
            $text .= '['.'org'.$organization."support]\nstrategy=leastrecent\nringinuse=no\ntimeout=37\nretry=2\nwrapuptime=2\n"
                ."joinempty=yes\nleavewhenempty=no\nmusicclass=default\n";
            foreach (array_unique($numbers) as $number) {
                $text .= 'member => PJSIP/'.$number."\n";
            }
            // The queue for calls from outside has no members: a waiting call never rings a phone by itself.
            // Agents take it from the Queue list. (The support queue above is the one the auto dialer and transfers use.)
            $text .= '['.'org'.$organization."in]\nstrategy=leastrecent\nringinuse=no\ntimeout=37\nretry=2\nwrapuptime=2\n"
                ."joinempty=yes\nleavewhenempty=no\nmusicclass=default\n";
        }
        foreach ($campaignQueues as $queue => $numbers) {
            $text .= '['.$queue."]\nstrategy=leastrecent\nringinuse=no\ntimeout=37\nretry=2\nwrapuptime=2\n"
                ."joinempty=yes\nleavewhenempty=no\nmusicclass=default\n";
        }
        // A campaign's own auto dialer queue rings only that campaign's agents, in the order of its Next Agent Call: the strategy, and
        // the penalties that do not change with each call (user level, campaign rank). The auto dialer sets the others while it dials.
        $next = app(\App\Modules\Dialing\NextAgentCall::class);
        foreach ($autoQueues as $queue => $numbers) {
            [$organization, $root] = array_map('intval', explode('a', substr($queue, 3), 2));
            $method = $next->method($organization, $root);
            $penalties = in_array($method, \App\Modules\Dialing\NextAgentCall::MOVING, true) ? [] : $next->penalties($organization, $root, $method, $numbers);
            $text .= '['.$queue."]\nstrategy=".\App\Modules\Dialing\NextAgentCall::strategy($method)."\nringinuse=no\ntimeout=37\nretry=2\nwrapuptime=2\n"
                ."joinempty=yes\nleavewhenempty=no\nmusicclass=default\n";
            foreach (array_keys($numbers) as $number) {
                $penalty = (int) ($penalties[$number] ?? 0);
                $text .= 'member => PJSIP/'.$number.($penalty > 0 ? ','.$penalty : '')."\n";
            }
        }
        // In-groups (VICIdial LOCAL CLOSER transfers): only the agents listed on the in-group ring; a call waits with the in-group's music.
        foreach ($inGroups as $queue => $group) {
            $text .= '['.$queue."]\nstrategy=".$group['strategy']."\nringinuse=no\ntimeout=37\nretry=2\nwrapuptime=2\n"
                ."joinempty=yes\nleavewhenempty=no\nmusicclass=".$group['music']."\n";
            foreach ($group['members'] as $number => $penalty) {
                $text .= 'member => PJSIP/'.$number.($penalty > 0 ? ','.$penalty : '')."\n";
            }
        }
        $this->replace($this->queuesFile, $text);
    }

    private function replace(string $file, string $text): void
    {
        $handle = @fopen($file, 'c+b');
        if ($handle === false) {
            return;
        }
        try {
            if (flock($handle, LOCK_EX)) {
                if ((string) stream_get_contents($handle) !== $text) {
                    ftruncate($handle, 0);
                    rewind($handle);
                    fwrite($handle, $text);
                    fflush($handle);
                }
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
