<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Compliance\ComplianceRequest;
use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class LeadsRequest extends ApiRequest
{
    /** Searchable lead fields that are not part of the contact card (VICIdial's Vendor ID, Status, User and Owner boxes). */
    public const EXTRA_SEARCH = ['vendor_lead_code','owner','status','user'];
    public const SEARCH_ATTRIBUTES = ['phone_number','alt_phone','last_name','email','first_name','city','state','zip','address'];

    public function authorize(): bool
    {
        $action = $this->route()->getActionMethod();
        return $this->user()?->hasPermission('leads.' . (($this->isMethod('GET') && $action !== 'nextListId') || $action === 'search' ? 'read' : 'manage')) ===
            true;
    }

    /** Each row is a set of at most MAX_FIELDS fields with a phone number (40 characters at most) and text values of 120 at most. */
    private static function bulkRows(string $attribute, mixed $rows, \Closure $fail): void
    {
        foreach (is_array($rows) ? $rows : [] as $index => $row) {
            $at = 'Row '.((int) $index + 1);
            if (! is_array($row) || $row === [] || count($row) > LeadBulkImport::MAX_FIELDS) {
                $fail($at.' must hold between 1 and '.LeadBulkImport::MAX_FIELDS.' fields.');
                return;
            }
            $phone = $row['phone_number'] ?? null;
            if (! is_string($phone) || trim($phone) === '' || mb_strlen($phone) > 40) {
                $fail($at.' needs a phone number of at most 40 characters.');
                return;
            }
            foreach ($row as $value) {
                if ($value !== null && (! is_string($value) || mb_strlen($value) > 120)) {
                    $fail($at.' has a value that is not text of at most 120 characters.');
                    return;
                }
            }
        }
    }

    public function rules(): array
    {
        $fields = ['attributes' => ['sometimes', 'array', 'max:30'], 'attributes.*' => ['string', 'max:120']];
        $name = ['required', 'string', 'max:100'];
        return match ($this->route()->getActionMethod()) {
            'lists' => self::paginationRules() + ($this->routeIs('key.*') ? [] : ['include_archived'=>'sometimes|in:1']),
            'records' => self::paginationRules() + ($this->routeIs('key.*') ? [] : ['include_archived'=>'sometimes|in:1']),
            'search' => $this->isMethod('GET') ? ['q' => 'required|string|min:2|max:100', ...self::paginationRules()] : [
                'q' => ['required_without_all:lead_id,list_id,'.implode(',',[...self::SEARCH_ATTRIBUTES, ...self::EXTRA_SEARCH]),'string','min:2','max:100'],
                'lead_id' => ['sometimes','integer','min:1'],
                'list_id' => ['sometimes','integer','min:1'],
                'alt_phone_search' => ['sometimes','boolean:strict'],
                'view' => ['sometimes',Rule::in(['workspace'])],
                ...array_fill_keys([...self::SEARCH_ATTRIBUTES, ...self::EXTRA_SEARCH], ['sometimes','string','min:1','max:100']), ...self::paginationRules(),
            ],
            'createList' => [
                ...($this->routeIs('key.*') ? [] : ['settings' => 'sometimes|array', 'list_id' => ['sometimes', 'integer', 'min:1001', 'max:2147483647', 'unique:lead_lists,id']]),
                'name' => $name,
                'fields' => ['sometimes', 'array', 'list', 'max:30'],
                'fields.*' => [
                    'string',
                    'distinct',
                    'regex:/\A[a-z][a-z0-9_]{0,30}\z/',
                    'not_in:subject_ref,organization_id,provenance',
                ],
            ],
            'nextListId' => [],
            'rename' => ['name' => $name],
            // A list is deleted for good only after the member types DELETE.
            'destroyList' => ['confirm' => ['required', 'string', Rule::in(['DELETE'])]],
            'createRecord' => [
                ...($this->routeIs('key.direct-leads.create') ? ['list_id' => 'required|integer|min:1'] : []),
                'subject_ref' => ['required', 'regex:' . ComplianceRequest::SUBJECT_PATTERN],
                'provenance' => ['required', Rule::in(['lab', 'authorized-import', 'operator'])],
                ...$fields,
            ],
            'edit' => [
                'attributes' => ['present', 'array', 'max:30'],
                'attributes.*' => ['string', 'max:120'],
            ],
            'import' => [
                'csv' => ['required', 'string', 'max:65536'],
                'mode' => ['required', Rule::in(['preview', 'apply'])],
                'provenance' => ['required', Rule::in(['lab', 'authorized-import'])],
            ],
            'bulk' => [
                'mode' => ['required', Rule::in(['preview', 'apply'])],
                'provenance' => ['required', Rule::in(['lab', 'authorized-import'])],
                'allow_duplicates' => ['sometimes', 'boolean:strict'],
                'dupcheck' => ['sometimes', Rule::in(['none', 'list', 'system'])],
                'phone_code' => ['sometimes', 'nullable', 'regex:/^[0-9]{1,4}$/D'],
                'phone_length' => ['sometimes', 'nullable', 'integer:strict', 'between:6,14'],
                'usacan_check' => ['sometimes', Rule::in(['none', 'areacode'])],
                'state_conversion' => ['sometimes', 'boolean:strict'],
                // One pass over the rows instead of a wildcard rule per cell: the same limits, many times faster on 2,000 rows.
                'rows' => ['required', 'array', 'list', 'min:1', 'max:'.LeadBulkImport::MAX_ROWS, self::bulkRows(...)],
            ],
            'vendor' => ['vendor_id' => ['present', 'nullable', 'integer:strict', 'min:1']],
            'campaign' => ['campaign_id' => ['present', 'nullable', 'integer:strict', 'min:1']],
            'setVicidial' => ['url' => ['present', 'nullable', 'string', 'max:300', 'regex:~^https?://[^@/\s]+(/[^\s]*)?$~i']],
            'setSource' => ['source' => ['required', Rule::in(['bots', 'lead_files', 'both'])]],
            'activate' => ['active' => ['required', 'boolean:strict']],
            'consent' => ['attested' => ['required', 'boolean:strict'], 'evidence' => ['required_if:attested,true', 'nullable', 'string', 'min:5', 'max:200']],
            'dialOrder' => ['order' => ['required', Rule::in(['top', 'random'])]],
            default => [],
        };
    }
}
