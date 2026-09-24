<?php
declare(strict_types=1);
namespace App\Http\Middleware;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureTenantMembership
{
    public function __construct(private readonly CurrentTenant $currentTenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $request->route('tenant');
        if (! $tenant instanceof Tenant) {
            abort(404);
        }

        $user = $request->user();
        if ($user === null || ! $user->tenants()->whereKey($tenant->getKey())->exists()) {
            abort(404);
        }

        $this->currentTenant->set($tenant);
        try {
            return $next($request);
        } finally {
            $this->currentTenant->clear();
        }
    }
}
