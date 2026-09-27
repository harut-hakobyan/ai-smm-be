<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialAssetRequest;
use App\Models\Tenant;
use App\Services\Social\DeclineDirectorAssetRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class DirectorAssetRequestController extends Controller
{
    public function decline(
        Request $request,
        Tenant $tenant,
        SocialAssetRequest $assetRequest,
        DeclineDirectorAssetRequest $decliner,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        abort_unless($assetRequest->tenant_id === $tenant->id, 404);

        try {
            $row = $decliner->decline(
                $tenant,
                $assetRequest,
                $request->user()?->id,
            );
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'data' => [
                'id' => $row->id,
                'status' => $row->status,
                'subject' => $row->subject,
            ],
        ], 202);
    }

    private function ensureCanManage(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }
}
