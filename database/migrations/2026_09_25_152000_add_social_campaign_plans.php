<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_campaign_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->constrained('smm_director_runs')
                ->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('status', 32)->default('draft')->index();
            $table->string('name', 191);
            $table->text('objective');
            $table->string('confidence', 16)->default('low')->index();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->json('strategy_snapshot')->nullable();
            $table->timestamp('planned_at')->nullable()->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'starts_on'],
                'tenant_campaign_status_start_index',
            );
        });

        Schema::create('social_campaign_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_campaign_plan_id')
                ->constrained('social_campaign_plans')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('content_role', 64)->index();
            $table->string('funnel_stage', 32)->index();
            $table->string('preferred_format', 32)->index();
            $table->string('language', 16)->nullable()->index();
            $table->string('content_pillar', 191)->nullable();
            $table->text('angle');
            $table->text('hook_direction')->nullable();
            $table->text('rationale')->nullable();
            $table->json('evidence')->nullable();
            $table->timestamp('used_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['social_campaign_plan_id', 'sequence'],
                'social_campaign_sequence_unique',
            );
            $table->index(
                ['tenant_id', 'social_campaign_plan_id', 'used_at'],
                'tenant_campaign_item_use_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_campaign_items');
        Schema::dropIfExists('social_campaign_plans');
    }
};
