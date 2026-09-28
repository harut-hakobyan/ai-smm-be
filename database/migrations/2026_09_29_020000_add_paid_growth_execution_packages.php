<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('paid_growth_execution_packages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_growth_ad_draft_id')
                ->constrained('paid_growth_ad_drafts')
                ->cascadeOnDelete();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('status', 32)->default('draft')->index();
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('graph_version', 16);
            $table->string('ad_account_id', 64);
            $table->string('page_id', 64);
            $table->string('instagram_actor_id', 64)->nullable();
            $table->string('pixel_id', 64)->nullable();
            $table->string('currency', 8)->nullable();
            $table->decimal('daily_budget_major', 14, 2)->nullable();
            $table->unsignedBigInteger('daily_budget_minor')->nullable();
            $table->json('copy_snapshot');
            $table->json('campaign_payload');
            $table->json('adset_payload');
            $table->json('creative_payload');
            $table->json('ad_payload');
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
                ['tenant_id', 'paid_growth_ad_draft_id', 'version'],
                'paid_growth_exec_draft_version_idx',
            );
            $table->index(
                ['tenant_id', 'status', 'created_at'],
                'paid_growth_exec_status_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_execution_packages');
    }
};
