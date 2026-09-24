<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:10', 'max:255', 'confirmed'],
            'business_name' => ['required', 'string', 'max:160'],
            'industry' => ['nullable', 'string', 'max:120'],
            'website' => ['nullable', 'url:http,https', 'max:500'],
            'timezone' => ['nullable', 'timezone'],
            'languages' => ['nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'max:12'],
        ]);

        [$user, $tenant] = DB::transaction(function () use ($validated): array {
            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => Str::lower($validated['email']),
                'password' => $validated['password'],
            ]);

            $tenant = Tenant::query()->create([
                'name' => $validated['business_name'],
                'slug' => $this->uniqueSlug($validated['business_name']),
                'status' => 'active',
                'timezone' => $validated['timezone'] ?? 'Asia/Yerevan',
            ]);

            $tenant->users()->attach($user->id, ['role' => 'owner']);

            BusinessProfile::query()->create([
                'tenant_id' => $tenant->id,
                'business_name' => $validated['business_name'],
                'industry' => $validated['industry'] ?? null,
                'website' => $validated['website'] ?? null,
                'languages' => $validated['languages'] ?? ['en'],
                'goals' => [],
            ]);

            TenantSetting::query()->create(['tenant_id' => $tenant->id]);

            return [$user, $tenant];
        });

        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json([
            'data' => [
                'user' => $user,
                'tenant' => $tenant->load('businessProfile', 'settings'),
            ],
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', Str::lower($validated['email']))->first();
        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'The supplied credentials are invalid.']);
        }

        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return $this->me($request);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        return response()->json([
            'data' => [
                'user' => $user,
                'tenants' => $user?->tenants()->with('businessProfile')->orderBy('name')->get() ?? [],
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['data' => null]);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'workspace';
        do {
            $slug = $base.'-'.Str::lower(Str::random(6));
        } while (Tenant::query()->where('slug', $slug)->exists());

        return $slug;
    }
}
