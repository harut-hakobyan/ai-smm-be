<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;

final class SocialConnectionController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        return response()->json([
            'data' => $tenant->socialConnections()
                ->select([
                    'id', 'tenant_id', 'platform', 'account_id', 'username', 'status',
                    'connected_at', 'token_expires_at', 'created_at', 'updated_at',
                ])
                ->orderBy('platform')
                ->get(),
        ]);
    }
}
