<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Models\BusinessProfile;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_cannot_read_another_users_tenant(): void
    {
        $owner = User::query()->create([
            'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'password-1234',
        ]);
        $intruder = User::query()->create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => 'password-1234',
        ]);
        $tenant = Tenant::query()->create([
            'name' => 'Flower Shop', 'slug' => 'flower-shop',
            'status' => 'active', 'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($owner->id, ['role' => 'owner']);
        BusinessProfile::query()->create([
            'tenant_id' => $tenant->id, 'business_name' => 'Flower Shop',
            'languages' => ['hy', 'ru'], 'goals' => [],
        ]);
        TenantSetting::query()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($intruder)
            ->getJson('/api/v1/tenants/flower-shop')
            ->assertNotFound();
    }
}
