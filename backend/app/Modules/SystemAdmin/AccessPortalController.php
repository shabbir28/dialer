<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\AuditTrail;
use App\Modules\Identity\LoginHistory;
use App\Modules\Identity\TwoFactor;
use App\Modules\Identity\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The access link (/access/<token>), as ViciBox's Dynamic Portal: someone on a network outside the IP allowlist opens the secret link,
 * a super admin signs in there (email, password and, when they use it, their two-step code), and that network is added to the
 * allowlist for good, with a note of who added it and when. A wrong token answers 404 like any missing page. A network gets
 * ATTEMPTS tries every DECAY_SECONDS, and all networks together GLOBAL_ATTEMPTS, so the link cannot be used to guess passwords.
 */
final class AccessPortalController
{
    private const ATTEMPTS = 5;
    private const GLOBAL_ATTEMPTS = 30;
    private const DECAY_SECONDS = 900;
    /** The page sends the browser on to the sign-in page after this many seconds. */
    private const REDIRECT_SECONDS = 5;

    public function __invoke(Request $request, string $token): Response
    {
        $policy = IpAccessPolicy::current();
        abort_unless($policy->portalAccepts($token), 404);
        $peer = IpAccessPolicy::peer($request);
        abort_if($peer === null, 404);
        if ($request->isMethod('GET')) {
            return $this->page($peer, $policy->permits($peer) && $policy->enabled ? 'This network is already allowed.' : null, false);
        }

        $mine = 'access-portal:'.$peer;
        if (RateLimiter::tooManyAttempts($mine, self::ATTEMPTS) || RateLimiter::tooManyAttempts('access-portal:all', self::GLOBAL_ATTEMPTS)) {
            return $this->page($peer, 'Too many attempts. Try again in 15 minutes.', false, 429);
        }
        RateLimiter::hit($mine, self::DECAY_SECONDS);
        RateLimiter::hit('access-portal:all', self::DECAY_SECONDS);

        $email = trim((string) $request->input('email', ''));
        $password = (string) $request->input('password', '');
        $code = preg_replace('/\s+/', '', (string) $request->input('code', '')) ?? '';
        if ($email === '' || $password === '' || strlen($email) > 254 || strlen($password) > 255 || strlen($code) > 32) {
            return $this->page($peer, 'Enter the super admin email and password.', false);
        }
        $guard = Auth::guard('web');
        if (! $guard->validate(['email' => $email, 'password' => $password, 'active' => true, 'suspended_at' => null])) {
            LoginHistory::record($request, User::query()->where('email', $email)->value('id'), 'failed');

            return $this->page($peer, 'Not allowed.', false);
        }
        /** @var User $user */
        $user = $guard->getLastAttempted();
        if (! $user->isSuperAdmin()) {
            LoginHistory::record($request, $user->id, 'failed');

            return $this->page($peer, 'Not allowed.', false);
        }
        if (TwoFactor::enabled($user) && ($code === '' || ! TwoFactor::check($user, $code))) {
            LoginHistory::record($request, $user->id, $code === '' ? 'code_requested' : 'code_failed');

            // The form has no code field; it shows one only to a super admin who switched two-step sign-in on.
            return $this->page($peer, $code === '' ? 'Enter your two-step code too.' : 'That code is not valid.', false, 200, true);
        }

        $zone = \App\Modules\CallTimes\CallTimeSchedule::organizationZone((int) (DB::table('organization_memberships')->where('user_id', $user->id)->min('organization_id') ?? 0));
        $note = mb_substr('Access link · '.$user->name.' · '.now($zone)->format('d M Y H:i'), 0, 80);
        $added = DB::transaction(function () use ($peer, $note, $user, $request): bool {
            $policy = IpAccessPolicy::current(true);
            $before = $policy->addresses;
            if (! $policy->allowFromPortal($peer, $note)) {
                return false;
            }
            if ($policy->addresses !== $before) {
                AuditTrail::recordFor($user->id, 'security.ip_allowlist.access_link_used', 'security', 1, ApiResponse::requestId($request), ['ip' => $peer]);
            }

            return true;
        }, 3);
        if (! $added) {
            return $this->page($peer, 'The allowlist is full (128 addresses). Remove one on the Security page first.', false);
        }
        RateLimiter::clear($mine);

        return $this->page($peer, null, true);
    }

