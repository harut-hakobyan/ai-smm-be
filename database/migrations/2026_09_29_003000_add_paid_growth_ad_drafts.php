<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('paid_growth_ad_drafts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_growth_plan_id')
                ->constrained('paid_growth_plans')
                ->cascadeOnDelete();
            $table->foreignId('paid_growth_plan_item_id')
                ->constrained('paid_growth_plan_items')
                ->cascadeOnDelete();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('status', 32)->default('draft')->index();
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('objective_intent', 64);
            $table->string('destination', 48);
            $table->string('currency', 8)->nullable();
            $table->decimal('daily_budget', 14, 2)->nullable();
            $table->string('selected_ad_account_id', 64)->nullable();
            $table->json('commercial_snapshot');
            $table->json('targeting_snapshot');
            $table->json('creative_snapshot');
            $table->json('meta_payload_preview');
            $table->json('readiness');
            $table->json('safety_constraints');
            $table->foreignId('approved_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'paid_growth_plan_item_id', 'version'],
                'paid_growth_draft_item_version_idx',
            );
            $table->index(
                ['tenant_id', 'status', 'created_at'],
                'paid_growth_draft_status_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_ad_drafts');
    }
};
