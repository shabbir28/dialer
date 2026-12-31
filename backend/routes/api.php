<?php

declare(strict_types=1);

use App\Modules\Foundation\Http\OperationsController;
use Illuminate\Support\Facades\Route;

Route::get('health', [OperationsController::class, 'health'])->name('foundation.health');
Route::get('ready', [OperationsController::class, 'ready'])->name('foundation.ready');
Route::get('openapi.json', [OperationsController::class, 'specification'])->name('foundation.openapi');

// A working voice endpoint for trying programmable voice on a number: use its address as the Voice URL.
Route::match(['get', 'post'], 'voice/demo', \App\Modules\Voice\DemoVoiceController::class)->middleware('throttle:60,1')->name('voice.demo');

// The VICIdial-style Agent and Non-Agent APIs: plain text replies, signed in with an API user (user and pass), no session.
Route::match(['get', 'post'], 'vicidial/non-agent', fn (\Illuminate\Http\Request $r) => app(\App\Modules\VicidialApi\ApiGateway::class)->handle($r, 'non-agent', \App\Modules\VicidialApi\NonAgentFunctions::class))
    ->middleware('throttle:240,1')->name('vicidial.non-agent');
Route::match(['get', 'post'], 'vicidial/agent', fn (\Illuminate\Http\Request $r) => app(\App\Modules\VicidialApi\ApiGateway::class)->handle($r, 'agent', \App\Modules\VicidialApi\AgentFunctions::class))
    ->middleware('throttle:240,1')->name('vicidial.agent');

// A voice bot says the customer wants an agent. No session: the bot is known by its token and the address it calls from.
Route::post('bot-handover', \App\Modules\Voice\BotHandoverController::class)->middleware('throttle:120,1')->name('bots.handover');

require __DIR__.'/identity.php';
require __DIR__.'/key-operations.php';

Route::get('integration-data/organizations/{organization}/summary', \App\Modules\Integrations\ClientSummary::class)
    ->whereNumber('organization')->middleware('auth:sanctum')->name('integration-client.summary');

