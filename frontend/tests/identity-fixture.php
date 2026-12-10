<?php

declare(strict_types=1);

use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

try {
    if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
        throw new RuntimeException();
    }
    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $identity = DB::selectOne('select current_database() as db, current_user as actor, host(inet_server_addr()) as ip, inet_server_port() as port');
    if (! $app->environment('testing') || $identity->db !== 'dialer_test' || $identity->actor !== 'dialer_app'
        || ! in_array($identity->ip, ['127.0.0.1', '::1'], true) || (int) $identity->port !== 55432) {
        throw new RuntimeException();
    }
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $id = $input['run'];
    if (!preg_match('/\A[a-f0-9]{32}\z/', $id)) {
        throw new RuntimeException();
    }
    $emails = ["reviewer-{$id}@goconnectivo.com", "member-{$id}@goconnectivo.com", "phone-{$id}@goconnectivo.com", "agent-{$id}@goconnectivo.com"];
    $orgName = 'Browser lab '.$id;
    $organizationId = null;
    if ($argv[1] === 'prepare') {
        if (User::whereIn('email', $emails)->exists()) {
            throw new RuntimeException();
        }
        $organizationId = DB::transaction(static function () use ($emails, $input, $orgName): ?int {
            $actor = User::create(['name'=>'Browser reviewer','email'=>$emails[0], 'password'=>$input['password'], 'platform_role'=>'admin']);
            if (empty($input['scoped'])) {
                return null;
            }
            $org = Organization::create(['name'=>$orgName]);
            $org->members()->attach($actor->id, ['role'=>'owner']);
            if (!empty($input['agentPortal'])) {
                $org->branches()->create(['name' => 'Training branch']);
            }
            return $org->id;
        });
    } elseif ($argv[1] === 'dashboard' && !empty($input['dashboard'])) {
        $org = Organization::where('name', $orgName)->firstOrFail();
        $owner = User::where('email', $emails[0])->firstOrFail();
        if (!$org->members()->whereKey($owner->id)->exists()) {
            throw new RuntimeException();
        }
        DB::transaction(static function () use ($org): void {
            $now = \Carbon\CarbonImmutable::now('UTC');
            foreach ([12, 18, 14, 26, 21, 32, 24] as $day => $count) {
                $end = $now->subDays(6 - $day);
                $span = $end->diffInSeconds($end->startOfDay(), true);
                for ($i = 0; $i < $count; $i++) {
                    $time = $end->startOfDay()->addSeconds((int) ($span * ($i + 1) / ($count + 1)));
                    $started = $time->subSeconds(54 + $i);
                    $call = DB::table('call_records')->insertGetId([
                        'organization_id' => $org->id, 'correlation_id' => "lab-day-$day-call-$i",
                        'direction' => $i % 3 ? 'inbound' : 'outbound', 'state' => 'completed',
                        'started_at' => $started, 'ended_at' => $time, 'last_event_at' => $time,
                        'leg_count' => 1, 'has_gaps' => false,
                    ]);
                    DB::table('call_legs')->insert([
                        'call_id' => $call, 'leg_ref' => 'lab', 'state' => 'completed',
                        'started_at' => $started, 'answered_at' => $started->addSeconds(4), 'ended_at' => $time,
                    ]);
                }
            }
            foreach (['active', 'completed'] as $state) {
                $ended = $state === 'completed' ? $now->subMinute() : null;
                $started = $now->subMinutes(2);
                $call = DB::table('call_records')->insertGetId([
                    'organization_id' => $org->id, 'correlation_id' => 'dashboard-'.$state,
                    'customer_number' => '+12025550187', 'hangup_party' => $ended ? 'customer' : null,
                    'direction' => 'inbound', 'state' => $state, 'started_at' => $started,
                    'ended_at' => $ended, 'last_event_at' => $ended ?? $now, 'leg_count' => 1, 'has_gaps' => false,
                ]);
                DB::table('call_legs')->insert([
                    'call_id' => $call, 'leg_ref' => 'lab', 'state' => $state, 'started_at' => $started,
                    'answered_at' => $started->addSeconds(3), 'ended_at' => $ended,
                ]);
            }
            foreach (['available', 'available', 'paused', 'offline', 'available'] as $i => $state) {
                DB::table('agent_registrations')->insert([
                    'organization_id' => $org->id, 'name' => 'Lab agent '.$i, 'provider_id' => 'lab-'.$i,
                    'state' => $state, 'observed_at' => $i === 4 ? $now->subHours(3) : $now,
                ]);
            }
        });
    } elseif ($argv[1] === 'clean') {
        DB::transaction(static function () use ($emails, $id, $orgName, $input): void {
            $ids = User::whereIn('email', $emails)->pluck('id');
            $org = DB::table('organizations')->where('name',$orgName)->value('id');
            if ($org) {
                $actor = User::where('email',$emails[0])->value('id');
                if (!DB::table('organization_memberships')->where(['organization_id'=>$org,'user_id'=>$actor])->exists()) {
                    throw new RuntimeException();
                }
                if (!empty($input['domains'])) {
                    require_once __DIR__.'/domain-cleanup.php';
                    cleanupSyntheticDomains((int) $org);
                }
                if (!empty($input['dashboard'])) {
                    DB::table('agent_registrations')->where('organization_id', $org)->whereIn('provider_id', ['lab-0','lab-1','lab-2','lab-3','lab-4'])->delete();
                }
                DB::table('chat_conversations')->where('organization_id', $org)->delete();
                $calls = DB::table('call_records')->where('organization_id',$org)->pluck('id');
                DB::table('call_events')->where('organization_id',$org)->delete();
                DB::table('call_legs')->whereIn('call_id',$calls)->delete();
                DB::table('call_records')->where('organization_id',$org)->delete();
                DB::table('organization_memberships')->where('organization_id',$org)->delete();
                DB::table('organizations')->where('id',$org)->delete();
            }
            DB::table('identity_audit_events')->whereIn('actor_id', $ids)->delete();
            DB::table('sessions')->whereIn('user_id', $ids)->orWhere('user_agent', 'DialerBrowserTest/'.$id)->delete();
            User::whereIn('id', $ids)->delete();
            DB::table('identity_platform_roles')->whereIn('name', ['Softphone '.$id, 'Softphone '.$id.' renamed'])->delete();
        });
    } else {
        throw new RuntimeException();
    }
    echo json_encode(['organization_id'=>$organizationId], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "The isolated browser fixture could not be prepared or cleaned. Private values withheld.\n");
    exit(1);
}
