<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class ResourcePreferenceController
{
    public function __construct(private DirectoryAccess $access, private ResourcePreferences $preferences) {}

    public function __invoke(ResourcePreferenceRequest $request, int $organization, int $record): JsonResponse
    {
        $list = $request->routeIs('lists.preferences.*');
        if ($request->isMethod('GET')) {
            DirectoryAccess::scope($request->user(), $organization);
            $kind = $this->preferences->kind($organization, $record, $list, $list);
            abort_if($request->routeIs('key.queues.*') && $kind !== 'queue',404);
            $data = $this->preferences->read($organization, $kind, $record);
        } else {
            $data = $this->access->change($request, $organization, 'manage', ($list ? 'list' : 'inbound').'.preferences.updated',
                function () use ($organization, $record, $list, $request) {
                    $kind = $this->preferences->kind($organization, $record, $list);
                    abort_if($request->routeIs('key.queues.*') && $kind !== 'queue',404);
                    $data = $this->preferences->save($request->user(), $organization, $kind, $record, $request->integer('expected_version'), $request->validated('settings'));
                    if ($list && $request->has('name')) {
                        \App\Modules\Leads\LeadList::where('organization_id',$organization)->whereKey($record)
                            ->update(['name'=>$request->validated('name')]);
                    }
                    if (!$list && $request->filled('code')) {
                        $row = DB::table('inbound_destinations')->where('organization_id', $organization)->where('id', $record)->where('kind', 'did')->first();
                        if ($row !== null && $row->code !== $request->validated('code')) {
                            $uses = app(\App\Modules\Inbound\NumberUsage::class)->reasons($organization, $row);
                            if ($uses !== []) {
                                throw \Illuminate\Validation\ValidationException::withMessages(['code' => ['The number cannot be changed yet: '.implode('; ', $uses).'.']]);
                            }
                            if (DB::table('inbound_destinations')->where('organization_id', $organization)->where('code', $request->validated('code'))->exists()) {
                                throw \Illuminate\Validation\ValidationException::withMessages(['code' => ['This number is already in the inventory.']]);
                            }
                            DB::table('inbound_destinations')->where('id', $record)->update(['code' => $request->validated('code')]);
                            if (config('dialer.softphone.did_routes_file') !== '') {
                                DB::afterCommit(static fn () => app(\App\Modules\Agents\ExtensionRouting::class)->sync());
                            }
                        }
                    }
                    if (!$list && $request->has('name')) {
                        DB::table('inbound_destinations')->where('organization_id',$organization)->where('id',$record)
                            ->update(['name'=>$request->validated('name')]);
                    }
                    return ['id'=>$record,...$data];
                });
            unset($data['id']);
        }
        return ApiResponse::success($request, $data);
    }
}
