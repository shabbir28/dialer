<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use CurlHandle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class IdentityHttpTest extends TestCase
{
    private string $origin;
    private string $suffix;
    private string $secret;
    private ?Process $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $identity = DB::selectOne('select current_database() as db, current_user as actor, inet_server_port() as port');
        self::assertTrue(app()->environment('testing') && $identity->db === 'dialer_test' && $identity->actor === 'dialer_app' && (int) $identity->port === 55432);
        $this->suffix = Str::uuid()->toString().'.test';
        $this->secret = bin2hex(random_bytes(24));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $addr = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->origin = 'http://'.$addr;
        $this->server = new Process([PHP_BINARY, '-S', $addr, '-t', 'public', 'public/index.php'], base_path(), [
            'APP_ENV' => 'testing', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync',
        ]);
        $this->server->start();
        $ready = false;
        for ($attempt = 0; $attempt < 80 && $this->server->isRunning(); $attempt++) {
            $probe = @stream_socket_client('tcp://'.$addr, $errno, $errstr, 0.1);
            if ($probe !== false) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(50000);
        }
        self::assertTrue($ready, 'Test PHP listener failed to start.');
    }

    private function fixtureEmail(string $name): string
    {
        return $name.'-'.Str::before($this->suffix, '.test').'@goconnectivo.com';
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        if (isset($this->suffix)) {
            // This test uses separate HTTP processes and therefore owns only these unique fixtures.
            $ids = User::query()->whereIn('email', array_merge(array_map(fn ($n) => $n.'@'.$this->suffix, ['admin','auditor','operator']), [$this->fixtureEmail('new'), $this->fixtureEmail('new-super')]))->pluck('id');
            DB::table('identity_audit_events')->whereIn('actor_id', $ids)->delete();
            DB::table('sessions')->whereIn('user_id', $ids)->delete();
            DB::table('organization_memberships')->whereIn('user_id', $ids)->delete();
            DB::table('sessions')->where('user_agent', 'dialer-identity-test/'.$this->suffix)->delete();
            User::query()->whereIn('id', $ids)->delete();
        }
        parent::tearDown();
    }

    public function test_real_session_cookies_permissions_management_and_audit(): void
    {
        $admin = $this->account('admin');
        $auditor = $this->account('auditor');
        $operator = $this->account('operator');
        $guest = $this->client();
        $this->request($guest, 'GET', 'auth/me', 401);
        $this->request($guest, 'POST', 'auth/login', 419, ['email'=>$admin->email, 'password'=>$this->secret], false);
        $this->request($guest, 'GET', 'auth/csrf', 200);
        $this->request($guest, 'POST', 'auth/login', 401, ['email'=>$admin->email, 'password'=>bin2hex(random_bytes(18))]);

        $client = $this->login($admin);
        $identity = $this->request($client, 'GET', 'auth/me', 200)['data'];
        self::assertContains('identity.users.manage', $identity['permissions']);
        self::assertSame('super_admin', $identity['role']);
        self::assertFalse($identity['restricted_access']);
        $this->request($client, 'PATCH', 'identity/users/'.$admin->id, 403, ['role'=>'admin']);
        $this->request($client, 'DELETE', 'identity/users/'.$admin->id, 403);
        $this->request($client, 'GET', 'identity/users?per_page=101', 422);
        $this->request($client, 'GET', 'identity/audit?unknown=1', 422);

        $ordinary = $this->login($operator);
        $identity = $this->request($ordinary, 'GET', 'auth/me', 200)['data'];
        self::assertSame('admin', $identity['role']);
        self::assertFalse($identity['restricted_access']);
        $this->request($ordinary, 'GET', 'identity/audit', 403);
        // An Admin lists everybody but Super Admins.
        self::assertNotContains($admin->id, array_column($this->request($ordinary, 'GET', 'identity/users', 200)['data'], 'id'));
        $this->request($ordinary, 'PATCH', 'identity/users/'.$operator->id, 404, ['role'=>'super_admin']);   // not in any workspace, so not listed
        $this->request($ordinary, 'POST', 'identity/users/'.$admin->id.'/revoke-sessions', 404);   // a Super Admin is not even listed for an Admin

        $values = ['email'=>$this->fixtureEmail('new'), 'password'=>$this->secret, 'name'=>'Synthetic Admin', 'role'=>'admin'];
        $this->request($ordinary, 'POST', 'identity/users', 403, [...$values, 'role'=>'super_admin']);
        $this->request($client, 'POST', 'identity/users', 422, [...$values, 'role'=>'operator']);
        $this->request($client, 'POST', 'identity/users', 422, [...$values, 'role'=>'auditor']);
        $this->request($client, 'POST', 'identity/users', 422, [...$values, 'active'=>true]);
        $created = $this->request($client, 'POST', 'identity/users', 201, $values);
        $id = $created['data']['id'];
        self::assertTrue($created['data']['active']);
        self::assertSame('admin', $created['data']['role']);
        $super = $this->request($client, 'POST', 'identity/users', 201, [...$values, 'email'=>$this->fixtureEmail('new-super'), 'role'=>'super_admin']);
        self::assertSame('super_admin', $super['data']['role']);
        $superSession = $this->login(User::findOrFail($super['data']['id']));
        $this->request($superSession, 'GET', 'identity/users', 200);
        $this->request($client, 'POST', 'identity/users', 422, $values);
        $updated = $this->request($client, 'PATCH', 'identity/users/'.$id, 200, ['name'=>'Updated member','role'=>'super_admin']);
        self::assertSame('super_admin', $updated['data']['role']);
        $this->request($client, 'PATCH', 'identity/users/'.$id, 422, ['role'=>'auditor']);
        $this->request($client, 'POST', 'identity/users/'.$operator->id.'/revoke-sessions', 200);
        $this->request($ordinary, 'GET', 'auth/me', 401);
        // A super admin account can never be removed, whoever asks; an admin or agent can.
        $this->request($client, 'DELETE', 'identity/users/'.$id, 403);
        $this->request($client, 'DELETE', 'identity/users/'.$super['data']['id'], 403);
        $this->request($client, 'PATCH', 'identity/users/'.$id, 200, ['role'=>'admin']);
        $this->request($client, 'DELETE', 'identity/users/'.$id, 200);
        $this->request($guest, 'POST', 'auth/login', 401, ['email'=>$values['email'],'password'=>$this->secret]);

        $reader = $this->login($auditor);
        $legacy = $this->request($reader, 'GET', 'auth/me', 200)['data'];
        self::assertSame('admin', $legacy['role']);
        self::assertTrue($legacy['restricted_access']);
        self::assertNotContains('agents.manage', $legacy['permissions']);
        $renamed = $this->request($client, 'PATCH', 'identity/users/'.$auditor->id, 200, ['name'=>'Renamed reviewer']);
        self::assertTrue($renamed['data']['restricted_access']);
        $this->request($reader, 'GET', 'identity/users', 403);
        $audit = $this->request($reader, 'GET', 'identity/audit?per_page=100', 200);
        $entry = collect($audit['data'])->firstWhere('request_id', $created['meta']['request_id']);
        self::assertNotNull($entry);
        self::assertEqualsCanonicalizing(['actor_id','action','scope','resource_id','request_id','created_at','id','details'], array_keys($entry));
        self::assertSame([$admin->id,'identity.user.created','platform',(string) $id], [$entry['actor_id'],$entry['action'],$entry['scope'],$entry['resource_id']]);
        $list = $this->request($client, 'GET', 'identity/users?page=1&per_page=1', 200);
        self::assertCount(1, $list['data']);
        self::assertSame(1, $list['meta']['per_page']);

        $adminCookies = curl_getinfo($client, CURLINFO_COOKIELIST);
        $this->request($client, 'POST', 'auth/logout', 200);
        $replay = $this->client();
        foreach ($adminCookies as $cookie) {
            curl_setopt($replay, CURLOPT_COOKIELIST, $cookie);
        }
        $this->request($replay, 'GET', 'auth/me', 401);
        $fresh = $this->login($operator);
        DB::table('sessions')->where('user_id', $operator->id)->update(['last_activity'=>now()->subMinutes(122)->timestamp]);
        $this->request($fresh, 'GET', 'auth/me', 401);
    }

    private function account(string $role): User
    {
        return User::create(['name'=>'Synthetic '.$role, 'email'=>$role.'@'.$this->suffix, 'password'=>$this->secret, 'platform_role'=>$role])->refresh();
    }

    private function client(): CurlHandle
    {
        $curl = curl_init();
        curl_setopt_array($curl, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'dialer-identity-test/'.$this->suffix,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 8]);

        return $curl;
    }

    private function login(User $user): CurlHandle
    {
        $client = $this->client();
        $this->request($client, 'GET', 'auth/csrf', 200);
        $this->request($client, 'POST', 'auth/login', 200, ['email'=>$user->email,'password'=>$this->secret]);

        return $client;
    }

    private function request(CurlHandle $client, string $method, string $path, int $status, array $input = [], bool $csrf = true): array
    {
        $headers = ['Accept: application/json','Content-Type: application/json', 'X-Request-ID: '.Str::uuid()];
        if ($csrf && $method !== 'GET') {
            foreach (curl_getinfo($client, CURLINFO_COOKIELIST) as $cookie) {
                $parts = explode("\t", $cookie);
                if ($parts[5] === 'XSRF-TOKEN') {
                    $headers[] = 'X-XSRF-TOKEN: '.rawurldecode($parts[6]);
                }
            }
        }
        curl_setopt_array($client, [CURLOPT_URL=>$this->origin.'/api/v1/'.$path, CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_POSTFIELDS=>$method === 'GET' ? null : json_encode((object) $input, JSON_THROW_ON_ERROR),
            CURLOPT_CUSTOMREQUEST=>$method]);
        $responseId = null;
        if (ResponseContract::enabled()) {
            curl_setopt($client, CURLOPT_HEADERFUNCTION, static function (CurlHandle $curl, string $line) use (&$responseId): int {
                if (str_starts_with(strtolower($line), 'x-request-id:')) {
                    $responseId = trim(substr($line, strlen('x-request-id:')));
                }
                return strlen($line);
            });
        }
        $raw = curl_exec($client);
        self::assertIsString($raw);
        $actual = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        if ($actual !== $status) {
            preg_match_all('/"exception_type":"([A-Za-z0-9_\\\\]+)"/', $this->server->getErrorOutput(), $matches);
            self::fail($method.' '.$path.' returned '.$actual.' instead of '.$status.'. Error types: '.implode(', ', array_unique($matches[1])));
        }
        if (ResponseContract::enabled()) {
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/'.$path, $method));
            ResponseContract::verify(
                $method, $route->uri(), $actual, curl_getinfo($client, CURLINFO_CONTENT_TYPE), $responseId, $raw,
            );
        }
        self::assertSame($status, $actual);
        self::assertFalse(str_contains($raw, $this->secret), 'Unexpected private data in response.');
        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }
}
