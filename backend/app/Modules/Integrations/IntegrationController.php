<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use App\Modules\Calls\CallRecord;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class IntegrationController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function clients(IntegrationRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        return ApiResponse::page($request,ClientToken::where('organization_id',$organization)->orderByDesc('id')
            ->paginate($request->integer('per_page',25)),fn ($token)=>$token->toArray());
    }

    public function issue(IntegrationRequest $request, int $organization): JsonResponse
    {
        $client = $this->access->change($request,$organization,'own','integration.client.issued',function () use ($request,$organization): array {
            $permissions = $request->validated('permissions');
            $prefix = $permissions === null ? null : 'ck_'.bin2hex(random_bytes(5));
            $plain = $prefix === null ? $request->user()->generateTokenString() : $prefix.'_'.bin2hex(random_bytes(24));
            $token = $request->user()->tokens()->create(['organization_id'=>$organization,'token'=>hash('sha256',$plain),'prefix'=>$prefix,
                'name'=>$request->validated('name'),'abilities'=>$permissions ?? ['integration.summary.read','organizations.read'],
                'expires_at'=>now()->addDays($request->integer('expires_days'))]);
            return [...$token->toArray(),'secret'=>$prefix === null ? $token->id.'|'.$plain : $plain];
        });
        return ApiResponse::success($request,$client,201);
    }

    public function revoke(IntegrationRequest $request, int $organization, int $client): JsonResponse
    {
        $result = $this->access->change($request,$organization,'own','integration.client.revoked',function () use ($organization,$client): array {
            ClientToken::where('organization_id',$organization)->whereKey($client)->firstOrFail()->delete();
            return ['id'=>$client,'revoked'=>true];
        });
        return ApiResponse::success($request,$result);
    }

    public function updatePermissions(IntegrationRequest $request, int $organization, int $client): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'own', 'integration.client.permissions_changed',
            function () use ($organization, $client, $request): array {
                $token = ClientToken::where('organization_id', $organization)->lockForUpdate()->findOrFail($client);
                $token->update(['abilities' => $request->validated('permissions')]);
                return $token->toArray();
            });
        return ApiResponse::success($request, $result);
    }

    public function subscriptions(IntegrationRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        return ApiResponse::page($request,Subscription::where('organization_id',$organization)->orderBy('id')->paginate($request->integer('per_page',25)));
    }

    public function createSubscription(IntegrationRequest $request, int $organization): JsonResponse
    {
        $result=$this->access->change($request,$organization,'manage','integration.subscription.created',fn ()=>
            Subscription::create(['organization_id'=>$organization,'name'=>$request->validated('name'),'signing_key'=>bin2hex(random_bytes(32))])->toArray());
        return ApiResponse::success($request,$result,201);
    }

    public function deliveries(IntegrationRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        $rows = DB::table('integration_deliveries as d')->join('integration_subscriptions as s','s.id','=','d.subscription_id')
            ->where('s.organization_id',$organization)->select('d.*')->orderByDesc('d.id')->paginate($request->integer('per_page',25));
        return ApiResponse::page($request,$rows);
    }

    public function enqueue(IntegrationRequest $request, int $organization, int $subscription): JsonResponse
    {
        $row=$this->access->change($request,$organization,'manage','integration.event.queued',function () use ($request,$organization,$subscription): array {
            Subscription::where('organization_id',$organization)->whereKey($subscription)->firstOrFail();
            $call=CallRecord::where('organization_id',$organization)->whereKey($request->integer('call_id'))->firstOrFail();
            abort_unless(!$call->has_gaps && $call->ended_at,409);
            $query=DB::table('integration_deliveries')->where('subscription_id',$subscription)->where('call_id',$call->id);
            if ($existing=(clone $query)->first()) {
                return (array)$existing;
            }
            $query->insert(['subscription_id'=>$subscription,'call_id'=>$call->id,'event_id'=>(string)Str::uuid(),
                'state'=>'pending','attempts'=>0,'created_at'=>now(),'updated_at'=>now()]);
            return (array)$query->firstOrFail();
        });
        if (in_array($row['state'],['pending','retryable'],true)) {
            DeliverSyntheticEvent::dispatch($row['id'],$request->user()->id)->afterCommit();
        }
        return ApiResponse::success($request,(array)DB::table('integration_deliveries')->find($row['id']),202);
    }

    public function mappings(IntegrationRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        $page=DB::table('integration_mappings')->where('organization_id',$organization)->orderBy('id')->paginate($request->integer('per_page',25));
        return ApiResponse::page($request,$page,fn ($row)=>[...(array)$row,'fields'=>json_decode($row->fields,true,flags:JSON_THROW_ON_ERROR)]);
    }

    public function createMapping(IntegrationRequest $request, int $organization): JsonResponse
    {
        $result=$this->access->change($request,$organization,'manage','integration.mapping.created',function () use ($request,$organization): array {
            $data=$request->validated();
            $id=DB::table('integration_mappings')->insertGetId([...$data,'organization_id'=>$organization,
                'fields'=>json_encode($data['fields'],JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
            return ['id'=>$id,'organization_id'=>$organization,...$data];
        });
        return ApiResponse::success($request,$result,201);
    }

    public function preview(IntegrationRequest $request,int $organization,int $mapping): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        $row=DB::table('integration_mappings')->where('organization_id',$organization)->where('id',$mapping)->firstOrFail();
        $fields=json_decode($row->fields,true,flags:JSON_THROW_ON_ERROR);
        $map=$row->direction==='import'?array_flip($fields):$fields;
        $source=$request->validated('record');
        if(array_diff_key($source,$map) || array_diff_key($map,$source)) {
            throw ValidationException::withMessages(['record'=>['Supply exactly the approved source fields.']]);
        }
        $normalized=[];
        foreach ($map as $from=>$to) {
            $normalized[$to]=$source[$from];
        }
        return ApiResponse::success($request,['direction'=>$row->direction,'record'=>$normalized,'source'=>'synthetic']);
    }
}
