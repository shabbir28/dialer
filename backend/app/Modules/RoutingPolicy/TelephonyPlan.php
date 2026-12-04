<?php

declare(strict_types=1);

namespace App\Modules\RoutingPolicy;

use App\Modules\Carriers\CarrierAsset;
use App\Modules\Carriers\TrunkRoutingRules;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Validation\ValidationException;

final class TelephonyPlan
{
    public const KINDS = ['sip-profiles', 'load-balancing', 'dialplan-entries'];

    public function __construct(private readonly CampaignRoutePreference $campaigns) {}

    /** Called inside the organization write transaction. */
    public static function validateProfile(int $org, string $kind, array $fields, ?int $id): void
    {
        $others = ConfigurationRecord::where('organization_id', $org)->where('kind', $kind);
        if ($id !== null) {
            $others->where('id', '<>', $id);
        }
        if ($kind === 'dialplan-entries') {
            $duplicates = $others->where('fields->context', $fields['context'])
                ->where('fields->priority', $fields['priority'])
                ->whereIn('fields->pattern', [ltrim($fields['pattern'], '_'), '_'.ltrim($fields['pattern'], '_')]);
            if ($duplicates->exists()) {
                self::invalid('pattern', 'This context already has that pattern at this priority.');
            }
            return;
        }
        $assetKind = $kind === 'load-balancing' ? 'server' : 'carrier';
        $asset = CarrierAsset::where('organization_id', $org)->where('code', $fields['asset_code'])
            ->where('kind', $assetKind)->whereNull('archived_at')->exists();
        if (!$asset || (clone $others)->where('fields->asset_code', $fields['asset_code'])->exists()) {
            self::invalid('asset_code', 'Choose an active inventory asset without another profile.');
        }
        if ($kind === 'load-balancing') {
            if ($fields['driver'] === 'chan_sip' && $fields['major'] !== '20') {
                self::invalid('driver', 'chan_sip requires a legacy Asterisk 20 installation with the module loaded.');
            }
            if ($fields['reserve'] > $fields['channel_limit']) {
                self::invalid('reserve', 'Reserved channels exceed the configured node limit.');
            }
            if ($others->whereRaw("lower(fields->>'host') = ?", [strtolower($fields['host'])])
                ->where('fields->port', $fields['port'])->exists()) {
                self::invalid('host', 'This SIP destination already has a node profile.');
            }
        } elseif ($fields['media'] === 'SRTP-SDES' && $fields['transport'] !== 'TLS') {
            self::invalid('transport', 'Use TLS signaling for the SDES profile.');
        }
        if ($kind === 'sip-profiles') {
            TrunkRoutingRules::validate($fields);
        }
        if (preg_match('/^[\d.]+$/D', $fields['host']) && !filter_var($fields['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            self::invalid('host', 'Enter a valid IPv4 address or DNS hostname.');
        }
    }

    private static function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages(['fields.'.$field => [$message]]);
    }

    public function preview(int $org, array $input): array
    {
        $snapshot = isset($input['opensips_sample']) ? OpenSipsSnapshot::parse($input['opensips_sample']) : null;
        $rows = ConfigurationRecord::where('organization_id', $org)->whereIn('kind', self::KINDS)
            ->orderBy('id')->get()->groupBy('kind');
        $entries = $rows->get('dialplan-entries', collect())->filter(function ($row) use ($input) {
            $f = $row->fields;
            if ($f['status'] !== 'enabled' || $f['context'] !== $input['context']) {
                return false;
            }
            $pattern = strtr(ltrim($f['pattern'], '_'), ['X'=>'[0-9]', 'Z'=>'[1-9]', 'N'=>'[2-9]', '.'=>'[0-9]+']);
            return preg_match('/^'.$pattern.'$/D', $input['extension']) === 1;
        })->sort(static fn ($a, $b) => $a->fields['priority'] <=> $b->fields['priority'] ?: $a->id <=> $b->id);
        $entry = $entries->first();
        $result = ['source'=>'simulation', 'decision'=>'unavailable', 'reason'=>'no_matching_entry',
            'entry'=>null, 'node'=>null, 'trunk'=>null, 'peer'=>null, 'driver'=>null,
            'node_channels'=>0, 'trunk_channels'=>0, 'free_after'=>null, 'destination'=>null, 'group_id'=>null,
            'proxy_dialogs_free'=>null, 'trunk_free_after'=>null,
            'campaign_revision'=>null, 'call_kind'=>$input['call_kind'] ?? null, 'preferred_trunk'=>null,
            'selection'=>null, 'trace'=>[]];
        $preference = null;
        if (isset($input['campaign_id'])) {
            $preference = $this->campaigns->read($org, $input['campaign_id'], $input['call_kind']);
            $result['campaign_revision'] = $preference['revision'];
            $result['preferred_trunk'] = $preference['trunk'];
            $result['trace'][] = self::step('campaign', !$preference['block'], $preference['block'] ?? 'published_revision');
            if ($preference['block']) {
                $result['reason'] = $preference['block'];
                return $result;
            }
        }
        $result['trace'][] = self::step('dialplan', $entry !== null, $entry ? 'matched' : 'no_matching_entry');
        if (!$entry) {
            return $result;
        }
        $group = $entry->fields['group_id'];
        $three = $entry->fields['bridge'] === 'three-way';
        $result = array_replace($result, ['entry'=>$entry->name, 'group_id'=>$group,
            'node_channels'=>$three ? 3 : 2, 'trunk_channels'=>$three ? 2 : 1]);
        $assets = CarrierAsset::where('organization_id', $org)->whereNull('archived_at')->pluck('kind', 'code');
        $candidates = [];
        foreach ($rows->get('load-balancing', collect()) as $row) {
            $f = $row->fields;
            $free = self::headroom($f, $group);
            $uri = 'sip:'.strtolower($f['host']).':'.$f['port'];
            if ($assets->get($f['asset_code']) !== 'server' || $free < $result['node_channels']) {
                continue;
            }
            $slots = intdiv($free, $result['node_channels']);
            $dialogs = $snapshot[$uri] ?? null;
            if ($snapshot !== null) {
                $slots = min($slots, intdiv($dialogs ?? 0, $result['trunk_channels']));
            }
            if ($slots === 0) {
                continue;
            }
            $candidates[] = ['code'=>$f['asset_code'], 'driver'=>$f['driver'], 'free'=>$free,
                'uri'=>$uri, 'slots'=>$slots, 'dialogs'=>$dialogs];
        }
        usort($candidates, static fn ($a, $b) => $b['slots'] <=> $a['slots']
            ?: $b['free'] <=> $a['free'] ?: strcmp($a['code'], $b['code']));
        $result['reason'] = 'no_eligible_node';
        $result['trace'][] = self::step('voice_node', $candidates !== [], $candidates ? 'node_capacity_available' : 'no_eligible_node');
        if (!$candidates) {
            return $result;
        }
        $pairs = [];
        foreach ($rows->get('sip-profiles', collect()) as $row) {
            $f = $row->fields;
            if ($assets->get($f['asset_code']) !== 'carrier' || self::headroom($f, $group) < $result['trunk_channels']
                || ($three && $f['three_way'] !== 'enabled')
                || !TrunkRoutingRules::allows($f, $input['extension'], $input['lead'] ?? [])) {
                continue;
            }
            foreach ($input['peer_offer'] ?? [] as $key => $value) {
                if ($f[$key] !== $value) {
                    continue 2;
                }
            }
            foreach ($candidates as $node) {
                if ($f['driver'] === $node['driver']) {
                    $pairs[] = [$f, $node];
                    break;
                }
            }
        }
        if (!$pairs) {
            $result['reason'] = 'no_compatible_trunk';
            $result['trace'][] = self::step('trunk', false, 'no_compatible_trunk');
            return $result;
        }
        $selected = $pairs[$input['sequence'] % count($pairs)];
        $selection = 'rotation';
        if ($preference['configured'] ?? false) {
            $selection = 'fallback';
            foreach ($pairs as $pair) {
                if ($pair[0]['asset_code'] === $preference['trunk']) {
                    $selected = $pair;
                    $selection = 'preferred';
                    break;
                }
            }
        }
        [$trunk, $node] = $selected;
        $result['selection'] = $selection;
        $result['trace'][] = self::step('trunk', true, $selection);
        return array_replace($result, ['decision'=>'planned', 'reason'=>'capacity_available', 'node'=>$node['code'],
            'trunk'=>$trunk['asset_code'], 'peer'=>$trunk['peer'], 'driver'=>$node['driver'],
            'free_after'=>$node['free'] - $result['node_channels'], 'destination'=>$node['uri'],
            'proxy_dialogs_free'=>$node['dialogs'],
            'trunk_free_after'=>self::headroom($trunk, $group) - $result['trunk_channels']]);
    }

    private static function step(string $stage, bool $passed, string $reason): array
    {
        return ['stage'=>$stage, 'outcome'=>$passed ? 'passed' : 'blocked', 'reason'=>$reason];
    }

    private static function headroom(array $f, int $group): int
    {
        if ($f['status'] !== 'ready' || $f['group_id'] !== $group || !isset($f['used_channels'])) {
            return 0;
        }
        return max(0, $f['channel_limit'] - $f['used_channels'] - ($f['reserve'] ?? 0));
    }
}
