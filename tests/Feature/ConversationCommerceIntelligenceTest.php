<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Models\SocialInstagramSalesConversation;
use App\Models\Tenant;
use App\Services\Social\BuildConversationCommerceIntelligence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ConversationCommerceIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_builds_privacy_safe_quality_and_lost_sale_aggregates(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Commerce Shop',
            'slug' => 'commerce-shop-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-test',
            'username' => 'test-shop',
            'status' => 'active',
        ]);

        $this->conversation($tenant, $connection, 'high_intent', 80, 'high_intent', 'price_too_high', 'medium');
        $this->conversation($tenant, $connection, 'order_placed', 100, 'order', null, null);
        $this->conversation($tenant, $connection, 'lead', 60, 'qualified', 'delivery_problem', 'high');
        $this->conversation($tenant, $connection, 'lead', 55, 'qualified', null, null, now()->subDays(4));
        $this->conversation($tenant, $connection, 'cancelled', 20, 'low', 'explicit_cancellation', 'high');

        $result = app(BuildConversationCommerceIntelligence::class)->build($tenant, 90);

        $this->assertTrue($result['ready']);
        $this->assertSame(5, $result['conversations']);
        $this->assertSame(4, $result['qualified_conversations']);
        $this->assertSame(2, $result['high_intent_conversations']);
        $this->assertSame(1, $result['orders_placed']);
        $this->assertSame(1, $result['cancelled']);
        $this->assertSame(1, $result['stalled_without_order']);
        $this->assertTrue($result['rules']['raw_dm_text_excluded']);
        $this->assertTrue($result['rules']['customer_identity_excluded']);

        $reasons = collect($result['lost_sale_reasons'])->keyBy('reason');
        $this->assertTrue($reasons->has('price_too_high'));
        $this->assertTrue($reasons->has('delivery_problem'));
        $this->assertTrue($reasons->has('explicit_cancellation'));
        $this->assertTrue($reasons->has('stalled_without_order'));
    }

    private function conversation(
        Tenant $tenant,
        SocialConnection $connection,
        string $status,
        int $qualityScore,
        string $qualityBand,
        ?string $lostReason,
        ?string $lostConfidence,
        mixed $lastActivity = null,
    ): void {
        SocialInstagramSalesConversation::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'participant_hash' => hash('sha256', uniqid('', true)),
            'status' => $status,
            'status_source' => 'ai',
            'confidence' => 'high',
            'quality_score' => $qualityScore,
            'quality_band' => $qualityBand,
            'last_lost_sale_reason' => $lostReason,
            'lost_sale_confidence' => $lostConfidence,
            'lost_sale_evidence_summary' => $lostReason ? 'Privacy-safe explicit blocker.' : null,
            'lost_sale_at' => $lostReason ? now() : null,
            'latest_intent' => 'booking_order',
            'event_count' => 2,
            'last_activity_at' => $lastActivity ?? now(),
        ]);
    }
}
