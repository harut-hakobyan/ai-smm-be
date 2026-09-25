<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Social\BuildTenantAgentHealth;
use App\Services\Social\BuildTenantAudienceIntelligence;
use App\Services\Social\BuildTenantContentFatigue;
use App\Services\Social\BuildTenantPublicationPerformanceIntelligence;
use App\Services\Social\BuildTenantReelIntelligence;
use App\Services\Social\BuildTenantSeasonalityIntelligence;
use App\Services\Social\BuildTenantScheduleIntelligence;
use App\Services\Social\BuildTenantVisualIntelligence;
use Illuminate\Http\JsonResponse;

final class SocialIntelligenceController extends Controller
{
    public function show(
        Tenant $tenant,
        BuildTenantAudienceIntelligence $audience,
        BuildTenantContentFatigue $fatigue,
        BuildTenantVisualIntelligence $visual,
        BuildTenantReelIntelligence $reels,
        BuildTenantPublicationPerformanceIntelligence $publicationPerformance,
        BuildTenantSeasonalityIntelligence $seasonality,
        BuildTenantScheduleIntelligence $schedule,
        BuildTenantAgentHealth $health,
    ): JsonResponse {
        return response()->json([
            'data' => [
                'audience' => $audience->build($tenant),
                'content_fatigue' => $fatigue->build($tenant),
                'visual' => $visual->build($tenant),
                'reels' => $reels->build($tenant),
                'publication_performance' => $publicationPerformance->build($tenant),
                'seasonality' => $seasonality->build($tenant),
                'schedule' => $schedule->build($tenant),
                'agent_health' => $health->build($tenant),
            ],
        ]);
    }
}
