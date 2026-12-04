<?php

declare(strict_types=1);

use App\Modules\Calls\CallController;
use App\Modules\ConfigurationReview\RegistryController;
use App\Modules\Inbound\InboundController;
use App\Modules\Integrations\RequireKeyOperation;
use App\Modules\Integrations\KeyLeadController;
use App\Modules\Leads\LeadController;
use App\Modules\Organizations\MembershipController;
use App\Modules\Organizations\StructureController;
use App\Modules\Workspace\ResourcePreferenceController;
use App\Modules\Workspace\ConfigurationController;
use Illuminate\Support\Facades\Route;

Route::prefix('call-control')->middleware('auth:sanctum')->group(function (): void {
    $register = static function (string $verb, string $path, array $action, string $name, string $scope, string $domain): void {
        $ability = $domain.($verb === 'get' ? '.read' : '.manage');
        $route = Route::$verb($path, $action)->name($name)->middleware(RequireKeyOperation::class.':'.$scope.','.$ability);
        foreach ($route->parameterNames() as $parameter) {
            $route->whereNumber($parameter);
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
});
