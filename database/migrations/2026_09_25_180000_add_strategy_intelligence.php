<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('seasonality_intelligence_enabled')->default(true);
            $table->unsignedSmallInteger('seasonality_learning_window_days')->default(365);
            $table->unsignedTinyInteger('seasonality_horizon_months')->default(3);
            $table->boolean('trend_intelligence_enabled')->default(true);
            $table->unsignedTinyInteger('trend_lookback_days')->default(14);
            $table->unsignedTinyInteger('trend_refresh_hours')->default(12);
            $table->boolean('campaign_planner_enabled')->default(true);
            $table->unsignedTinyInteger('campaign_horizon_weeks')->default(2);
            $table->unsignedTinyInteger('campaign_replan_days')->default(7);
        });

        Schema::create('social_trend_signals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid');
            $table->string('topic_key', 120);
            $table->string('topic', 180);
            $table->string('category', 40)->default('other')->index();
            $table->text('summary')->nullable();
            $table->text('angle_hint')->nullable();
            $table->json('queries')->nullable();
            $table->json('source_domains')->nullable();
            $table->json('evidence')->nullable();
            $table->unsignedSmallInteger('evidence_count')->default(0);
            $table->unsignedSmallInteger('source_count')->default(0);
            $table->unsignedTinyInteger('freshness_score')->default(0);
            $table->unsignedTinyInteger('momentum_score')->default(0);
            $table->unsignedTinyInteger('relevance_score')->default(0);
            $table->unsignedTinyInteger('overall_score')->default(0)->index();
            $table->string('confidence', 16)->default('low')->index();
            $table->string('status', 20)->default('active')->index();
            $table->string('model', 100)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['tenant_id', 'uuid'], 'tenant_trend_uuid_unique');
            $table->unique(['tenant_id', 'topic_key'], 'tenant_trend_topic_unique');
            $table->index(['tenant_id', 'status', 'overall_score'], 'tenant_trend_status_score_index');
        });

        Schema::create('social_campaign_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->constrained('smm_director_runs')
                ->cascadeOnDelete();
            $table->uuid('uuid');
            $table->string('status', 20)->default('active')->index();
            $table->date('starts_on')->index();
            $table->date('ends_on')->index();
            $table->unsignedTinyInteger('horizon_weeks')->default(1);
            $table->string('objective', 120);
            $table->string('campaign_theme', 191);
            $table->text('narrative_arc')->nullable();
            $table->text('rationale')->nullable();
            $table->string('confidence', 16)->default('low')->index();
            $table->json('strategy_snapshot')->nullable();
            $table->string('model', 100)->nullable();
            $table->timestamp('planned_at')->nullable()->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['tenant_id', 'uuid'], 'tenant_campaign_uuid_unique');
            $table->index(['tenant_id', 'status', 'planned_at'], 'tenant_campaign_status_index');
        });

        Schema::create('social_campaign_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_campaign_plan_id')
                ->constrained('social_campaign_plans')
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('recommendation_index');
            $table->unsignedSmallInteger('sequence');
            $table->string('status', 20)->default('planned')->index();
            $table->string('content_role', 32)->index();
            $table->string('theme', 191);
            $table->text('angle_hint')->nullable();
            $table->string('preferred_kind', 20)->default('auto');
            $table->string('language', 16)->nullable();
            $table->string('funnel_stage', 32)->nullable();
            $table->string('audience_intent', 64)->nullable();
            $table->string('content_intent', 32)->nullable();
            $table->text('seasonal_connection')->nullable();
            $table->foreignId('trend_signal_id')
                ->nullable()
                ->constrained('social_trend_signals')
                ->nullOnDelete();
            $table->text('rationale')->nullable();
            $table->timestamp('used_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['social_campaign_plan_id', 'recommendation_index'],
                'campaign_recommendation_unique',
            );
            $table->unique(
                ['social_campaign_plan_id', 'sequence'],
                'campaign_sequence_unique',
            );
            $table->index(['tenant_id', 'status', 'id'], 'tenant_campaign_item_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_campaign_items');
        Schema::dropIfExists('social_campaign_plans');
        Schema::dropIfExists('social_trend_signals');

        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'seasonality_intelligence_enabled',
                'seasonality_learning_window_days',
                'seasonality_horizon_months',
                'trend_intelligence_enabled',
                'trend_lookback_days',
                'trend_refresh_hours',
                'campaign_planner_enabled',
                'campaign_horizon_weeks',
                'campaign_replan_days',
            ]);
        });
    }
};
