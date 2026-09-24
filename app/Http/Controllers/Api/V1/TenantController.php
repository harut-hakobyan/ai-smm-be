<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TenantController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $request->user()->tenants()->with('businessProfile')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'industry' => ['nullable', 'string', 'max:120'],
            'website' => ['nullable', 'url:http,https', 'max:500'],
            'timezone' => ['nullable', 'timezone'],
            'languages' => ['nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'max:12'],
        ]);

        $tenant = DB::transaction(function () use ($request, $validated): Tenant {
            $base = Str::slug($validated['name']) ?: 'workspace';
            $slug = $base.'-'.Str::lower(Str::random(6));

            $tenant = Tenant::query()->create([
                'name' => $validated['name'],
                'slug' => $slug,
                'status' => 'active',
                'timezone' => $validated['timezone'] ?? 'Asia/Yerevan',
            ]);

            $tenant->users()->attach($request->user()->id, ['role' => 'owner']);

            BusinessProfile::query()->create([
                'tenant_id' => $tenant->id,
                'business_name' => $validated['name'],
                'industry' => $validated['industry'] ?? null,
                'website' => $validated['website'] ?? null,
                'languages' => $validated['languages'] ?? ['en'],
                'goals' => [],
            ]);

            TenantSetting::query()->create(['tenant_id' => $tenant->id]);

            return $tenant;
        });

        return response()->json(['data' => $tenant->load('businessProfile', 'settings')], 201);
    }

    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => $tenant->load('businessProfile', 'settings')]);
    }
}
