<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialConnection;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SocialConnectionController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        return response()->json([
            'data' => $tenant->socialConnections()
                ->select([
                    'id', 'tenant_id', 'platform', 'account_id', 'username', 'status',
                    'profile_data', 'connected_at', 'token_expires_at', 'last_synced_at',
                    'sync_error', 'created_at', 'updated_at',
                ])
                ->orderBy('platform')
                ->get(),
        ]);
    }

    public function destroy(Request $request, Tenant $tenant, int $connection): JsonResponse
    {
        $this->ensureCanManageConnections($request, $tenant);

        $socialConnection = SocialConnection::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($connection)
            ->firstOrFail();

        $socialConnection->forceFill([
            'access_token' => null,
            'refresh_token' => null,
            'status' => 'disconnected',
            'token_expires_at' => null,
        ])->save();

        return response()->json(['data' => null]);
    }

    private function ensureCanManageConnections(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        $role = $membership?->pivot?->role;

        abort_unless(in_array($role, ['owner', 'admin'], true), 403);
    }
}
