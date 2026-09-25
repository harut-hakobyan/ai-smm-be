<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BusinessProfileLengthTest extends TestCase
{
    use RefreshDatabase;

    public function test_description_brand_tone_and_ai_instructions_accept_up_to_15000_characters(): void
    {
        [$user, $tenant] = $this->tenantOwner();

        $payload = [
            'description' => str_repeat('a', 15000),
            'brand_tone' => str_repeat('b', 15000),
            'ai_instructions' => str_repeat('c', 15000),
        ];

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/business-profile', $payload)
            ->assertOk()
            ->assertJsonPath('data.description', $payload['description'])
            ->assertJsonPath('data.brand_tone', $payload['brand_tone'])
            ->assertJsonPath('data.ai_instructions', $payload['ai_instructions']);
    }

    public function test_description_brand_tone_and_ai_instructions_reject_more_than_15000_characters(): void
    {
        [$user, $tenant] = $this->tenantOwner();

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/business-profile', [
                'description' => str_repeat('a', 15001),
                'brand_tone' => str_repeat('b', 15001),
                'ai_instructions' => str_repeat('c', 15001),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['description', 'brand_tone', 'ai_instructions']);
    }

    /** @return array{0:User,1:Tenant} */
    private function tenantOwner(): array
    {
        $user = User::query()->create([
            'name' => 'Owner',
            'email' => uniqid('owner-', true).'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Example Business',
            'slug' => uniqid('example-', false),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

        BusinessProfile::query()->create([
            'tenant_id' => $tenant->id,
            'business_name' => 'Example Business',
            'description' => '',
            'brand_tone' => '',
            'languages' => [],
            'goals' => [],
        ]);

        return [$user, $tenant];
    }
}
