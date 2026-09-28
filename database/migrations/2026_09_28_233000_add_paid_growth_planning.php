<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('paid_growth_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_revenue_intelligence_run_id')
                ->nullable()
                ->constrained('social_revenue_intelligence_runs')
                ->nullOnDelete();
            $table->foreignId('market_intelligence_run_id')
                ->nullable()
                ->constrained('market_intelligence_runs')
                ->nullOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('status', 32)->default('queued');
            $table->string('trigger', 32)->default('manual');
            $table->json('request')->nullable();
            $table->json('context_snapshot')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('paid_growth_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_growth_run_id')
                ->constrained('paid_growth_runs')
                ->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('status', 32)->default('draft');
            $table->string('execution_mode', 32)->default('planning_only');
            $table->string('objective', 64)->default('orders');
            $table->string('currency', 8)->nullable();
            $table->decimal('suggested_daily_test_budget', 14, 2)->nullable();
            $table->decimal('max_daily_budget_guardrail', 14, 2)->nullable();
            $table->decimal('confidence', 5, 2)->nullable();
            $table->text('summary')->nullable();
            $table->json('rules')->nullable();
            $table->timestamp('planned_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'planned_at']);
        });

        Schema::create('paid_growth_plan_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_growth_plan_id')
                ->constrained('paid_growth_plans')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('market_opportunity_uuid', 36)->nullable();
            $table->string('revenue_opportunity_id', 191)->nullable();
            $table->string('product_key', 191)->nullable();
            $table->string('product_name', 300);
            $table->string('commercial_goal', 48);
            $table->string('primary_kpi', 64);
            $table->string('audience_type', 64);
            $table->text('audience_hypothesis');
            $table->json('audience_constraints')->nullable();
            $table->json('creative_asset_ids')->nullable();
            $table->text('creative_direction');
            $table->string('destination', 48);
            $table->string('optimization_goal', 64);
            $table->decimal('suggested_daily_budget', 14, 2)->nullable();
            $table->decimal('budget_share_percent', 5, 2)->nullable();
            $table->decimal('priority_score', 6, 2);
            $table->decimal('confidence', 5, 2);
            $table->string('readiness', 40)->default('planning_only');
            $table->json('evidence')->nullable();
            $table->json('assumptions')->nullable();
            $table->json('safety_constraints')->nullable();
            $table->timestamps();

            $table->unique(
                ['paid_growth_plan_id', 'sequence'],
                'paid_growth_plan_sequence_unique'
            );
            $table->index(['tenant_id', 'priority_score']);
            $table->index(['tenant_id', 'product_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paid_growth_plan_items');
        Schema::dropIfExists('paid_growth_plans');
        Schema::dropIfExists('paid_growth_runs');
    }
};
