<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\AnalyzeTenantSourceImageJob;
use App\Models\BusinessProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class SourceMediaLibraryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_upload_image_and_queue_ai_analysis(): void
    {
        Queue::fake();
        Storage::fake('local');

        [$user, $tenant] = $this->tenantOwner();

        $response = $this->actingAs($user)->post(
            '/api/v1/tenants/'.$tenant->slug.'/source-assets',
            [
                'file' => $this->fakeJpeg('bouquet.jpg'),
                'title' => 'Pink bouquet',
                'tags' => ['flowers', 'pink'],
            ],
            ['Accept' => 'application/json'],
        );

        $response
            ->assertCreated()
            ->assertJsonPath('data.asset_type', 'image')
            ->assertJsonPath('data.ai_enabled', true)
            ->assertJsonPath('data.analysis_status', 'pending')
            ->assertJsonPath('data.title', 'Pink bouquet')
            ->assertJsonPath('data.usage_count', 0);

        $assetId = (int) $response->json('data.id');

        Queue::assertPushed(
            AnalyzeTenantSourceImageJob::class,
            static fn (AnalyzeTenantSourceImageJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->assetId === $assetId,
        );

        $this->assertDatabaseHas('social_source_assets', [
            'id' => $assetId,
            'tenant_id' => $tenant->id,
            'ai_enabled' => true,
            'asset_type' => 'image',
            'usage_count' => 0,
        ]);
    }

    public function test_owner_can_disable_asset_for_ai_without_archiving_it(): void
    {
        Queue::fake();
        Storage::fake('local');

        [$user, $tenant] = $this->tenantOwner();

        $upload = $this->actingAs($user)->post(
            '/api/v1/tenants/'.$tenant->slug.'/source-assets',
            ['file' => UploadedFile::fake()->image('bouquet.jpg', 1080, 1350)],
            ['Accept' => 'application/json'],
        )->assertCreated();

        $assetId = (int) $upload->json('data.id');

        $this->actingAs($user)
            ->patchJson(
                '/api/v1/tenants/'.$tenant->slug.'/source-assets/'.$assetId,
                ['ai_enabled' => false],
            )
            ->assertOk()
            ->assertJsonPath('data.ai_enabled', false)
            ->assertJsonPath('data.analysis_status', 'disabled');

        $this->assertDatabaseHas('social_source_assets', [
            'id' => $assetId,
            'status' => 'active',
            'ai_enabled' => false,
        ]);
    }

    private function fakeJpeg(string $name): UploadedFile
    {
        $bytes = base64_decode(
            '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EH//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/EH//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/EH//2Q==',
            true,
        );

        return UploadedFile::fake()->createWithContent(
            $name,
            is_string($bytes) ? $bytes : '',
        );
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
            'name' => 'Muse Flower',
            'slug' => uniqid('muse-', false),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

        BusinessProfile::query()->create([
            'tenant_id' => $tenant->id,
            'business_name' => 'Muse Flower',
            'description' => '',
            'brand_tone' => '',
            'languages' => [],
            'goals' => [],
        ]);

        return [$user, $tenant];
    }
}
