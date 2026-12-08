<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;

/**
 * Hands the browser phone its connection details. Every member with an enabled softphone extension gets
 * a browser-phone endpoint of their own, created on first use, and only while live calling through the call server is on.
 */
final class SoftphoneWebRtcController
{
    public function __invoke(SoftphoneRequest $request, int $organization, SoftphoneExtension $extensions, WebRtcEndpoints $endpoints, AgentDialerPolicy $dialer): JsonResponse
    {
        abort_if($request->user()->isAgent(), 403);
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $assigned = $extensions->resolve($organization, (int) $request->user()->getKey());
        $number = $assigned === null ? '' : (string) $assigned['number'];
        $available = config('dialer.call_provider') === 'asterisk' && ! $dialer->state($organization, $request->user())['paused']
            && $endpoints->supports($number) && $endpoints->ensure($number);
        $url = (string) config('dialer.softphone.websocket_url');
        if ($url === '') {
            $url = ($request->isSecure() ? 'wss://' : 'ws://').$request->getHttpHost().'/ws';
        }

        return ApiResponse::success($request, [
            'available' => $available,
            'server' => $available ? $url : null,
            'extension' => $available ? (string) $assigned['number'] : null,
            'username' => $available ? (string) $assigned['number'] : null,
            'password' => $available ? $endpoints->secret($number) : null,
        ])->header('Cache-Control', 'no-store');
    }
}