    private function page(string $ip, ?string $message, bool $granted, int $status = 200, bool $askCode = false): Response
    {
        $e = fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = $granted
            ? '<div class="ok" role="status"><b>Access granted</b><p>This network ('.$e($ip).') is now on the allowlist.</p>'
              .'<p>Opening the sign-in page in <span id="n">'.self::REDIRECT_SECONDS.'</span> seconds…</p><a href="/sign-in">Open it now</a></div>'
            : ($message === null ? '' : '<p class="msg" role="alert">'.$e($message).'</p>')
              .'<form method="post" autocomplete="off">'
              .'<label>Super admin email<input name="email" type="email" required maxlength="254" autocomplete="username" autofocus></label>'
              .'<label>Password<input name="password" type="password" required maxlength="255" autocomplete="current-password"></label>'
              .($askCode ? '<label>Two-step code<input name="code" inputmode="numeric" maxlength="32" autocomplete="one-time-code" required></label>' : '')
              .'<button type="submit">Allow this network</button></form>';
        $refresh = $granted ? '<meta http-equiv="refresh" content="'.self::REDIRECT_SECONDS.';url=/sign-in">' : '';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex,nofollow">'.$refresh.'<title>Access</title><style>'
            .':root{color-scheme:light dark;--accent:#23808f}*{box-sizing:border-box}'
            .'body{margin:0;min-height:100vh;display:grid;place-items:center;font:14px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif;background:#eef2f4;color:#15232a}'
            .'main{width:min(380px,calc(100vw - 32px));background:#fff;border:1px solid #dbe3e7;border-radius:14px;padding:24px;box-shadow:0 8px 30px rgb(0 0 0/.06)}'
            .'h1{margin:0 0 4px;font-size:18px}.ip{margin:0 0 18px;color:#5b6b73;font-size:12.5px}.ip code{font:600 12.5px ui-monospace,Consolas,monospace;color:#15232a}'
            .'form{display:grid;gap:12px}label{display:grid;gap:5px;font-size:12px;font-weight:600;color:#3d4b52}small{font-weight:400;color:#7a8a92}'
            .'input{height:36px;padding:0 10px;border:1px solid #c9d4da;border-radius:8px;font:inherit;background:#fff;color:inherit}'
            .'input:focus{outline:2px solid color-mix(in srgb,var(--accent) 40%,transparent);border-color:var(--accent)}'
            .'button{height:38px;margin-top:4px;border:0;border-radius:8px;background:var(--accent);color:#fff;font:600 14px system-ui,sans-serif;cursor:pointer}'
            .'button:hover{filter:brightness(1.08)}.msg{margin:0 0 14px;padding:8px 10px;border-radius:8px;background:#fdecea;color:#a3261b;font-size:12.5px}'
            .'.ok b{font-size:15px;color:#1f7a50}.ok p{margin:6px 0}.ok a{color:var(--accent);font-weight:600}'
            .'@media (prefers-color-scheme:dark){body{background:#0f1b21;color:#e3ecef}main{background:#16252c;border-color:#24363e}'
            .'.ip,.ip code{color:#9fb0b7}label{color:#c4d1d6}input{background:#0f1b21;border-color:#2c4049}.msg{background:#3a1d1b;color:#f4a89f}.ok b{color:#5ed29a}}'
            .'</style></head><body><main><h1>Allow this network</h1><p class="ip">Your IP <code>'.$e($ip).'</code></p>'.$body.'</main>'
            .($granted ? '<script>let n='.self::REDIRECT_SECONDS.';setInterval(()=>{n=Math.max(0,n-1);document.getElementById("n").textContent=n},1000)</script>' : '')
            .'</body></html>';

        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            // The token is in the address: it must never leave in a Referer header, and the page is never framed.
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
