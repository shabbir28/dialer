<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class TwoFactorController
{
    public function show(Request $request): JsonResponse
    {
        IdentityInput::read($request, []);
        $user = $request->user();

        return ApiResponse::success($request, [
            'enabled' => TwoFactor::enabled($user),
            'pending_setup' => $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null,
            'recovery_codes_remaining' => count(json_decode((string) $user->two_factor_recovery_codes, true) ?: []),
        ]);
    }

    public function setup(Request $request): JsonResponse
    {
        $input = IdentityInput::read($request, ['password' => ['required', 'string', 'max:255']]);
        $user = $request->user();
        $this->confirmPassword($user, $input['password']);
        abort_if(TwoFactor::enabled($user), 409, 'Two-factor authentication is already on.');
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => Crypt::encryptString($secret), 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_step' => null])->save();

        return ApiResponse::success($request, ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email)]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $input = IdentityInput::read($request, ['code' => ['required', 'string', 'max:32']]);
        $user = $request->user();
        abort_if($user->two_factor_secret === null || TwoFactor::enabled($user), 409, 'Start setup first.');
        $step = Totp::verify(Crypt::decryptString($user->two_factor_secret), trim($input['code']));
        if ($step === null) {
            throw ValidationException::withMessages(['code' => ['That code is not valid.']]);
        }
        [$plain, $hashes] = TwoFactor::recoveryCodes();
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $hashes, 'two_factor_last_step' => $step])->save();
        AuditTrail::record($request, 'identity.two-factor.enabled', 'platform', $user->id);

        return ApiResponse::success($request, ['recovery_codes' => $plain]);
    }

    public function disable(Request $request): JsonResponse
    {
        $input = IdentityInput::read($request, ['password' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:32']]);
        $user = $request->user();
        $this->confirmPassword($user, $input['password']);
        abort_unless(TwoFactor::enabled($user), 409, 'Two-factor authentication is not on.');
        if (! TwoFactor::check($user, $input['code'])) {
            throw ValidationException::withMessages(['code' => ['That code is not valid.']]);
        }
        TwoFactor::clear($user);
        AuditTrail::record($request, 'identity.two-factor.disabled', 'platform', $user->id);

        return ApiResponse::success($request, ['enabled' => false]);
    }

    /** An administrator clears the factor for someone who lost their device; their sessions end. */
    public function reset(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);
        $actor = $request->user();
        abort_unless($actor->hasPermission('identity.users.manage') || $actor->hasPermission('identity.users.reset_two_factor'), 403);
        $target = User::query()->whereNull('deleted_at')->find($user);
        abort_unless($target, 404);
        if (! $actor->hasPermission('identity.users.manage')) {
            abort_unless(User::query()->visibleInIdentityDirectory($actor)->whereKey($target->id)->exists(), 404);
        }
        Gate::forUser($actor)->authorize('resetTwoFactor', $target);
        TwoFactor::clear($target);
        $target->forceFill(['session_version' => $target->session_version + 1])->save();
        AuditTrail::record($request, 'identity.two-factor.reset', 'platform', $target->id);

        return ApiResponse::success($request, ['reset' => true]);
    }

    private function confirmPassword(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => ['The password is not correct.']]);
        }
    }
}
