<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Lists and ends individual sign-ins (browser sessions). Raw session ids never leave the server. */
final class SessionsController
{
    /** The signed-in user's own sessions. */
    public function mine(Request $request): JsonResponse
    {
        return ApiResponse::success($request, $this->rows($request->user()->id, $request->session()->getId()));
    }

    /** End one of your other sessions. The current one is ended by signing out. */
    public function endMine(Request $request, string $handle): JsonResponse
    {
        IdentityInput::read($request, []);
        $row = $this->find($request->user()->id, $handle);
        abort_if($row === null, 404);
        abort_if($row->id === $request->session()->getId(), 422, 'Use Sign out to end this session.');
        DB::table('sessions')->where('id', $row->id)->delete();
        AuditTrail::record($request, 'identity.session.ended', 'platform', $request->user()->id, ['field' => 'own']);

        return ApiResponse::success($request, ['revoked' => true]);
    }

    /** Sign out everywhere except here. */
    public function endOthers(Request $request): JsonResponse
    {
        IdentityInput::read($request, []);
        $count = DB::table('sessions')->where('user_id', $request->user()->id)->where('id', '!=', $request->session()->getId())->delete();
        AuditTrail::record($request, 'identity.session.others_ended', 'platform', $request->user()->id, ['count' => $count]);

        return ApiResponse::success($request, ['revoked' => $count]);
    }

    /** Sessions of one visible user, for an administrator allowed to revoke them. */
    public function ofUser(Request $request, int $user): JsonResponse
    {
        $target = $this->target($request, $user);

        return ApiResponse::success($request, $this->rows($target->id, null));
    }

    public function endForUser(Request $request, int $user, string $handle): JsonResponse
    {
        IdentityInput::read($request, []);
        $target = $this->target($request, $user);
        $row = $this->find($target->id, $handle);
        abort_if($row === null, 404);
        DB::table('sessions')->where('id', $row->id)->delete();
        AuditTrail::record($request, 'identity.session.ended', 'platform', $target->id, ['field' => 'admin']);

        return ApiResponse::success($request, ['revoked' => true]);
    }

    private function target(Request $request, int $user): User
    {
        $target = User::query()->visibleInIdentityDirectory($request->user())->findOrFail($user);
        Gate::authorize('revokeSessions', $target);

        return $target;
    }

    private function handle(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 24);
    }

    private function live(int $userId)
    {
        return DB::table('sessions')->where('user_id', $userId)
            ->where('last_activity', '>', now()->subMinutes((int) config('session.lifetime', 120))->timestamp)->orderByDesc('last_activity');
    }

    private function find(int $userId, string $handle): ?object
    {
        foreach ($this->live($userId)->get(['id']) as $row) {
            if (hash_equals($this->handle($row->id), $handle)) {
                return $row;
            }
        }

        return null;
    }

    private function rows(int $userId, ?string $currentId): array
    {
        return $this->live($userId)->get(['id', 'ip_address', 'user_agent', 'last_activity'])->map(fn ($row) => [
            'id' => $this->handle($row->id),
            'current' => $currentId !== null && $row->id === $currentId,
            'ip_address' => $row->ip_address,
            'device' => self::device((string) $row->user_agent),
            'last_active_at' => Carbon::createFromTimestamp($row->last_activity)->toISOString(),
        ])->all();
    }

    private static function device(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'unknown system',
        };

        return $browser.' on '.$system;
    }
}
