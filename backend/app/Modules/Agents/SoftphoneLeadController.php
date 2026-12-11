<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\AdminRecords\AdminCatalog;
use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * The customer information of the agent screen: the lead behind a dialed or ringing number, with the field names of the
 * campaign's Screen Labels. Only leads in the lead lists of the agent's campaign are shown (a Super Admin without a campaign
 * sees any list of the workspace). Phone Hide (Disable Alter Customer Phone HIDE) keeps the numbers off the screen.
 */
final class SoftphoneLeadController
{
    /** lead field => Screen Label setting */
    private const FIELDS = ['title' => 'label_title', 'first_name' => 'label_first_name', 'middle_initial' => 'label_middle_initial', 'last_name' => 'label_last_name',
        'address' => 'label_address1', 'address2' => 'label_address2', 'address3' => 'label_address3', 'city' => 'label_city', 'state' => 'label_state', 'province' => 'label_province',
        'zip' => 'label_postal_code', 'vendor_lead_code' => 'label_vendor_lead_code', 'gender' => 'label_gender', 'phone_number' => 'label_phone_number', 'phone_code' => 'label_phone_code',
        'alt_phone' => 'label_alt_phone', 'security_phrase' => 'label_security_phrase', 'email' => 'label_email', 'comments' => 'label_comments'];

    public function __invoke(SoftphoneRequest $request, int $organization, CampaignSettings $campaigns): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $effective = $campaigns->effective($request->user(), $organization);
        $settings = $effective['settings'] ?? [];
        $number = (string) $request->query('number');
        $digits = preg_replace('/\D/', '', $number) ?? '';
        $national = strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;

        $query = DB::table('lead_records as r')->join('lead_lists as l', 'l.id', '=', 'r.list_id')->where('r.organization_id', $organization)->whereNull('r.deleted_at')->whereNull('l.deleted_at')
            ->whereIn(DB::raw("r.attributes->>'phone_number'"), array_values(array_unique([$number, $digits, '+'.$digits, $national, '1'.$national])));
        if ($effective['campaign'] !== null) {
            $query->whereIn('r.list_id', $campaigns->campaignLists($organization, $effective['campaign']['id']) ?: [0]);
        } elseif (! $request->user()->isSuperAdmin()) {
            return ApiResponse::success($request, ['lead' => null]);
        }
        $row = $query->orderByDesc('r.id')->first(['r.id', 'r.list_id', 'l.name as list_name', 'r.attributes']);
        if ($row === null) {
            return ApiResponse::success($request, ['lead' => null]);
        }
        $attributes = json_decode((string) $row->attributes, true) ?: [];
        $labels = $this->labels($organization, trim((string) ($settings['screen_labels'] ?? '')));
        $hidePhone = ($settings['disable_alter_custphone'] ?? 'N') === 'HIDE';
        $fields = [];
        foreach (self::FIELDS as $key => $labelKey) {
            $value = trim((string) ($attributes[$key] ?? ''));
            if ($value === '' || ($hidePhone && in_array($key, ['phone_number', 'alt_phone'], true))) {
                continue;
            }
            $fields[] = ['key' => $key, 'label' => $labels[$labelKey], 'value' => $value];
        }

        return ApiResponse::success($request, ['lead' => ['id' => (int) $row->id, 'list_id' => (int) $row->list_id, 'list_name' => $row->list_name, 'fields' => $fields]]);
    }

    /** @return array<string, string> the label of each lead field: the campaign's Screen Label, else the screen's defaults */
    private function labels(int $organization, string $group): array
    {
        $labels = AdminCatalog::defaults('screen_label');
        if ($group === '' || str_contains($group, 'DEFAULT') || str_contains($group, 'DISABLED')) {
            return $labels;
        }
        $row = DB::table('admin_records')->where('organization_id', $organization)->where('kind', 'screen_label')->where('code', $group)->value('settings');
        foreach (is_string($row) ? (json_decode($row, true) ?: []) : [] as $key => $value) {
            if (isset($labels[$key]) && trim((string) $value) !== '') {
                $labels[$key] = mb_substr(trim((string) $value), 0, 50);
            }
        }

        return $labels;
    }
}
