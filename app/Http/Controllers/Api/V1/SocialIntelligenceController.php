<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Social\BuildTenantAgentHealth;
use App\Services\Social\BuildTenantAudienceIntelligence;
use App\Services\Social\BuildTenantContentFatigue;
use Illuminate\Http\JsonResponse;

final class SocialIntelligenceController extends Controller
{
    public function show(
        Tenant $tenant,
        BuildTenantAudienceIntelligence $audience,
        BuildTenantContentFatigue $fatigue,
        BuildTenantAgentHealth $health,
    ): JsonResponse {
        return response()->json([
            'data' => [
                'audience' => $audience->build($tenant),
                'content_fatigue' => $fatigue->build($tenant),
                'agent_health' => $health->build($tenant),
            ],
        ]);
    }
}
