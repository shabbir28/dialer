<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Compliance\ContactEligibility;
use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LeadWorkspaceRead
{
    public function summaries(User $actor, int $organization, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn ($lead) => $lead->id, $rows);
        $subjects = array_map(static fn ($lead) => $lead->subject_ref, $rows);
        $updates = $this->edits($organization)->whereIn('resource_id', array_map(strval(...), $ids))
            ->selectRaw('resource_id, max(created_at) as changed_at')->groupBy('resource_id')->pluck('changed_at', 'resource_id');

        $counts = $this->canReadCalls($actor, $organization)
            ? $this->linkedCalls($organization)->join('lead_records as l', function ($join): void {
                $join->on('l.list_id','d.list_id')->on('l.subject_ref','d.subject_ref')->on('l.organization_id','d.organization_id');
            })->whereIn('l.id',$ids)->selectRaw('l.id, count(distinct d.call_id) as total')->groupBy('l.id')->pluck('total','l.id')
            : null;

        $blocked = null;
        if ($actor->hasPermission('compliance.read', $organization)) {
            $dnc = ContactEligibility::activeSuppressions($organization)->whereIn('subject_ref',$subjects)->pluck('subject_ref');
            $blacklist = ConfigurationRecord::where('organization_id',$organization)->where('kind','blacklist')
                ->whereIn('fields->subject_ref',$subjects)->get()->map(fn ($row) => $row->fields['subject_ref']);
            $blocked = array_fill_keys($dnc->merge($blacklist)->all(),true);
        }

        $projection = [];
        foreach ($rows as $lead) {
            $attributes = (array) $lead->attributes;
            $projection[$lead->id] = [
                'list_id' => $lead->list_id,
                'contact' => (object) array_intersect_key($attributes,array_flip(LeadsRequest::SEARCH_ATTRIBUTES)),
                'status' => $blocked === null ? null : (isset($blocked[$lead->subject_ref]) ? 'Suppressed' : 'On file'),
                'calls' => $counts === null ? null : (int) $counts->get($lead->id,0),
                'updated_at' => isset($updates[$lead->id]) ? CarbonImmutable::parse($updates[$lead->id])->toISOString() : null,
            ];
        }
        return $projection;
    }

    public function details(User $actor, int $organization, LeadList $list, LeadRecord $lead): array
    {
        $calls = null;
        if ($this->canReadCalls($actor, $organization)) {
            $calls = $this->linkedCalls($organization)->where('d.list_id',$list->id)->where('d.subject_ref',$lead->subject_ref)
                ->orderByDesc('d.recorded_at')->orderByDesc('d.id')->limit(50)->get(['c.id','c.state','k.name as outcome','d.recorded_at'])
                ->map(fn ($row) => [...(array) $row,'recorded_at'=>CarbonImmutable::parse($row->recorded_at)->toISOString()])->all();
        }
        $consents = null;
        if ($actor->hasPermission('compliance.read', $organization)) {
            $consents = DB::table('consent_records')->where('organization_id',$organization)->where('subject_ref',$lead->subject_ref)
                ->orderByDesc('granted_at')->orderByDesc('id')->limit(50)->get(['scope','source','expires_at','revoked_at'])
                ->map(fn ($row) => [
                    ...(array) $row,
                    'expires_at'=>CarbonImmutable::parse($row->expires_at)->toISOString(),
                    'revoked_at'=>$row->revoked_at ? CarbonImmutable::parse($row->revoked_at)->toISOString() : null,
                ])->all();
        }
        $edits = null;
        if ($actor->hasPermission('identity.audit.read', $organization)) {
            $edits = $this->edits($organization)->where('resource_id',(string) $lead->id)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get(['actor_id','created_at'])
                ->map(fn ($row) => ['actor_id'=>$row->actor_id,'recorded_at'=>CarbonImmutable::parse($row->created_at)->toISOString()])->all();
        }
        return [
            'id'=>$lead->id,'subject_ref'=>$lead->subject_ref,'list_name'=>$list->name,'provenance'=>$lead->provenance,
            'workspace'=>$this->summaries($actor,$organization,[$lead])[$lead->id],
            'custom_data'=>(object) array_diff_key((array) $lead->attributes,array_flip(LeadsRequest::SEARCH_ATTRIBUTES)),
            'call_history'=>$calls,'consents'=>$consents,'edits'=>$edits,
        ];
    }

    private function edits(int $organization): Builder
    {
        return DB::table('identity_audit_events')->where('scope','organization:'.$organization)->where('action','leads.record.saved');
    }

    private function linkedCalls(int $organization): Builder
    {
        return DB::table('call_dispositions as d')->join('call_records as c','c.id','=','d.call_id')
            ->join('disposition_categories as k','k.id','=','d.category_id')->where('d.organization_id',$organization);
    }

    private function canReadCalls(User $actor, int $organization): bool
    {
        return $actor->hasPermission('calls.read',$organization) && $actor->hasPermission('callbacks.read',$organization);
    }
}
