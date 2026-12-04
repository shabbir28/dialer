<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Compliance\ComplianceRequest;
use App\Modules\Compliance\ContactEligibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LeadImport
{
    public function review(LeadList $list, string $csv, string $provenance, bool $apply, int $actor, bool $administrator=false): array
    {
        $file = fopen('php://temp', 'w+');
        try {
            fwrite($file, $csv);
            rewind($file);
            $header = fgetcsv($file, escape: '');
            if (
                !$header ||
                $header[0] !== 'subject_ref' ||
                count($header) !== count(array_unique($header)) ||
                array_diff(array_slice($header, 1), $list->fields)
            ) {
                throw ValidationException::withMessages([
                    'csv' => ['Use subject_ref followed by declared custom-field names.'],
                ]);
            }
            $accepted = $duplicates = $row = 0;
            $definitions=LeadFieldRules::forList($list);
            $invalid = $seen = [];
            while (($values = fgetcsv($file, escape: '')) !== false) {
                if (++$row > 250) {
                    throw ValidationException::withMessages(['csv' => ['Use at most 250 data rows.']]);
                }
                $subject = (string) ($values[0] ?? '');
                if (
                    count($values) !== count($header) ||
                    !preg_match(ComplianceRequest::SUBJECT_PATTERN, $subject) ||
                    array_filter($values, fn($v) => mb_strlen((string) $v) > 120)
                ) {
                    $invalid[] = ['row' => $row, 'reason' => 'invalid_row'];
                    continue;
                }
                if (
                    ContactEligibility::isSuppressed($list->organization_id, $subject)
                ) {
                    $invalid[] = ['row' => $row, 'reason' => 'suppressed'];
                    continue;
                }
                if (
                    isset($seen[$subject]) ||
                    LeadRecord::withTrashed()
                        ->where('list_id', $list->id)
                        ->where('subject_ref', $subject)
                        ->exists()
                ) {
                    $duplicates++;
                    continue;
                }
                try {
                    $attributes=LeadFieldRules::apply($definitions,array_combine(array_slice($header,1),array_slice($values,1)),null,$administrator);
                } catch (ValidationException) {
                    $invalid[]=['row'=>$row,'reason'=>'invalid_custom_field'];
                    continue;
                }
                $seen[$subject] = true;
                if ($apply) {
                    $record = new LeadRecord([
                        'subject_ref' => $subject,
                        'provenance' => $provenance,
                        'attributes' => (object)$attributes,
                    ]);
                    $record->organization_id = $list->organization_id;
                    $record->list_id = $list->id;
                    $record->save();
                }
                $accepted++;
            }
            if ($row === 0) {
                throw ValidationException::withMessages(['csv' => ['Include at least one data row.']]);
            }
            if ($apply) {
                DB::table('lead_import_reviews')->insert([
                    'list_id' => $list->id,
                    'user_id' => $actor,
                    'reviewed_at' => now(),
                    'accepted' => $accepted,
                    'duplicates' => $duplicates,
                    'quarantined' => json_encode($invalid, JSON_THROW_ON_ERROR),
                ]);
            }
            return [
                'accepted' => $accepted,
                'duplicates' => $duplicates,
                'quarantined' => $invalid,
                'applied' => $apply,
            ];
        } finally {
            fclose($file);
        }
    }
}
