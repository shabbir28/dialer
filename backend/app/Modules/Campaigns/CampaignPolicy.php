<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies the published campaign options that govern agent behaviour. Rules:
 * - Only the member's assigned campaigns count. Super Admin and members with no assignment are not restricted by campaigns,
 *   so existing organizations keep their current behaviour until campaigns are assigned.
 * - With several assigned campaigns the most restrictive value wins.
 * - Campaign options can only remove abilities. They never grant one, and they never bypass the Compliance checks.
 * - "Refuse to dial outside these hours" fails closed: a missing, deleted or unreadable time condition counts as closed.
 */
final class CampaignPolicy
{
    /** Campaign "Agent actions" option => the dialer permission key it controls. */
    public const PERMITS = [
        'permit_manual' => 'manual_dial',
        'permit_transfer' => 'transfer',
        'permit_quick_transfer' => 'transfer',
        'permit_pause' => 'pause',
        'permit_hangup' => 'hangup',
        'permit_callback' => 'callback_disposition',
        'permit_threeway' => 'threeway',
        'permit_conference' => 'threeway',
        'permit_join' => 'threeway',
        'permit_record' => 'record',
    ];

    public function __construct(private readonly CampaignAccess $access) {}

    /** @return array{denied: list<string>, approved_manual_only: bool, hours_closed: bool} */
    public function forMember(User $user, int $organization, ?CarbonImmutable $at = null): array
    {
        $result = ['denied' => [], 'approved_manual_only' => false, 'hours_closed' => false];
        $ids = $this->access->ids($user, $organization);
        if ($ids === null || $ids === []) {
            return $result;
        }
        $at ??= CarbonImmutable::now();
        $rows = DB::table('campaigns as c')
            ->join('campaign_configuration_versions as v', fn ($j) => $j->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->whereNull('c.archived_at')->whereIn('c.id', $ids)
            ->pluck('o.options');
        $denied = [];
        foreach ($rows as $json) {
            $options = json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR) ?: [];
            foreach (self::PERMITS as $option => $key) {
                if (($options[$option] ?? null) === 'Deny') {
                    $denied[$key] = true;
                }
            }
            if (self::isFalse($options['allow_manual'] ?? null)) {
                $denied['manual_dial'] = true;
            }
            if (self::isTrue($options['approved_manual_only'] ?? null)) {
                $result['approved_manual_only'] = true;
            }
            if (self::isTrue($options['enforce_hours'] ?? null) && ! $this->isOpen($organization, $options['time_condition'] ?? null, $at)) {
                $result['hours_closed'] = true;
                $denied['manual_dial'] = true;
            }
        }
        $result['denied'] = array_keys($denied);

        return $result;
    }

    /** Whether the referenced time condition is open at the given moment. Anything unusable counts as closed. */
    public function isOpen(int $organization, mixed $reference, CarbonImmutable $at): bool
    {
        if (! is_scalar($reference) || ! ctype_digit((string) $reference)) {
            return false;
        }
        $record = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'time-conditions')
            ->whereKey((int) $reference)->first();
        $fields = $record?->fields;
        if (! is_array($fields)) {
            return false;
        }
        try {
            $local = $at->setTimezone((string) ($fields['zone'] ?? 'UTC'));
        } catch (\Throwable) {
            return false;
        }

        return self::windowOpen($fields, $local);
    }

    /** @param array<string, mixed> $fields */
    public static function windowOpen(array $fields, CarbonImmutable $local): bool
    {
        $minutes = $local->hour * 60 + $local->minute;
        $date = $local->format('Y-m-d');
        $isoDay = $local->dayOfWeekIso;
        $within = static fn (mixed $opens, mixed $closes): bool => is_string($opens) && is_string($closes)
            && $minutes >= self::minutes($opens) && $minutes < self::minutes($closes);
        $rules = $fields['schedule'] ?? null;
        if (is_array($rules) && $rules !== []) {
            $open = false;
            foreach ($rules as $rule) {
                $kind = $rule['kind'] ?? null;
                if ($kind === 'Holiday' && ($rule['date'] ?? null) === $date) {
                    return false;
                }
                if ($kind === 'Weekly' && in_array($isoDay, array_map('intval', (array) ($rule['days'] ?? [])), true)
                    && $within($rule['opens'] ?? null, $rule['closes'] ?? null)) {
                    $open = true;
                }
                if ($kind === 'Custom' && ($rule['date'] ?? null) === $date && $within($rule['opens'] ?? null, $rule['closes'] ?? null)) {
                    $open = true;
                }
            }

            return $open;
        }
        $days = $fields['days'] ?? null;
        $dayOk = match ($days) {
            'Weekdays' => $isoDay <= 5,
            'Weekends' => $isoDay >= 6,
            'Every day' => true,
            default => false,
        };

        return $dayOk && $within($fields['opens'] ?? null, $fields['closes'] ?? null);
    }

    private static function minutes(string $hhmm): int
    {
        return (int) substr($hhmm, 0, 2) * 60 + (int) substr($hhmm, 3, 2);
    }

    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 'true' || $value === 1 || $value === '1';
    }

    private static function isFalse(mixed $value): bool
    {
        return $value === false || $value === 'false' || $value === 0 || $value === '0';
    }
}
