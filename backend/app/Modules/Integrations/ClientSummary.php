<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\ProbeRequest;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class ClientSummary
{
    public function __invoke(ProbeRequest $request, int $organization): JsonResponse
    {
        $user=$request->user();
        $token=$user->currentAccessToken();
        abort_unless($user->active && $user->suspended_at === null && $user->hasPermission('integrations.read') && $token instanceof ClientToken && $token->can('integration.summary.read'),403);
        abort_unless((int)$token->organization_id===$organization,404);
        DirectoryAccess::scope($user,$organization);
        return ApiResponse::success($request,['organization_id'=>$organization,'source'=>'synthetic',
            'call_count'=>DB::table('call_records')->where('organization_id',$organization)->count()]);
    }
}
