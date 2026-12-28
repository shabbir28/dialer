<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Foundation\Infrastructure\EnvironmentGuard;
use App\Modules\Foundation\Infrastructure\LabReadiness;
use App\Modules\Foundation\Readiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

final class FoundationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Laravel merges framework defaults into database.connections.
        $this->app['config']->set('database.connections', ['pgsql' => config('database.connections.pgsql')]);
        // The API has no public file transfer surface in M01.
        $this->app['config']->set('filesystems.disks.local.serve', false);
        $this->app['config']->set('cors.paths', []);
        $this->app->bind(Readiness::class, LabReadiness::class);
        $this->app->bind(\App\Modules\Amd\AmdyGateway::class, fn () => new \App\Modules\Amd\HttpAmdyGateway((string) config('amdy.api_key'), (string) config('amdy.portal_base'), (string) config('amdy.ws_host'), (int) config('amdy.ws_port')));
        $this->app->bind(\App\Modules\Provider\ProviderRead::class, \App\Modules\Provider\MockProvider::class);
        // Only the mock call provider exists. A real adapter needs specialist and compliance approval first.
        $this->app->bind(\App\Modules\Provider\CallProvider::class, function ($app) {
            $mock = new \App\Modules\Provider\MockCallProvider();
            if (config('dialer.call_provider') !== 'asterisk') {
                return $mock;
            }
            $ami = config('dialer.asterisk');

            return new \App\Modules\Provider\AsteriskCallProvider(
                new \App\Modules\Provider\AsteriskManager($ami['host'], $ami['port'], $ami['username'], $ami['secret']), $mock, $ami['context']);
        });
        $this->app->bind(\App\Modules\CallControl\ConferenceHangup::class, function () {
            $ami = config('dialer.asterisk');

            return new \App\Modules\CallControl\ConferenceHangup(config('dialer.call_provider') === 'asterisk'
                ? new \App\Modules\Provider\AsteriskManager($ami['host'], $ami['port'], $ami['username'], $ami['secret']) : null);
        });
        $this->app->bind(\App\Modules\Chat\ChatModel::class, \App\Modules\Chat\OpenAiChatModel::class);
        $this->app->bind(\App\Modules\Agents\WebRtcEndpoints::class, fn () => new \App\Modules\Agents\WebRtcEndpoints(
            (string) config('dialer.softphone.secret'), (string) config('dialer.softphone.endpoints_file'), (array) config('dialer.softphone.reserved')));
        $this->app->bind(\App\Modules\Agents\ExtensionRouting::class, fn ($app) => new \App\Modules\Agents\ExtensionRouting(
            $app->make(\App\Modules\Agents\WebRtcEndpoints::class), (string) config('dialer.softphone.did_routes_file'), (string) config('dialer.softphone.queues_file'), (string) config('dialer.recordings.directory'), (string) config('dialer.voice.agi')));
        $this->app->bind(\App\Modules\Carriers\TrunkAllowlist::class, fn () => new \App\Modules\Carriers\TrunkAllowlist(
            (string) config('dialer.trunks.pjsip_file'), (string) config('dialer.trunks.allow_file'), (array) config('dialer.trunks.reserved')));
        $this->app->bind(\App\Modules\Provider\LeadSnapshotReader::class, \App\Modules\Provider\MockLeadSnapshot::class);
    }

    public function boot(): void
    {
        // An extension that is added or changed is connected to the call server right away.
        foreach (['saved', 'deleted'] as $event) {
            \App\Modules\Workspace\ConfigurationRecord::$event(function ($record): void {
                if (in_array($record->kind, ['extension-profiles', 'did-preferences'], true) && config('dialer.softphone.did_routes_file') !== '') {
                    app(\App\Modules\Agents\ExtensionRouting::class)->sync();
                }
            });
        }
        // A trunk that is added, changed or removed is allowed (or closed) on the call server right away.
        foreach (['saved', 'deleted'] as $event) {
            \App\Modules\Workspace\ConfigurationRecord::$event(function ($record): void {
                if ($record->kind === 'sip-profiles' && config('dialer.trunks.allow_file') !== '') {
                    app(\App\Modules\Carriers\TrunkAllowlist::class)->sync();
                }
            });
        }
        foreach (['saved', 'deleted'] as $event) {
            \App\Modules\Carriers\CarrierAsset::$event(function ($asset): void {
                if ($asset->kind === 'carrier' && config('dialer.trunks.allow_file') !== '') {
                    app(\App\Modules\Carriers\TrunkAllowlist::class)->sync();
                }
            });
        }
        DB::prohibitDestructiveCommands();
        // Initial setup needs no key yet. Validate the lab target even during setup.
        $initialSetup = $this->app->runningInConsole()
            && in_array($_SERVER['argv'][1] ?? '', ['package:discover', 'key:generate'], true);
        EnvironmentGuard::validateConfigured(requireKey: ! $initialSetup);
    }
}
