<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\DateWindow;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class ComplianceController
{
    public function __construct(private DirectoryAccess $access, private ContactEligibility $policy) {}

    public function consents(ComplianceRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DateWindow::apply(Consent::query()
            ->where('organization_id', $organization), $request, 'granted_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, fn (Consent $consent) => ConsentResource::make($consent)->resolve($request));
    }

    public function grant(ComplianceRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            'manage',
            'compliance.consent.granted',
            function () use ($organization, $request): array {
                $consent = new Consent($request->validated());
                $consent->organization_id = $organization;
                $consent->granted_at = now();
                $consent->save();

                return ConsentResource::make($consent->refresh())->resolve($request);
            },
        );

        return ApiResponse::success($request, $result, 201);
    }

    public function revoke(ComplianceRequest $request, int $organization, int $consent): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            'manage',
            'compliance.consent.revoked',
            function () use ($organization, $consent, $request): array {
                $record = Consent::query()
                    ->where('organization_id', $organization)
                    ->lockForUpdate()
                    ->findOrFail($consent);
                if ($record->revoked_at === null) {
                    $record->revoked_at = now();
                    $record->save();
                }

                return ConsentResource::make($record)->resolve($request);
            },
        );

        return ApiResponse::success($request, $result);
    }

    public function suppressions(ComplianceRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = ContactEligibility::activeSuppressions($organization)
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25));

        $reasons=ConfigurationRecord::where('organization_id',$organization)->where('kind','suppression-reason')
            ->whereIn('name',array_map(fn ($row)=>(string)$row->id,$page->items()))->get()->keyBy('name');
        return ApiResponse::page($request,$page,fn ($row)=>[...(array)$row,'reason'=>$reasons->get($row->id)?->fields['reason']??null,
            'added_by'=>$reasons->get($row->id)?->fields['added_by']??null]);
    }

    public function import(ComplianceRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change(
            $request,
            $organization,
            'manage',
            'compliance.suppression.imported',
            function () use ($request, $organization): array {
                $subjects = $request->validated('subjects');
                $source = $request->validated('source','import');
                $existing = ContactEligibility::activeSuppressions($organization)->whereIn('subject_ref',$subjects)->pluck('subject_ref')->all();
                $new = array_values(array_diff(array_unique($subjects),$existing));
                if ($new) {
                    $this->policy->suppress($organization,$new,$source);
                    $ids = DB::table('contact_suppressions')->where('organization_id',$organization)->whereIn('subject_ref',$new)->pluck('id');
                    $metadata = ['reason'=>$request->validated('reason'),'added_by'=>$request->user()->id];
                    foreach ($ids as $id) {
                        $this->saveMetadata($organization,'suppression-reason',(string) $id,$metadata);
                    }
                }
                return ['added'=>count($new),'duplicates'=>count($subjects)-count($new)];
            },
        );

        return ApiResponse::success($request, $result);
    }

    public function importBlacklist(ComplianceRequest $request, int $organization): JsonResponse
    {
        $result=$this->access->change($request,$organization,'manage','compliance.blacklist.imported',function () use ($request,$organization) {
            // A phone number is kept as digits (like the DNC list), a synthetic reference as it is.
            $submitted=count($request->validated('subjects'));
            $subjects=array_values(array_unique(array_map(
                static fn (string $s): string => preg_match(ComplianceRequest::SUBJECT_PATTERN,$s)===1 ? $s : (DncNumbers::normalize($s) ?? $s),
                $request->validated('subjects'))));
            $existing=ConfigurationRecord::where('organization_id',$organization)->where('kind','blacklist')
                ->whereIn('fields->subject_ref',$subjects)->get()->map(fn ($r)=>$r->fields['subject_ref'])->all();
            $now=now();
            $rows=[];
            foreach (array_diff(array_unique($subjects),$existing) as $subject) {
                $rows[]=['organization_id'=>$organization,'kind'=>'blacklist','name'=>$subject,'version'=>1,
                    'fields'=>json_encode(['subject_ref'=>$subject,'reason'=>$request->validated('reason')],JSON_THROW_ON_ERROR),
                    'created_at'=>$now,'updated_at'=>$now];
            }
            if ($rows) {
                ConfigurationRecord::insert($rows);
                $ids = ConfigurationRecord::where('organization_id',$organization)->where('kind','blacklist')->whereIn('name',array_column($rows,'name'))->pluck('id');
                foreach ($ids as $id) {
                    $this->saveMetadata($organization,'blacklist-origin',(string) $id,[
                        'source'=>$request->validated('source','import'),'added_by'=>$request->user()->id,
                    ]);
                }
            }
            return ['added'=>count($rows),'duplicates'=>$submitted-count($rows)];
        });
        return ApiResponse::success($request,$result);
    }

    public function removals(ComplianceRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $rows = ConfigurationRecord::where('organization_id',$organization)->where('kind','suppression-removal')
            ->orderByDesc('id')->paginate($request->integer('per_page',25));
        return ApiResponse::page($request,$rows,fn ($row)=>['id'=>$row->id,...$row->fields,'recorded_at'=>$row->created_at->toISOString()]);
    }

    public function remove(ComplianceRequest $request, int $organization): JsonResponse
    {
        $blacklist = $request->routeIs('compliance.blacklist.remove');
        $kind = $blacklist ? 'blacklist' : 'suppression';
        $result = $this->access->change($request,$organization,'manage','compliance.'.$kind.'.removed',
            function () use ($request,$organization,$blacklist,$kind): array {
                $entries = collect($request->validated('entries'));
                $ids = $entries->pluck('id');
                $rows = $blacklist
                    ? ConfigurationRecord::where('organization_id',$organization)->where('kind','blacklist')->whereKey($ids->all())->lockForUpdate()->get()->keyBy('id')
                    : ContactEligibility::activeSuppressions($organization)->whereIn('id',$ids)->lockForUpdate()->get()->keyBy('id');
                foreach ($entries as $entry) {
                    $row = $rows->get($entry['id']);
                    $subject = $blacklist ? ($row?->fields['subject_ref'] ?? null) : $row?->subject_ref;
                    $recorded = $blacklist ? $row?->created_at?->toISOString() : $row?->recorded_at;
                    abort_unless($subject === $entry['subject'] && $recorded === $entry['recorded_at'],409);
                }
                foreach ($rows as $id => $row) {
                    if ($blacklist) {
                        $row->increment('version');
                        $row->delete();
                    } else {
                        $this->saveMetadata($organization,'suppression-lift',(string) $id,[]);
                    }
                }
                $this->saveMetadata($organization,$kind.'-removal',(string) \Illuminate\Support\Str::uuid(),[
                    'actor_id'=>$request->user()->id,'removed'=>$rows->count(),'reason'=>$request->validated('reason'),
                ]);
                return ['removed'=>$rows->count()];
            });
        return ApiResponse::success($request,$result);
    }

    private function saveMetadata(int $organization, string $kind, string $name, array $fields): void
    {
        $row = ConfigurationRecord::where('organization_id',$organization)->where('kind',$kind)->where('name',$name)->first() ?? new ConfigurationRecord();
        $row->organization_id = $organization;
        $row->kind = $kind;
        $row->name = $name;
        $row->fields = $fields;
        $row->version = ($row->version ?? 0) + 1;
        $row->save();
    }

    public function eligibility(ComplianceRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success(
            $request,
            $this->policy->evaluate(
                $organization,
                $request->validated('subject_ref'),
                $request->validated('scope'),
                CarbonImmutable::now(),
            ),
        );
    }

    public function retention(ComplianceRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'manage');
        $page = DateWindow::apply(Consent::query()
            ->where('organization_id', $organization)
            ->where('retention_review_at', '<=', now()), $request, 'granted_at')
            ->orderBy('retention_review_at')
            ->orderBy('id')
            ->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, fn (Consent $consent) => ConsentResource::make($consent)->resolve($request));
    }
}
