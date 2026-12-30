<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Compliance\ContactEligibility;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\LeadSnapshotReader;
use App\Modules\Workspace\ResourcePreferences;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use App\Modules\Campaigns\CampaignAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

final class LeadController
{
    public function __construct(
        private DirectoryAccess $access,
        private LeadImport $imports,
        private LeadSnapshotReader $provider,
        private ResourcePreferences $preferences,
        private LeadWorkspaceRead $workspace,
    ) {}

    private function listIn(int $organization, int $id): LeadList
    {
        $list = LeadList::where('organization_id', $organization)->findOrFail($id);
        $campaign = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-preferences')
            ->where('name', (string) $list->id)->value('fields->campaign_id');
        // A list linked to a campaign the member cannot see is treated as missing.
        abort_unless(app(CampaignAccess::class)->allows(request()->user(), $organization, $campaign), 404);
        return $list;
    }

    /** Hide lists linked to campaigns outside the member's campaign access. */
    private function visibleLists($query, int $organization)
    {
        $ids = app(CampaignAccess::class)->ids(request()->user(), $organization);
        if ($ids === null) {
            return $query;
        }
        return $query->whereNotExists(function ($sub) use ($organization, $ids): void {
            $sub->selectRaw('1')->from('configuration_records as cr')->where('cr.organization_id', $organization)
                ->where('cr.kind', 'list-preferences')->whereNull('cr.deleted_at')->whereRaw('cr.name = lead_lists.id::text')
                ->whereRaw("(cr.fields->>'campaign_id') is not null");
            if ($ids !== []) {
                $sub->whereRaw("(cr.fields->>'campaign_id')::bigint not in (".implode(',', array_map('intval', $ids)).')');
            }
        });
    }

    public function lists(LeadsRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page=$this->visibleLists(LeadList::where('organization_id',$organization)->when($request->boolean('include_archived'),fn ($query)=>$query->withTrashed()),$organization)
            ->orderBy('id')->paginate($request->integer('per_page',25));
        if ($request->routeIs('key.*')) return ApiResponse::page($request,$page);
        $ids=$page->getCollection()->pluck('id');
        $counts=LeadRecord::where('organization_id',$organization)->whereIn('list_id',$ids)
            ->selectRaw('list_id, count(*) as total')->groupBy('list_id')->pluck('total','list_id');
        $preferences=ConfigurationRecord::where('organization_id',$organization)->where('kind','list-preferences')
            ->whereIn('name',$ids->map(fn($id)=>(string)$id))->get()->keyBy('name');
        $campaigns=$request->user()->hasPermission('campaigns.read') ? DB::table('campaigns')->where('organization_id',$organization)
            ->whereIn('id',$preferences->map(fn($row)=>$row->fields['campaign_id']??null)->filter())->whereNull('archived_at')->pluck('name','id') : collect();
        $vendors=$request->user()->hasPermission('leads.read') ? DB::table('configuration_records')->where('organization_id',$organization)->where('kind','lead-vendors')->whereNull('deleted_at')
            ->whereIn('id',$preferences->map(fn($row)=>$row->fields['vendor_id']??null)->filter())->pluck('name','id') : collect();
        $callTimes=ConfigurationRecord::where('organization_id',$organization)->where('kind','list-vicidial')
            ->whereIn('name',$ids->map(fn($id)=>(string)$id))->get()->keyBy('name');
        $dials=app(ListDialStats::class)->read($organization,$ids);
        $consents=$ids->isEmpty()?collect():ConfigurationRecord::where('organization_id',$organization)->where('kind',ListConsent::KIND)
            ->whereIn('name',$ids->map(fn($id)=>(string)$id))->get()->keyBy('name');
        return ApiResponse::page($request,$page,function ($list) use ($counts,$preferences,$campaigns,$vendors,$callTimes,$dials,$consents) {
            $fields=$preferences->get($list->id)?->fields??[];
            return [...$list->toArray(),'summary'=>['leads'=>(int)$counts->get($list->id,0),'active'=>$fields['active']??null,'dial_order'=>$fields['pick_order']??'top','consent'=>ListConsent::summary($consents->get((string)$list->id)),
                'archived'=>$list->trashed(),'call_time'=>$callTimes->get($list->id)?->fields['local_call_time']??'campaign',
                'dialed'=>min((int)$counts->get($list->id,0),$dials[$list->id]['dialed']??0),'last_call_at'=>$dials[$list->id]['last_call']??null,'description'=>$fields['description']??null,'timezone_from'=>$fields['timezone_from']??null,
                'timezone'=>$fields['timezone']??null,'campaign'=>$campaigns->get($fields['campaign_id']??0),'vendor'=>$vendors->get($fields['vendor_id']??0),
                'vendor_id'=>$vendors->has($fields['vendor_id']??0) ? $fields['vendor_id'] : null,
                'campaign_id'=>$campaigns->has($fields['campaign_id']??0) ? $fields['campaign_id'] : null]];
        });
    }

