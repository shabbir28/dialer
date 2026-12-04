<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Identity\RequireCurrentSession;
use App\Modules\Identity\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SessionValidityTest extends TestCase
{
    public static function invalid(): array
    {
        return [[-1, 4, true], [60, 3, true], [60, 4, false]];
    }

    #[DataProvider('invalid')]
    public function test_invalid_sessions_are_ended(int $seconds, int $version, bool $active): void
    {
        $user = new User();
        $user->forceFill(['id'=>1, 'active'=>$active, 'session_version'=>4]);
        $request = Request::create('/api/v1/auth/me');
        $request->setUserResolver(static fn () => $user);
        $session = new Store('synthetic-test', new ArraySessionHandler(30));
        $session->start();
        $session->put(['identity.version'=>$version,'identity.expires_at'=>now()->addSeconds($seconds)->timestamp]);
        $request->setLaravelSession($session);
        Auth::shouldReceive('guard->logout')->once();
        $this->expectException(AuthenticationException::class);
        (new RequireCurrentSession())->handle($request, fn () => self::fail('An invalid session reached a protected route.'));
    }
}