Route::middleware(['web', 'auth:sanctum', \App\Modules\Identity\RequireCurrentSession::class, \App\Modules\Identity\ApplyAdminDataOptions::class])->group(function (): void {
    require __DIR__.'/monitoring.php';
    Route::prefix('organizations/{organization}/api-users')->whereNumber('organization')->controller(\App\Modules\VicidialApi\ApiCredentialController::class)->group(function (): void {
        Route::get('', 'index')->name('api-users.index');
        Route::post('', 'store')->name('api-users.store');
        Route::patch('{credential}', 'update')->whereNumber('credential')->name('api-users.update');
        Route::delete('{credential}', 'destroy')->whereNumber('credential')->name('api-users.destroy');
    });
    require __DIR__.'/chat.php';
    Route::prefix('organizations/{organization}/agent-portal')->whereNumber('organization')
        ->controller(\App\Modules\Agents\AgentPortalController::class)->group(function (): void {
            Route::get('', 'show')->name('agent-portal.show');
            Route::put('presence', 'presence')->name('agent-portal.presence');
            Route::post('actions', 'action')->name('agent-portal.action');
        });
    Route::get('organizations/{organization}/softphone/script', [\App\Modules\Scripts\ScriptController::class, 'agent'])
        ->whereNumber('organization')->name('softphone.script');
    Route::get('organizations/{organization}/softphone/auto-next', \App\Modules\Agents\SoftphoneAutoController::class)
        ->whereNumber('organization')->name('softphone.auto-next');
    Route::get('organizations/{organization}/softphone/extension', \App\Modules\Agents\SoftphoneController::class)
        ->whereNumber('organization')->name('softphone.extension');
    Route::get('organizations/{organization}/softphone/extensions', [\App\Modules\Agents\SoftphoneController::class, 'choices'])
        ->whereNumber('organization')->name('softphone.choices');
    Route::put('organizations/{organization}/softphone/extension', [\App\Modules\Agents\SoftphoneController::class, 'select'])
        ->whereNumber('organization')->name('softphone.select');
    Route::put('organizations/{organization}/softphone/numbers', [\App\Modules\Agents\SoftphoneController::class, 'numbers'])
        ->whereNumber('organization')->name('softphone.numbers');
    Route::put('organizations/{organization}/softphone/caller-id', [\App\Modules\Agents\SoftphoneController::class, 'callerId'])
        ->whereNumber('organization')->name('softphone.caller-id');
    Route::get('organizations/{organization}/softphone/campaign-settings', [\App\Modules\Agents\SoftphoneController::class, 'campaignSettings'])
        ->whereNumber('organization')->name('softphone.campaign-settings');
    Route::get('organizations/{organization}/softphone/dead-call-audio', [\App\Modules\Agents\SoftphoneController::class, 'deadCallAudio'])
        ->whereNumber('organization')->name('softphone.dead-call-audio');
    Route::get('organizations/{organization}/softphone/callbacks', [\App\Modules\Agents\SoftphoneController::class, 'callbacks'])
        ->whereNumber('organization')->name('softphone.callbacks.index');
    Route::post('organizations/{organization}/softphone/callbacks', [\App\Modules\Agents\SoftphoneController::class, 'scheduleCallback'])
        ->whereNumber('organization')->name('softphone.callbacks.store');
    Route::put('organizations/{organization}/softphone/callbacks/{callback}', [\App\Modules\Agents\SoftphoneController::class, 'moveCallback'])
        ->whereNumber(['organization', 'callback'])->name('softphone.callbacks.update');
    Route::get('organizations/{organization}/softphone/agent-stats', [\App\Modules\Agents\SoftphoneController::class, 'agentStats'])
        ->whereNumber('organization')->name('softphone.agent-stats');
    Route::get('organizations/{organization}/softphone/pause-codes', [\App\Modules\Agents\SoftphoneController::class, 'pauseCodes'])
        ->whereNumber('organization')->name('softphone.pause-codes');
    Route::put('organizations/{organization}/softphone/presence', [\App\Modules\Agents\SoftphoneController::class, 'presence'])
        ->whereNumber('organization')->name('softphone.presence');
    Route::put('organizations/{organization}/softphone/call-state', [\App\Modules\Agents\SoftphoneController::class, 'callState'])
        ->whereNumber('organization')->name('softphone.call-state');
    Route::get('organizations/{organization}/softphone/webrtc', \App\Modules\Agents\SoftphoneWebRtcController::class)
        ->whereNumber('organization')->name('softphone.webrtc');
    Route::get('organizations/{organization}/softphone/lead', \App\Modules\Agents\SoftphoneLeadController::class)
        ->whereNumber('organization')->name('softphone.lead');
    // The agent sees only reviews about their own calls, after approval, so these sit outside the recordings domain.
    Route::controller(\App\Modules\QualityControl\QaReviewController::class)->prefix('organizations/{organization}/qa-reviews')->whereNumber('organization')->group(function (): void {
        Route::get('mine', 'mine')->name('qa-reviews.mine');
        Route::post('{review}/acknowledge', 'acknowledge')->whereNumber('review')->name('qa-reviews.acknowledge');
        Route::post('{review}/dispute', 'dispute')->whereNumber('review')->name('qa-reviews.dispute');
    });
    Route::controller(\App\Modules\TimeClock\TimeClockController::class)->prefix('organizations/{organization}/time-clock')->whereNumber('organization')->group(function (): void {
        Route::get('', 'show')->name('time-clock.show');
        Route::get('entries', 'entries')->name('time-clock.entries');
        Route::post('clock-in', 'clockIn')->name('time-clock.in');
        Route::post('clock-out', 'clockOut')->name('time-clock.out');
    });
    Route::get('organizations/{organization}/softphone/presets', [\App\Modules\DialPolicy\DialPresetController::class, 'mine'])
        ->whereNumber('organization')->name('dial-presets.mine');
    Route::post('organizations/{organization}/softphone/dial', \App\Modules\Agents\SoftphoneDialController::class)
        ->whereNumber('organization')->name('softphone.dial');
    Route::controller(\App\Modules\Agents\SoftphoneControlController::class)->prefix('organizations/{organization}/softphone')->whereNumber('organization')->group(function (): void {
        Route::get('warm-transfer', 'warmState')->name('softphone.warm.state');
        Route::post('warm-transfer', 'warmStart')->name('softphone.warm.start');
        Route::post('warm-transfer/merge', 'warmMerge')->name('softphone.warm.merge');
        Route::post('warm-transfer/cancel', 'warmCancel')->name('softphone.warm.cancel');
        Route::post('queue-transfer', 'queueTransfer')->name('softphone.queue-transfer');
        Route::post('bot-transfer', 'botTransfer')->name('softphone.bot-transfer');
        Route::post('recording', 'recording')->name('softphone.recording');
    });
    Route::controller(\App\Modules\Agents\SoftphoneLiveController::class)->group(function (): void {
        Route::get('organizations/{organization}/softphone/live', 'state')->whereNumber('organization')->name('softphone.live');
        Route::get('organizations/{organization}/softphone/queue', \App\Modules\Agents\SoftphoneQueueController::class)->whereNumber('organization')->name('softphone.queue');
        Route::post('organizations/{organization}/softphone/queue/{call}/take', [\App\Modules\Agents\SoftphoneQueueController::class, 'take'])->whereNumber('organization')->whereNumber('call')->name('softphone.queue.take');
        Route::post('organizations/{organization}/softphone/queue/{call}/hangup', [\App\Modules\Agents\SoftphoneQueueController::class, 'hangup'])->whereNumber('organization')->whereNumber('call')->name('softphone.queue.hangup');
        Route::get('organizations/{organization}/softphone/transfer-targets', 'targets')->whereNumber('organization')->name('softphone.transfer-targets');
        Route::post('organizations/{organization}/softphone/transfer', 'transfer')->whereNumber('organization')->name('softphone.transfer');
    });
    Route::prefix('organizations/{organization}/call-history')->whereNumber(['organization', 'call'])
        ->controller(\App\Modules\Agents\CallHistoryController::class)->group(function (): void {
            Route::get('', 'index')->name('call-history.index');
            Route::get('{call}', 'show')->name('call-history.show');
            Route::get('{call}/recording', 'recording')->name('call-history.recording');
        });
    Route::controller(\App\Modules\Agents\SoftphoneCallController::class)->group(function (): void {
        Route::get('organizations/{organization}/softphone/dispositions', 'dispositions')->whereNumber('organization')->name('softphone.dispositions');
        Route::get('organizations/{organization}/softphone/calls', 'index')->whereNumber('organization')->name('softphone.calls.index');
        Route::post('organizations/{organization}/softphone/calls', 'store')->whereNumber('organization')->name('softphone.calls.store');
    });
    Route::post('organizations/{organization}/lead-filters/preview', \App\Modules\Leads\LeadFilterPreviewController::class)
        ->whereNumber('organization')->name('lead-filters.preview');
    Route::get('organizations/{organization}/configuration-references/{kind}', \App\Modules\Workspace\ConfigurationReferences::class)
        ->whereNumber('organization')->name('configuration.references');
    Route::post('organizations/{organization}/telephony/preview', \App\Modules\RoutingPolicy\TelephonyPreviewController::class)
        ->whereNumber('organization')->name('telephony.preview');
    Route::post('organizations/{organization}/carrier-assets/{record}/preview', \App\Modules\Carriers\TrunkPreviewController::class)
        ->whereNumber('organization')->whereNumber('record')->name('trunks.preview');
    foreach (['clip'=>'audio-library/{record}/clip','slots'=>'soundboards/{record}/slots'] as $name=>$path) {
        foreach (['get','put'] as $verb) {
            Route::$verb('organizations/{organization}/'.$path,\App\Modules\Recordings\LocalMediaController::class)
                ->whereNumber('organization')->whereNumber('record')->name('media.'.$name.'.'.$verb);
        }
    }
    Route::get('organizations/{organization}/audio-library/{record}/audio', \App\Modules\Recordings\LocalMediaAudioController::class)
        ->whereNumber('organization')->whereNumber('record')->name('media.clip.audio');
    Route::prefix('organizations/{organization}/configuration/{kind}')->whereNumber('organization')
        ->controller(\App\Modules\Workspace\ConfigurationController::class)->group(function (): void {
            Route::get('', 'index')->name('configuration.index');
            Route::post('', 'save')->name('configuration.create');
            Route::patch('{record}', 'save')->whereNumber('record')->name('configuration.update');
            Route::delete('{record}', 'save')->whereNumber('record')->name('configuration.archive');
        });
    $modules = [
        'organizations' => 'organizations',
        'provider-read' => 'provider',
        'compliance' => 'compliance',
        'leads' => 'leads',
        'callbacks' => 'callbacks',
        'agents' => 'agents',
        'remote-agent-lines' => 'agents',
        'call-history' => 'calls',
        'inbound' => 'inbound',
        'routing-policies' => 'routing',
        'system' => 'system',
        'dialing' => 'dialing',
        'campaigns' => 'campaigns',
        'scripts' => 'campaigns',
        'filters' => 'leads',
        'call-times' => 'campaigns',
        'dnc' => 'compliance',
        'inbound-groups' => 'inbound',
        'dids' => 'inbound',
        'call-menus' => 'inbound',
        'filter-phone-groups' => 'inbound',
        'carrier-inventory' => 'carriers',
        'admin-records' => 'carriers',
        'loader-templates' => 'leads',
        'admin-system-settings' => 'system',
        'billing' => 'billing',
        'integrations' => 'integrations',
        'timeclock' => 'agents',
        'quality-control' => 'recordings',
        'state-call-times' => 'campaigns',
        'campaign-dids' => 'campaigns',
        'dial-policy' => 'campaigns',
        'dialer-settings' => 'monitoring',
        'amd' => 'monitoring',
        'bots' => 'campaigns',
    ];
    foreach ($modules as $file => $domain) {
        Route::middleware(\App\Modules\Workspace\RequireDomainPermission::class.':'.$domain)->group(__DIR__.'/'.$file.'.php');
    }
    Route::get('organizations/{organization}/overview', \App\Modules\Workspace\OverviewController::class)->whereNumber('organization');
    Route::get('organizations/{organization}/dashboard/kpis', \App\Modules\Workspace\DashboardKpisController::class)->whereNumber('organization');
    require __DIR__.'/recordings.php';
    require __DIR__.'/reports.php';
});
