<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Social\ReviewTenantContentDraft;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ContentCriticPolicyTest extends TestCase
{
    public function test_auto_mode_preserves_existing_threshold(): void
    {
        $this->assertSame(
            'approved',
            $this->status(85, 90, 80, 80, 70, true, 99),
        );
    }

    public function test_custom_95_does_not_approve_94(): void
    {
        $this->assertSame(
            'needs_revision',
            $this->status(94, 100, 100, 100, 100, false, 95),
        );

        $this->assertSame(
            'approved',
            $this->status(95, 100, 100, 100, 100, false, 95),
        );
    }

    public function test_custom_threshold_never_bypasses_factual_hard_stop(): void
    {
        $this->assertSame(
            'rejected',
            $this->status(100, 69, 100, 100, 100, false, 0),
        );
    }

    private function status(
        int $score,
        int $factual,
        int $brand,
        int $language,
        int $repetition,
        bool $autoMode,
        int $threshold,
    ): string {
        $reflection = new ReflectionClass(ReviewTenantContentDraft::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('status');

        return $method->invoke(
            $service,
            $score,
            $factual,
            $brand,
            $language,
            $repetition,
            $autoMode,
            $threshold,
        );
    }
}