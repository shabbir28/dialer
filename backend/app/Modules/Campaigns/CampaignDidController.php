<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Agents\ExtensionRouting;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Numbers that customers call. A "campaign" number rings only the agents of that campaign; an "inbound" number rings the
 * agents of every campaign. Either way the agent who has been free the longest is rung first (the queue strategy).
 */
final class CampaignDidController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly CampaignAccess $campaigns) {}

    public function index(CampaignDidRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('campaign_dids as d')->leftJoin('campaigns as c', 'c.id', '=', 'd.campaign_id')
            ->where('d.organization_id', $organization)->orderBy('d.id')
            ->select('d.id', 'd.did', 'd.name', 'd.scope', 'd.campaign_id', 'd.carrier_code', 'd.carrier_codes', 'c.name as campaign_name')
            ->paginate($request->integer('per_page', 100));

        return ApiResponse::page($request, $page, fn (object $row): array => self::describe($row));
    }

    /** Numbers of the DID inventory that no extension, route or campaign uses yet. */
    public function unassigned(CampaignDidRequest $request, int $organization, UnassignedDids $pool): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $pool->list($organization));
    }

    /** The extension number the Add Agent form offers: the next one above the inventory's highest. */
    public function nextExtension(CampaignDidRequest $request, int $organization, \App\Modules\Carriers\NextExtension $next): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['number' => $next->number($organization)]);
    }

    public function store(CampaignDidRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'campaign.did.added', function () use ($request, $organization): array {
            $input = $request->validated();
            $digits = $this->digits($input['did']);
            $campaign = null;
            if ($input['scope'] === 'campaign') {
                $campaign = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->where('id', $input['campaign_id'])->first();
                if ($campaign === null || ! $this->campaigns->allows($request->user(), $organization, (int) $campaign->id)) {
                    throw ValidationException::withMessages(['campaign_id' => ['Choose an active campaign that you can access.']]);
                }
            }
            $codes = $this->trunkCodes($organization, $input);
            if (DB::table('campaign_dids')->where('organization_id', $organization)->where('did', $digits)->exists()) {
                throw ValidationException::withMessages(['did' => ['This number is already added.']]);
            }
            $id = DB::table('campaign_dids')->insertGetId(['organization_id' => $organization, 'campaign_id' => $campaign?->id, 'did' => $digits, 'name' => self::name($input),
                'scope' => $input['scope'], 'carrier_code' => $codes[0] ?? null, 'carrier_codes' => json_encode($codes, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            DB::afterCommit(static fn () => app(ExtensionRouting::class)->sync());

            return self::describe((object) ['id' => $id, 'did' => $digits, 'name' => self::name($input), 'scope' => $input['scope'], 'campaign_id' => $campaign?->id, 'carrier_code' => $codes[0] ?? null, 'carrier_codes' => json_encode($codes), 'campaign_name' => $campaign?->name]);
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function update(CampaignDidRequest $request, int $organization, int $did): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'campaign.did.changed', function () use ($request, $organization, $did): array {
            $row = DB::table('campaign_dids')->where('organization_id', $organization)->where('id', $did)->lockForUpdate()->first() ?? throw new NotFoundHttpException();
            $input = $request->validated();
            $change = ['updated_at' => now()];
            if (array_key_exists('did', $input)) {
                $digits = $this->digits($input['did']);
                if ($digits !== $row->did && DB::table('campaign_dids')->where('organization_id', $organization)->where('did', $digits)->where('id', '<>', $row->id)->exists()) {
                    throw ValidationException::withMessages(['did' => ['This number is already added.']]);
                }
                $change['did'] = $digits;
            }
            if (array_key_exists('name', $input)) {
                $change['name'] = self::name($input);
            }
            if (array_key_exists('carrier_codes', $input) || array_key_exists('carrier_code', $input)) {
                $codes = $this->trunkCodes($organization, $input);
                $change['carrier_code'] = $codes[0] ?? null;
                $change['carrier_codes'] = json_encode($codes, JSON_THROW_ON_ERROR);
            }
            DB::table('campaign_dids')->where('id', $row->id)->update($change);
            DB::afterCommit(static fn () => app(ExtensionRouting::class)->sync());
            $fresh = DB::table('campaign_dids as d')->leftJoin('campaigns as c', 'c.id', '=', 'd.campaign_id')->where('d.id', $row->id)
                ->first(['d.id', 'd.did', 'd.name', 'd.scope', 'd.campaign_id', 'd.carrier_code', 'd.carrier_codes', 'c.name as campaign_name']);

            return self::describe($fresh);
        });

        return ApiResponse::success($request, $data);
    }

    public function destroy(CampaignDidRequest $request, int $organization, int $did): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'campaign.did.removed', function () use ($organization, $did): array {
            $row = DB::table('campaign_dids')->where('organization_id', $organization)->where('id', $did)->lockForUpdate()->first() ?? throw new NotFoundHttpException();
            DB::table('campaign_dids')->where('id', $row->id)->delete();
            DB::afterCommit(static fn () => app(ExtensionRouting::class)->sync());

            return ['id' => $did];
        });

        return ApiResponse::success($request, $data);
    }

    private function digits(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }
        if (preg_match('/\A[0-9]{7,15}\z/', $digits) !== 1) {
            throw ValidationException::withMessages(['did' => ['Enter a valid phone number.']]);
        }

        return $digits;
    }

    /**
     * The SIP trunks (carrier addresses) this number is allowed from: every one must be in the inventory.
     *
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private function trunkCodes(int $organization, array $input): array
    {
        $codes = array_values(array_unique(array_filter((array) ($input['carrier_codes'] ?? []) + (isset($input['carrier_code']) ? [$input['carrier_code']] : []), 'is_string')));
        if ($codes !== [] && DB::table('carrier_assets')->where('organization_id', $organization)->where('kind', 'carrier')->whereIn('code', $codes)->whereNull('archived_at')->count() !== count($codes)) {
            throw ValidationException::withMessages(['carrier_codes' => ['Choose SIP trunks from the inventory.']]);
        }

        return $codes;
    }

    /** @param array<string, mixed> $input */
    private static function name(array $input): ?string
    {
        $name = trim((string) ($input['name'] ?? ''));

        return $name === '' ? null : $name;
    }

    private static function describe(object $row): array
    {
        return ['id' => (int) $row->id, 'did' => $row->did, 'name' => $row->name ?? null, 'scope' => $row->scope,
            'campaign_id' => $row->campaign_id === null ? null : (int) $row->campaign_id, 'campaign_name' => $row->campaign_name ?? null,
            'carrier_code' => $row->carrier_code ?? null, 'carrier_codes' => self::list($row)];
    }

    /** @return list<string> */
    private static function list(object $row): array
    {
        $codes = is_string($row->carrier_codes ?? null) ? (json_decode($row->carrier_codes, true) ?: []) : [];

        return array_values($codes !== [] ? $codes : array_filter([$row->carrier_code ?? null]));
    }
}
