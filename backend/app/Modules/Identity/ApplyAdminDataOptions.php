<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * VICIdial's data-hiding admin options for a level 8 Admin, applied to what the API returns to them:
 * Admin Hide Phone Data (1 hides a customer number, N_DIGITS keeps the last N digits), Admin Hide Lead Data (lead
 * fields and customer names) and Realtime Block User Info (agent names in live monitoring). Customer data leaves only
 * through the listed screens, so a file export that would carry it is refused instead of masked. A Super Admin and the
 * other roles are never affected.
 */
final class ApplyAdminDataOptions
{
    /** Screens that carry customer phone numbers, lead data or agent names. */
    private const SCREENS = '#^/?api/v1/(?:organizations/\d+/(?:call-history|calls|softphone/calls|disposition-activity|lead-lists/\d+/records|lead-search|callbacks|recordings|monitoring|dispositions)|identity/users/\d+/stats)#';
    private const PHONE_KEYS = ['number', 'phone_number', 'customer_number'];
    private const NAME_KEYS = ['customer_name', 'lead_name'];
    private const AGENT_KEYS = ['user', 'agent', 'agent_name'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $options = $user !== null && $user->platform_role === User::ROLES['admin'] ? ($user->vicidial['settings'] ?? []) : [];
        $phone = (string) ($options['admin_hide_phone_data'] ?? '0');
        $lead = (string) ($options['admin_hide_lead_data'] ?? '0') === '1';
        $block = (string) ($options['realtime_block_user_info'] ?? '0') === '1';
        if ($phone === '0' && ! $lead && ! $block) {
            return $next($request);
        }
        if (($phone !== '0' || $lead) && $request->routeIs('disposition-activity.export')) {
            abort(403, 'This export carries customer data that your account may not see.');
        }
        $response = $next($request);
        if (! $response instanceof JsonResponse || preg_match(self::SCREENS, $request->path()) !== 1) {
            return $response;
        }
        $data = $response->getData(true);
        if (is_array($data)) {
            $response->setData($this->mask($data, $phone, $lead, $block));
        }

        return $response;
    }

    private function mask(array $data, string $phone, bool $lead, bool $block): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = ($key === 'attributes' && $lead)
                    ? array_map(fn ($v) => is_scalar($v) && $v !== '' ? '***' : $v, $value)
                    : $this->mask($value, $phone, $lead, $block);
            } elseif (is_string($value) && $value !== '') {
                if ($phone !== '0' && in_array($key, self::PHONE_KEYS, true)) {
                    $data[$key] = $this->hide($value, $phone);
                } elseif ($lead && in_array($key, self::NAME_KEYS, true)) {
                    $data[$key] = '***';
                } elseif ($block && in_array($key, self::AGENT_KEYS, true)) {
                    $data[$key] = '***';
                }
            }
        }

        return $data;
    }

    /** Only customer numbers are hidden: extensions and short codes (fewer than seven digits) stay readable. */
    private function hide(string $value, string $mode): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($digits) < 7) {
            return $value;
        }
        $keep = preg_match('/^([1-4])_DIGITS$/D', $mode, $m) === 1 ? (int) $m[1] : 0;

        return str_repeat('*', max(1, strlen($digits) - $keep)).($keep > 0 ? substr($digits, -$keep) : '');
    }
}
