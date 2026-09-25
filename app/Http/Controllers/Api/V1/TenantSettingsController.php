<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TenantSettingsController extends Controller
{
    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => $tenant->settings]);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );

        $validated = $request->validate([
            'autopilot_enabled' => ['sometimes', 'boolean'],
            'publishing_enabled' => ['sometimes', 'boolean'],
            'conversation_intelligence_enabled' => ['sometimes', 'boolean'],
            'reply_drafts_enabled' => ['sometimes', 'boolean'],
            'reply_sending_enabled' => ['sometimes', 'boolean'],
            'approval_mode' => ['sometimes', 'in:draft,approval_required,auto_publish'],
            'default_languages' => ['sometimes', 'array', 'max:10'],
            'default_languages.*' => ['string', 'max:12'],
            'agent_overrides' => ['sometimes', 'array'],
            'agent_overrides.*' => ['boolean'],
        ]);

        if (array_key_exists('agent_overrides', $validated)) {
            $validated['agent_overrides'] = collect($validated['agent_overrides'])
                ->only(TenantSetting::AGENT_KEYS)
                ->map(static fn ($enabled): bool => (bool) $enabled)
                ->all();
        }

        $settings = $tenant->settings()->updateOrCreate(['tenant_id' => $tenant->id], $validated);
        return response()->json(['data' => $settings->refresh()]);
    }
}
