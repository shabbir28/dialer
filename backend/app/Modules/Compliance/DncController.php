<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** VICIdial's "Add or delete numbers from the DNC list", its DNC log search and the download of the list. */
final class DncController
{
    private const EXPORT_LIMIT = 50000;

    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(DncRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        // all=1: every list the member may see (the internal list and their campaigns' lists), each number with its list.
        $query = $request->boolean('all')
            ? DB::table('dnc_numbers')->where('organization_id', $organization)
                ->where(fn ($q) => $q->whereNull('campaign_id')->orWhereIn('campaign_id', $this->visibleCampaigns($request, $organization) ?: [0]))
            : $this->list($organization, $this->campaign($request, $organization));
        // with_groups=1: a campaign's list together with the lists of the user groups made inside it.
        if ($request->boolean('with_groups') && ($campaign = $this->campaign($request, $organization)) !== null) {
            $groups = array_values(array_intersect($this->visibleCampaigns($request, $organization),
                DB::table('campaigns')->where('organization_id', $organization)->where('parent_id', $campaign)->pluck('id')->map(fn ($id): int => (int) $id)->all()));
            $query = DB::table('dnc_numbers')->where('organization_id', $organization)->whereIn('campaign_id', [$campaign, ...$groups]);
        }
        $query->orderByDesc('created_at')->orderBy('phone');
        if ($request->filled('added_since')) {
            $query->where('created_at', '>=', \Carbon\CarbonImmutable::parse((string) $request->query('added_since')));
        }
        // A whole number finds that number; three or more digits find every number that contains them (such as its last four).
        $typed = (string) $request->query('search', '');
        $digits = preg_replace('/\D+/', '', $typed) ?? '';
        if (($search = DncNumbers::normalize($typed)) !== null) {
            $query->where(fn ($q) => $q->where('phone', $search)->orWhere('phone', 'like', '%'.$digits.'%'));
        } elseif (strlen($digits) >= 3) {
            $query->where('phone', 'like', '%'.$digits.'%');
        } elseif ($typed !== '') {
            $query->whereRaw('false');
        }
        $page = $query->paginate($request->integer('per_page', 25), ['phone', 'created_at', 'campaign_id']);

        return ApiResponse::page($request, $page, fn ($row): array => ['phone' => $row->phone, 'added_at' => \Carbon\CarbonImmutable::parse($row->created_at)->toIso8601String(),
            'campaign_id' => $row->campaign_id === null ? null : (int) $row->campaign_id]);
    }

    public function download(DncRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $campaign = $this->campaign($request, $organization);
        $numbers = $this->list($organization, $campaign)->orderBy('phone')->limit(self::EXPORT_LIMIT)->pluck('phone')->all();

        return ApiResponse::success($request, ['numbers' => $numbers, 'total' => $this->list($organization, $campaign)->count()]);
    }

    public function change(DncRequest $request, int $organization): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'manage', 'dnc.numbers_changed', function () use ($request, $organization): array {
            $mode = $request->validated('mode');
            // One list, or one of VICIdial's "all campaigns" choices that applies the same change to several campaign lists at once.
            $targets = $request->filled('list') ? $this->campaignsFor($request, $organization, (string) $request->validated('list')) : [$this->campaign($request, $organization)];
            $valid = [];
            $invalid = 0;
            foreach ($request->validated('numbers') as $raw) {
                $digits = DncNumbers::normalize($raw);
                $digits === null ? $invalid++ : $valid[] = $digits;
            }
            $unique = array_values(array_unique($valid));
            $changed = 0;
            $untouched = 0;
            foreach ($targets as $campaign) {
                $have = $this->list($organization, $campaign)->whereIn('phone', $unique)->pluck('phone')->all();
                if ($mode === 'add') {
                    $new = array_values(array_diff($unique, $have));
                    foreach (array_chunk($new, 500) as $chunk) {
                        DB::table('dnc_numbers')->insert(array_map(fn (string $p): array => ['organization_id' => $organization, 'campaign_id' => $campaign, 'phone' => $p, 'added_by' => $request->user()->id, 'created_at' => now()], $chunk));
                    }
                    $changed += count($new);
                    $untouched += count($valid) - count($new);
                } else {
                    $this->list($organization, $campaign)->whereIn('phone', $have)->delete();
                    $changed += count($have);
                    $untouched += count($unique) - count($have);
                }
            }

            return $mode === 'add'
                ? ['mode' => 'add', 'added' => $changed, 'already_listed' => $untouched, 'invalid' => $invalid, 'lists' => count($targets)]
                : ['mode' => 'delete', 'deleted' => $changed, 'not_listed' => $untouched, 'invalid' => $invalid, 'lists' => count($targets)];
        });

        return ApiResponse::success($request, $result);
    }

    /**
     * VICIdial's list choices that stand for several campaign DNC lists: all campaigns, only the active ones (campaign setting Active = Y),
     * only the ones that use their own DNC list (Use Campaign DNC), or both. Only campaigns the member may use are touched.
     *
     * @return list<int>
     */
    private function campaignsFor(DncRequest $request, int $organization, string $choice): array
    {
        $settings = app(\App\Modules\Campaigns\CampaignSettings::class);
        $access = app(\App\Modules\Campaigns\CampaignAccess::class);
        $ids = [];
        foreach (DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->orderBy('id')->pluck('id') as $id) {
            $id = (int) $id;
            if (! $access->allows($request->user(), $organization, $id)) {
                continue;
            }
            $values = $settings->forCampaign($organization, $id);
            $active = ($values['active'] ?? 'Y') === 'Y';
            $dnc = in_array($values['use_campaign_dnc'] ?? 'N', ['Y', 'AREACODE'], true);
            if (match ($choice) {
                'ALL_CAMPAIGNS' => true,
                'ALL_ACTIVE_CAMPAIGNS' => $active,
                'ALL_DNC_CAMPAIGNS' => $dnc,
                'ALL_ACTIVE_DNC_CAMPAIGNS' => $active && $dnc,
                default => false,
            }) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** @return list<int> the organization's live campaigns this member may use */
    private function visibleCampaigns(DncRequest $request, int $organization): array
    {
        $access = app(\App\Modules\Campaigns\CampaignAccess::class);

        return DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->orderBy('id')->pluck('id')
            ->map(fn ($id): int => (int) $id)->filter(fn (int $id): bool => $access->allows($request->user(), $organization, $id))->values()->all();
    }

    /** The campaign whose DNC list is meant (null: the internal list); a campaign outside the organization or the member's campaigns is not found. */
    private function campaign(DncRequest $request, int $organization): ?int
    {
        $id = $request->input('campaign_id', $request->query('campaign_id'));
        if ($id === null || $id === '') {
            return null;
        }
        abort_unless(DB::table('campaigns')->where('organization_id', $organization)->where('id', (int) $id)->whereNull('archived_at')->exists()
            && app(\App\Modules\Campaigns\CampaignAccess::class)->allows($request->user(), $organization, (int) $id), 404);

        return (int) $id;
    }

    private function list(int $organization, ?int $campaign): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('dnc_numbers')->where('organization_id', $organization);

        return $campaign === null ? $query->whereNull('campaign_id') : $query->where('campaign_id', $campaign);
    }
}
