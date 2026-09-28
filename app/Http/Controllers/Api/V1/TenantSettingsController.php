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
            'allow_ai_images' => ['sometimes', 'boolean'],
            'allow_ai_story_images' => ['sometimes', 'boolean'],
            'story_visual_mode' => [
                'sometimes',
                'in:smart_real_media,ai_enhance,ai_full_creative',
            ],
            'critic_auto_mode' => ['sometimes', 'boolean'],
            'critic_approval_threshold' => [
                'sometimes',
                'integer',
                'min:0',
                'max:100',
            ],
            'critic_max_revisions' => [
                'sometimes',
                'integer',
                'min:0',
                'max:3',
            ],
            'trend_auto_refresh' => ['sometimes', 'boolean'],
            'trend_refresh_interval_hours' => [
                'sometimes',
                'integer',
                'in:3,6,12,24',
            ],
            'market_auto_refresh' => ['sometimes', 'boolean'],
            'market_refresh_interval_hours' => [
                'sometimes',
                'integer',
                'in:6,12,24,48,72,168',
            ],
            'market_country' => ['sometimes', 'nullable', 'string', 'size:2'],
            'market_region' => ['sometimes', 'nullable', 'string', 'max:120'],
            'market_city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'website_auto_sync' => ['sometimes', 'boolean'],
            'website_sync_interval_hours' => [
                'sometimes',
                'integer',
                'in:3,6,12,24,48,72,168',
            ],
            'conversation_intelligence_enabled' => ['sometimes', 'boolean'],
            'instagram_sales_pipeline_enabled' => ['sometimes', 'boolean'],
            'reply_drafts_enabled' => ['sometimes', 'boolean'],
            'reply_sending_enabled' => ['sometimes', 'boolean'],
            'approval_mode' => ['sometimes', 'in:draft,approval_required,auto_publish'],
            'default_languages' => ['sometimes', 'array', 'max:10'],
            'default_languages.*' => ['string', 'max:12'],
            'agent_overrides' => ['sometimes', 'array'],
            'agent_overrides.*' => ['boolean'],
        ]);

        if (array_key_exists('market_country', $validated)
            && is_string($validated['market_country'])) {
            $validated['market_country'] = strtoupper(trim($validated['market_country']));
        }

        if (array_key_exists('allow_ai_images', $validated)
            && $validated['allow_ai_images'] === false) {
            $validated['allow_ai_story_images'] = false;
            $validated['story_visual_mode'] = 'smart_real_media';
        }

        if (array_key_exists('allow_ai_story_images', $validated)
            && $validated['allow_ai_story_images'] === true) {
            $validated['allow_ai_images'] = true;
        }

        if (array_key_exists('story_visual_mode', $validated)) {
            if ($validated['story_visual_mode'] === 'smart_real_media') {
                $validated['allow_ai_story_images'] = false;
            } elseif (($validated['allow_ai_story_images'] ?? null) !== false) {
                $validated['allow_ai_story_images'] = true;
            }
        }

        if (array_key_exists('allow_ai_story_images', $validated)
            && $validated['allow_ai_story_images'] === false) {
            $validated['story_visual_mode'] = 'smart_real_media';
        }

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