    /** The List ID a new list gets when none is typed: the next free ID from 1001, as createList picks it. */
    public function nextListId(LeadsRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, ['list_id' => max(1000, (int) DB::table('lead_lists')->max('id')) + 1]);
    }

    public function createList(LeadsRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change(
            $request,
            $organization,
            'manage',
            'leads.list.created',
            function () use ($request, $organization) {
                $list = new LeadList([
                    'name' => $request->validated('name'),
                    'fields' => $request->validated('fields', []),
                ]);
                $list->organization_id = $organization;
                if (! $request->routeIs('key.*')) {
                    // Lists made on the screens carry VICIdial-style List IDs: the one asked for, else the next free ID from 1001.
                    DB::statement('select pg_advisory_xact_lock(1001)');
                    $list->id = $request->validated('list_id') ?? max(1000, (int) DB::table('lead_lists')->max('id')) + 1;
                }
                $list->save();
                if (! $request->routeIs('key.*')) {
                    DB::statement("select setval(pg_get_serial_sequence('lead_lists', 'id'), greatest((select max(id) from lead_lists), (select last_value from lead_lists_id_seq)))");
                }
                if ($request->has('settings')) {
                    $this->preferences->save($request->user(), $organization, 'list', $list->id, 0, $request->validated('settings'));
                }
                return $list->toArray();
            },
        );
        return ApiResponse::success($request, $data, 201);
    }

    public function rename(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        return ApiResponse::success(
            $request,
            $this->access->change($request, $organization, 'manage', 'leads.list.renamed', function () use (
                $request,
                $organization,
                $list,
            ) {
                $model = $this->listIn($organization, $list);
                $model->update(['name' => $request->validated('name')]);
                return $model->toArray();
            }),
        );
    }

    public function archiveList(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        return ApiResponse::success(
            $request,
            $this->access->change($request, $organization, 'manage', 'leads.list.archived', function () use (
                $organization,
                $list,
            ) {
                $this->listIn($organization, $list)->delete();
                return ['id' => $list, 'archived' => true];
            }),
        );
    }

    /**
     * Deletes a list for good, with its leads, callbacks, dispositions and settings. Only a list that is not being dialed (Active off) can go;
     * calls already made keep their history, only their link to the removed leads is cleared.
     */
    public function destroyList(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        return ApiResponse::success(
            $request,
            $this->access->change($request, $organization, 'manage', 'leads.list.deleted', function () use ($organization, $list): array {
                $model = LeadList::withTrashed()->where('organization_id', $organization)->findOrFail($list);
                $campaign = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-preferences')->where('name', (string) $list)->value('fields->campaign_id');
                abort_unless(app(CampaignAccess::class)->allows(request()->user(), $organization, $campaign), 404);
                $dialing = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-preferences')->where('name', (string) $list)->get()
                    ->contains(fn ($row): bool => is_numeric($row->fields['campaign_id'] ?? null) && ($row->fields['active'] ?? true) !== false);
                if ($dialing) {
                    throw ValidationException::withMessages(['confirm' => ['Switch the list off (Active) before deleting it.']]);
                }
                $leads = DB::transaction(function () use ($organization, $list, $model): int {
                    DB::table('requested_callbacks')->where('organization_id', $organization)->where('list_id', $list)->delete();
                    DB::table('call_dispositions')->where('organization_id', $organization)->where('list_id', $list)->delete();
                    DB::table('lead_import_reviews')->where('list_id', $list)->delete();
                    // Dial attempts keep their row for the history of calls; only the link to the removed lead goes.
                    DB::table('auto_dial_attempts')->where('organization_id', $organization)->whereIn('lead_record_id', DB::table('lead_records')->where('list_id', $list)->select('id'))->update(['lead_record_id' => null]);
                    $count = DB::table('lead_records')->where('organization_id', $organization)->where('list_id', $list)->delete();
                    ConfigurationRecord::where('organization_id', $organization)->where('kind', 'like', 'list-%')->where('name', (string) $list)->forceDelete();
                    $model->forceDelete();

                    return $count;
                });

                return ['id' => $list, 'deleted' => true, 'leads' => $leads];
            }),
        );
    }

    public function records(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $this->visibleLists(LeadList::where('organization_id', $organization)->when($request->boolean('include_archived'),fn ($query)=>$query->withTrashed()),$organization)->findOrFail($list);
        return ApiResponse::page(
            $request,
            LeadRecord::where('list_id', $list)->orderBy('id')->paginate($request->integer('per_page', 25)),
        );
    }

    public function search(LeadsRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $rows = LeadRecord::query()->join('lead_lists', 'lead_lists.id', '=', 'lead_records.list_id')
            ->where('lead_lists.organization_id', $organization)->whereNull('lead_lists.deleted_at');
        $rows = $this->visibleLists($rows, $organization);
        if ($request->has('q')) {
            $query = $request->validated('q');
            $rows->where(function ($rows) use ($query): void {
                $rows->whereRaw('strpos(lower(lead_records.subject_ref), lower(?)) > 0', [$query])
                    ->orWhereRaw('strpos(lower(lead_lists.name), lower(?)) > 0', [$query]);
            });
        }
        if ($request->has('lead_id')) {
            $rows->where('lead_records.id', $request->integer('lead_id'));
        }
        if ($request->has('list_id')) {
            $rows->where('lead_records.list_id', $request->integer('list_id'));
        }
        $alsoAlternate = $request->boolean('alt_phone_search');
        foreach ([...LeadsRequest::SEARCH_ATTRIBUTES, ...LeadsRequest::EXTRA_SEARCH] as $key) {
            if (!$request->has($key)) continue;
            $value = $request->validated($key);
            if (in_array($key,['phone_number','alt_phone'],true)) {
                $number = preg_replace('/[^0-9]/','',$value);
                if ($number !== '' && $key === 'phone_number' && $alsoAlternate) {   // VICIdial "Alt. Phone search": the number may be the alternate or address-3 phone too
                    $rows->whereRaw("(strpos(regexp_replace(lead_records.attributes ->> 'phone_number', '[^0-9]', '', 'g'), ?) > 0 or strpos(regexp_replace(lead_records.attributes ->> 'alt_phone', '[^0-9]', '', 'g'), ?) > 0)",[$number,$number]);
                    continue;
                }
                if ($number !== '') {
                    $rows->whereRaw("strpos(regexp_replace(lead_records.attributes ->> ?, '[^0-9]', '', 'g'), ?) > 0",[$key,$number]);
                    continue;
                }
            }
            $rows->whereRaw('strpos(lower(lead_records.attributes ->> ?), lower(?)) > 0', [$key,$value]);
        }
        $rows->orderBy('lead_records.id')->select('lead_records.id', 'subject_ref', 'lead_lists.name as list_name', 'provenance');
        if ($request->input('view') !== 'workspace') return ApiResponse::page($request,$rows->paginate($request->integer('per_page',25)));
        $page = $rows->addSelect('lead_records.list_id','lead_records.attributes')->paginate($request->integer('per_page',25));
        $summaries = $this->workspace->summaries($request->user(),$organization,$page->items());
        return ApiResponse::page($request,$page,static fn ($lead)=>[
            'id'=>$lead->id,'subject_ref'=>$lead->subject_ref,'list_name'=>$lead->list_name,'provenance'=>$lead->provenance,
            'workspace'=>$summaries[$lead->id],
        ]);
    }

    public function show(LeadsRequest $request, int $organization, int $list, int $lead): JsonResponse
    {
        DirectoryAccess::scope($request->user(),$organization);
        $parent = $this->listIn($organization,$list);
        $record = LeadRecord::where('organization_id',$organization)->where('list_id',$list)->findOrFail($lead);
        return ApiResponse::success($request,$this->workspace->details($request->user(),$organization,$parent,$record));
    }

    public function createRecord(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        return $this->saveRecord($request, $organization, $list, null);
    }

    public function edit(LeadsRequest $request, int $organization, int $list, int $lead): JsonResponse
    {
        return $this->saveRecord($request, $organization, $list, $lead);
    }

    private function saveRecord(LeadsRequest $request, int $organization, int $list, ?int $id): JsonResponse
    {
        $data = $this->access->change(
            $request,
            $organization,
            'manage',
            'leads.record.saved',
            function () use ($request, $organization, $list, $id) {
                $parent = $this->listIn($organization, $list);
                $attributes = $request->validated('attributes', []);
                if (array_diff(array_keys($attributes), $parent->fields)) {
                    throw ValidationException::withMessages([
                        'attributes' => ['Use only custom fields declared on this list.'],
                    ]);
                }
                $lead =
                    $id === null
                        ? new LeadRecord($request->safe()->only(['subject_ref', 'provenance']))
                        : LeadRecord::where('list_id', $list)->findOrFail($id);
                if (
                    $id === null &&
                    ContactEligibility::isSuppressed($organization, $lead->subject_ref)
                ) {
                    throw ValidationException::withMessages([
                        'subject_ref' => ['The subject is suppressed.'],
                    ]);
                }
                $lead->organization_id = $organization;
                $lead->list_id = $list;
                $attributes=LeadFieldRules::apply(LeadFieldRules::forList($parent),$attributes,
                    $id===null?null:(array)$lead->getAttribute('attributes'),$request->user()->platform_role==='admin');
                $lead->setAttribute('attributes', (object) $attributes);
                $lead->save();
                return $lead->toArray();
            },
        );
        return ApiResponse::success($request, $data, $id === null ? 201 : 200);
    }

    public function archiveRecord(
        LeadsRequest $request,
        int $organization,
        int $list,
        int $lead,
    ): JsonResponse {
        return ApiResponse::success(
            $request,
            $this->access->change(
                $request,
                $organization,
                'manage',
                'leads.record.archived',
                function () use ($organization, $list, $lead) {
                    $this->listIn($organization, $list);
                    LeadRecord::where('list_id', $list)->findOrFail($lead)->delete();
                    return ['id' => $lead, 'archived' => true];
                },
            ),
        );
    }

    public function import(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        $apply = $request->validated('mode') === 'apply';
        $run = fn() => $this->imports->review(
            $this->listIn($organization, $list),
            $request->validated('csv'),
            $request->validated('provenance'),
            $apply,
            $request->user()->id,
            $request->user()->platform_role==='admin',
        );
        if ($apply) {
            $report = $this->access->change($request, $organization, 'manage', 'leads.import.applied', $run);
        } else {
            DirectoryAccess::scope($request->user(), $organization, 'manage');
            $report = $run();
        }
        return ApiResponse::success($request, $report);
    }

    public function comparison(LeadsRequest $request, int $organization, int $list): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $this->listIn($organization, $list);
        $snapshot = $this->provider->leads($organization);
        $observations = array_column($snapshot['rows'], 'attributes', 'subject_ref');
        $diff = [];
        $total = 0;
        $add = function (string $ref, string $reason) use (&$diff, &$total): void {
            $total++;
            if (count($diff) < 100) {
                $diff[] = ['subject_ref' => $ref, 'reason' => $reason];
            }
        };
        foreach (LeadRecord::where('list_id', $list)->lazyById(100) as $lead) {
            if (!array_key_exists($lead->subject_ref, $observations)) {
                $add($lead->subject_ref, 'local_only');
            } elseif ((array) $lead->getAttribute('attributes') != $observations[$lead->subject_ref]) {
                $add($lead->subject_ref, 'attributes_differ');
            }
            unset($observations[$lead->subject_ref]);
        }
        foreach (array_keys($observations) as $ref) {
            $add($ref, 'provider_only');
        }
        return ApiResponse::success($request, [
            'source' => $snapshot['source'],
            'observed_at' => $snapshot['observed_at'],
            'capability' => 'fixture',
            'differences' => $diff,
            'total_differences' => $total,
        ]);
    }
}
