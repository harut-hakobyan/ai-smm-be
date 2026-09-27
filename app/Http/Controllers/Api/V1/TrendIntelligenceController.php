<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Social\ManageTenantTrendRefresh;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TrendIntelligenceController extends Controller
{
    public function show(
        Tenant $tenant,
        ManageTenantTrendRefresh $trends,
    ): JsonResponse {
        return response()->json([
            'data' => $trends->status($tenant),
        ]);
    }

    public function refresh(
        Request $request,
        Tenant $tenant,
        ManageTenantTrendRefresh $trends,
    ): JsonResponse {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );

        return response()->json([
            'data' => $trends->refreshIfNeeded($tenant, true),
        ]);
    }
}
