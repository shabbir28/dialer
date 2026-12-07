<?php

declare(strict_types=1);

use App\Modules\CallControl\CallActionController;
use App\Modules\CallControl\ControlOperations;
use App\Modules\CallControl\MediaController;
use App\Modules\CallControl\ResourceController;
use App\Modules\Calls\CallController;
use App\Modules\ConfigurationReview\RegistryController;
use App\Modules\Inbound\InboundController;
use App\Modules\Integrations\RequireKeyOperation;
use App\Modules\Integrations\KeyLeadController;
use App\Modules\Leads\LeadController;
use App\Modules\Organizations\MembershipController;
use App\Modules\Organizations\StructureController;
use App\Modules\Organizations\MembershipController as Members;
use App\Modules\Workspace\ResourcePreferenceController;
use App\Modules\Workspace\ConfigurationController;
use Illuminate\Support\Facades\Route;

Route::prefix('call-control')->middleware('auth:sanctum')->group(function (): void {
    $register = static function (string $verb, string $path, array $action, string $name, string $scope, string $domain): void {
        $ability = $domain.($verb === 'get' ? '.read' : '.manage');
        $route = Route::$verb($path, $action)->name($name)->middleware(RequireKeyOperation::class.':'.$scope.','.$ability);
        foreach ($route->parameterNames() as $parameter) {
            $parameter === 'call' ? $route->where('call', '[A-Za-z0-9._:-]{1,120}') : $route->whereNumber($parameter);
        }
    };
    foreach (['get' => 'read', 'post' => 'create', 'patch' => 'update', 'delete' => 'delete'] as $verb => $operation) {
        $item = in_array($verb, ['patch', 'delete'], true);
        $teamActions=['get'=>'index','post'=>'store','patch'=>'update','delete'=>'destroy'];
        $register($verb,'user-groups'.($item?'/{team}':''),[StructureController::class,$teamActions[$verb]],
            'key.teams.'.$teamActions[$verb],'groups:'.$operation,'organizations');
        $lists = ['get'=>'lists','post'=>'createList','patch'=>'rename','delete'=>'archiveList'];
        $leads = ['get'=>'records','post'=>'createRecord','patch'=>'edit','delete'=>'archiveRecord'];
        $campaigns = ['get'=>'index','post'=>'store','patch'=>'update','delete'=>'archive'];
        $register($verb, 'lists'.($item ? '/{list}' : ''), [LeadController::class, $lists[$verb]],
            'key.lists.'.$operation, 'lists:'.$operation, 'leads');
        $register($verb, 'lists/{list}/leads'.($item ? '/{lead}' : ''), [LeadController::class, $leads[$verb]],
            'key.leads.'.$operation, 'leads:'.$operation, 'leads');
        $register($verb, 'campaigns'.($item ? '/{record}' : ''), [RegistryController::class, $campaigns[$verb]],
            'campaigns.'.$campaigns[$verb].'.key', 'campaigns:'.$operation, 'campaigns');
        $register($verb, 'conferences'.($item ? '/{record}' : ''), [ConfigurationController::class, $verb === 'get' ? 'index' : 'save'],
            'key.conferences.'.$operation, 'conferences:'.$operation, 'inbound');
        $register($verb, 'extensions'.($item ? '/{record}' : ''), [RegistryController::class, $campaigns[$verb]],
            'carriers.'.$campaigns[$verb].'.key', 'extensions:'.$operation, 'carriers');
        $register($verb, 'leads'.($item ? '/{lead}' : ''), [KeyLeadController::class, $leads[$verb]],
            'key.direct-leads.'.$operation, 'leads:'.$operation, 'leads');
    }
    $register('get','users',[MembershipController::class,'index'],'key.memberships.index','users:read','organizations');
    $register('get','queues/{record}/settings',[ResourcePreferenceController::class,'__invoke'],'key.queues.preferences','queues:read','inbound');
    $register('put','queues/{record}/settings',[ResourcePreferenceController::class,'__invoke'],'key.queues.configure','queues:update','inbound');
    $control = static fn (string $verb, string $path, array $action, string $name, string $scope, string $domain) => $register($verb, $path, $action, 'key.cc.'.$name, $scope, $domain);
    $control('get', 'calls/live', [ResourceController::class, 'liveChannels'], 'live', 'calls:read', 'calls');
    foreach (['calls', 'cdr'] as $resource) {
        $register('get', $resource, [CallController::class, 'index'], 'key.'.$resource.'.index', $resource.':read', 'calls');
        $register('get', $resource.'/{call}', [CallController::class, 'show'], 'key.'.$resource.'.show', $resource.':read', 'calls');
    }
    $register('get', 'ivr', [InboundController::class, 'flows'], 'key.ivr.index', 'ivr:read', 'inbound');
    $register('get', 'queues', [InboundController::class, 'destinations'], 'key.queues.index', 'queues:read', 'inbound');
    $register('get', 'leads/{lead}', [KeyLeadController::class, 'show'], 'key.direct-leads.show', 'leads:read', 'leads');
    $register('post', 'queues', [InboundController::class, 'register'], 'key.queues.create', 'queues:create', 'inbound');
    $register('post', 'ivr', [InboundController::class, 'storeFlow'], 'key.ivr.create', 'ivr:create', 'inbound');
    $register('patch', 'ivr/{flow}', [InboundController::class, 'storeFlow'], 'key.ivr.update', 'ivr:update', 'inbound');
    // Operations published by the reference service. Calls take an id or a correlation id.
    foreach (ControlOperations::all() as $operation => $definition) {
        $domain = str_starts_with($definition['scope'], 'conferences') ? 'inbound' : 'calls';
        $control('post', $definition['path'], [CallActionController::class, '__invoke'], $operation, $definition['scope'], $domain);
    }
    $control('get', 'recordings', [MediaController::class, 'recordings'], 'recordings', 'recordings:read', 'recordings');
    $control('get', 'recordings/{recording}/download', [MediaController::class, 'downloadRecording'], 'recording-download', 'recordings:read', 'recordings');
    $control('get', 'recordings/by-call/{call}/download', [MediaController::class, 'downloadRecordingByCall'], 'recording-by-call', 'recordings:read', 'recordings');
    $control('get', 'voicemails', [MediaController::class, 'voicemails'], 'voicemails', 'voicemails:read', 'inbound');
    $control('get', 'voicemails/{record}/download', [MediaController::class, 'downloadVoicemail'], 'voicemail-download', 'voicemails:read', 'inbound');
    $control('patch', 'voicemails/{record}', [MediaController::class, 'updateVoicemail'], 'voicemail-update', 'voicemails:update', 'inbound');
    $control('delete', 'voicemails/{record}', [MediaController::class, 'destroyVoicemail'], 'voicemail-delete', 'voicemails:delete', 'inbound');
    $control('get', 'dids', [MediaController::class, 'dids'], 'dids', 'dids:read', 'inbound');
    $control('get', 'dids/{record}', [MediaController::class, 'did'], 'did', 'dids:read', 'inbound');
    $control('patch', 'dids/{record}', [MediaController::class, 'updateDid'], 'did-update', 'dids:update', 'inbound');
    $control('get', 'inbound-event-push', [MediaController::class, 'eventConfig'], 'events-config', 'events:subscribe', 'inbound');
    $control('put', 'inbound-event-push', [MediaController::class, 'saveEventConfig'], 'events-config-save', 'events:subscribe', 'inbound');
    $control('get', 'inbound-events', [MediaController::class, 'pollEvents'], 'events-poll', 'events:subscribe', 'inbound');
    $control('get', 'inbound-events-ws', [MediaController::class, 'eventStream'], 'events-stream', 'events:subscribe', 'inbound');
    $control('post', 'inbound-events-ws/auth', [MediaController::class, 'eventAuth'], 'events-auth', 'events:subscribe', 'inbound');
    $control('get', 'campaigns/{record}', [ResourceController::class, 'campaign'], 'campaign', 'campaigns:read', 'campaigns');
    $control('get', 'lists/{list}', [ResourceController::class, 'list'], 'list', 'lists:read', 'leads');
    $control('get', 'extensions/{record}', [ResourceController::class, 'extension'], 'extension', 'extensions:read', 'carriers');
    $control('get', 'queues/{record}', [ResourceController::class, 'queue'], 'queue', 'queues:read', 'inbound');
    $control('patch', 'queues/{record}', [ResourceController::class, 'updateQueue'], 'queue-update', 'queues:update', 'inbound');
    $control('delete', 'queues/{record}', [ResourceController::class, 'destroyQueue'], 'queue-delete', 'queues:delete', 'inbound');
    $control('get', 'queues/{record}/waiting', [ResourceController::class, 'queueWaiting'], 'queue-waiting', 'queues:read', 'inbound');
    $control('get', 'queues/{record}/members', [ResourceController::class, 'queueMembers'], 'queue-members', 'queues:read', 'inbound');
    $control('put', 'queues/{record}/members', [ResourceController::class, 'replaceQueueMembers'], 'queue-members-replace', 'queues:update', 'inbound');
    $control('get', 'conferences/{record}', [ResourceController::class, 'conference'], 'conference', 'conferences:read', 'inbound');
    $control('get', 'conferences/{record}/members', [ResourceController::class, 'conferenceMembers'], 'conference-members', 'conferences:read', 'inbound');
    $control('get', 'ivr/{flow}', [ResourceController::class, 'ivr'], 'ivr', 'ivr:read', 'inbound');
    $control('delete', 'ivr/{flow}', [ResourceController::class, 'destroyIvr'], 'ivr-delete', 'ivr:delete', 'inbound');
    $control('get', 'ivr/{flow}/actions', [ResourceController::class, 'ivrActions'], 'ivr-actions', 'ivr:read', 'inbound');
    $control('put', 'ivr/{flow}/actions', [ResourceController::class, 'replaceIvrActions'], 'ivr-actions-replace', 'ivr:update', 'inbound');
    $control('post', 'leads/lookup', [ResourceController::class, 'lookupLeads'], 'leads-lookup', 'leads:read', 'leads');
    $register('get', 'user-groups/{team}', [StructureController::class, 'show'], 'key.teams.show', 'groups:read', 'organizations');
    $register('get', 'users/{member}', [Members::class, 'show'], 'key.memberships.show', 'users:read', 'organizations');
    $register('post', 'users', [Members::class, 'store'], 'key.memberships.store', 'users:create', 'organizations');
    $register('patch', 'users/{member}', [Members::class, 'update'], 'key.memberships.update', 'users:update', 'organizations');
    $register('delete', 'users/{member}', [Members::class, 'destroy'], 'key.memberships.destroy', 'users:delete', 'organizations');
});
