<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateSettingsRequest;
use App\Services\AuditLogger;
use App\Services\StoreSettings;
use Illuminate\Http\JsonResponse;

/**
 * Store, payment and notification settings, for the admin only (FR-SET-01..04). Secret values are never
 * returned; the response only says whether each one is set.
 */
class SettingController extends Controller
{
    public function __construct(private readonly StoreSettings $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings->all()]);
    }

    public function update(UpdateSettingsRequest $request, AuditLogger $auditLogger): JsonResponse
    {
        $values = $request->settingValues();
        $secretKeys = array_keys(array_filter(StoreSettings::definitions(), fn (array $definition): bool => $definition['secret'] ?? false));

        $this->settings->update($values, $request->user());

        $auditLogger->record($request->user(), 'settings.updated', changes: [
            'new' => array_diff_key($values, array_flip($secretKeys)),
            'secrets_changed' => array_values(array_intersect(array_keys($values), $secretKeys)),
        ]);

        return response()->json(['data' => $this->settings->all()]);
    }
}
