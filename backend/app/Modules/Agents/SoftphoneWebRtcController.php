<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

/**
 * Hands the browser phone its connection details. Only the member whose softphone extension is the configured
 * browser extension receives the secret, and only while live calling through the call server is switched on.
 */
final class SoftphoneWebRtcController
{
    public function __invoke(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $assigned = $extensions->resolve($organization, (int) $request->user()->getKey());
        $secret = (string) config('dialer.softphone.secret');
        $available = config('dialer.call_provider') === 'asterisk' && $secret !== ''
            && $assigned !== null && (string) $assigned['number'] === (string) config('dialer.softphone.extension');
        $url = (string) config('dialer.softphone.websocket_url');
        if ($url === '') {
            $url = ($request->isSecure() ? 'wss://' : 'ws://').$request->getHttpHost().'/ws';
        }

        return ApiResponse::success($request, [
            'available' => $available,
            'server' => $available ? $url : null,
            'extension' => $available ? (string) $assigned['number'] : null,
            'username' => $available ? (string) $assigned['number'] : null,
            'password' => $available ? $secret : null,
        ])->header('Cache-Control', 'no-store');
    }
}
