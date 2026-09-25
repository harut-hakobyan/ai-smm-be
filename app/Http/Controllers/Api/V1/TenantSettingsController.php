<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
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
            'content_fatigue_enabled' => ['sometimes', 'boolean'],
            'fatigue_window_days' => ['sometimes', 'integer', 'min:7', 'max:120'],
            'fatigue_medium_threshold' => ['sometimes', 'integer', 'min:25', 'max:90'],
            'fatigue_high_threshold' => ['sometimes', 'integer', 'min:40', 'max:100'],
            'audience_intelligence_enabled' => ['sometimes', 'boolean'],
            'audience_learning_window_days' => ['sometimes', 'integer', 'min:30', 'max:365'],
            'agent_health_enabled' => ['sometimes', 'boolean'],
            'seasonality_intelligence_enabled' => ['sometimes', 'boolean'],
            'seasonality_learning_window_days' => ['sometimes', 'integer', 'min:90', 'max:730'],
            'seasonality_horizon_months' => ['sometimes', 'integer', 'min:1', 'max:6'],
            'trend_intelligence_enabled' => ['sometimes', 'boolean'],
            'trend_lookback_days' => ['sometimes', 'integer', 'min:3', 'max:30'],
            'trend_refresh_hours' => ['sometimes', 'integer', 'min:6', 'max:72'],
            'campaign_planner_enabled' => ['sometimes', 'boolean'],
            'campaign_horizon_weeks' => ['sometimes', 'integer', 'min:1', 'max:4'],
            'campaign_replan_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'approval_mode' => ['sometimes', 'in:draft,approval_required,auto_publish'],
            'default_languages' => ['sometimes', 'array', 'max:10'],
            'default_languages.*' => ['string', 'max:12'],
        ]);

        $settings = $tenant->settings()->updateOrCreate(['tenant_id' => $tenant->id], $validated);
        return response()->json(['data' => $settings->refresh()]);
    }
}
