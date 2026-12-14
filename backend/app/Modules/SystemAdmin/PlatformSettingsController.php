<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\IdentityInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PlatformSettingsController
{
    public function __construct(private readonly PlatformSettings $settings) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($request, $this->settings->view());
    }

    public function update(Request $request): JsonResponse
    {
        $input = IdentityInput::read($request, ['expected_revision' => ['required', 'integer', 'min:1'], 'values' => ['required', 'array']]);

        return ApiResponse::success($request, $this->settings->update($request, (int) $input['expected_revision'], $input['values']));
    }

    /** The few settings every signed-in screen may need. Nothing sensitive is ever in this list. */
    public function display(Request $request): JsonResponse
    {
        $labels = [];
        foreach (PlatformSettings::catalog() as $section) {
            if ($section['id'] !== 'labels') {
                continue;
            }
            foreach ($section['fields'] as $field) {
                $text = trim((string) $this->settings->get($field['key']));
                if ($text !== '') {
                    $labels[substr($field['key'], 6)] = $text;
                }
            }
        }

        return ApiResponse::success($request, [
            'admin_records_per_page' => $this->settings->int('admin_records_per_page'),
            'hide_label_in_call_logs' => $this->settings->get('hide_label_in_call_logs') === 'Y',
            'callback_time_24hour' => $this->settings->get('callback_time_24hour') === '1',
            'labels' => (object) $labels,
        ]);
    }
}
