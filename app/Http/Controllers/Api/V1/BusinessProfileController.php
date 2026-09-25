<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BusinessProfileController extends Controller
{
    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => $tenant->businessProfile]);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'business_name' => ['sometimes', 'required', 'string', 'max:160'],
            'industry' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:15000'],
            'website' => ['nullable', 'url:http,https', 'max:500'],
            'phone' => ['nullable', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:120'],
            'languages' => ['nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'max:12'],
            'goals' => ['nullable', 'array', 'max:20'],
            'goals.*' => ['string', 'max:100'],
            'brand_tone' => ['nullable', 'string', 'max:15000'],
            'ai_instructions' => ['nullable', 'string', 'max:15000'],
        ]);

        $profile = $tenant->businessProfile()->updateOrCreate(['tenant_id' => $tenant->id], $validated);

        if (isset($validated['business_name'])) {
            $tenant->forceFill(['name' => $validated['business_name']])->save();
        }

        return response()->json(['data' => $profile->refresh()]);
    }
}
