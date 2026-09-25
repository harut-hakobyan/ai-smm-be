<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_content_calendar_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->nullable()
                ->constrained('smm_director_runs')
                ->nullOnDelete();
            $table->foreignId('generation_run_id')
                ->nullable()
                ->constrained('social_content_generation_runs')
                ->nullOnDelete();
            $table->string('status', 32)->default('active')->index();
            $table->string('timezone', 64);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedTinyInteger('recommended_posts_per_week')->default(3);
            $table->unsignedTinyInteger('planned_items')->default(0);
            $table->string('confidence', 16)->default('low')->index();
            $table->text('rationale');
            $table->json('evidence')->nullable();
            $table->json('planning_snapshot')->nullable();
            $table->timestamp('planned_at')->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'planned_at'],
                'tenant_calendar_plan_status_planned_index',
            );
        });

        Schema::create('social_content_calendar_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('calendar_plan_id')
                ->constrained('social_content_calendar_plans')
                ->cascadeOnDelete();
            $table->foreignId('social_content_draft_id')
                ->constrained('social_content_drafts')
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->timestamp('planned_for')->index();
            $table->string('status', 32)->default('suggested')->index();
            $table->string('slot_source', 32)->default('baseline');
            $table->string('slot_confidence', 16)->default('low');
            $table->text('rationale');
            $table->json('evidence')->nullable();
            $table->timestamps();

            $table->unique(
                ['calendar_plan_id', 'social_content_draft_id'],
                'calendar_plan_draft_unique',
            );
            $table->unique(
                ['calendar_plan_id', 'planned_for'],
                'calendar_plan_time_unique',
            );
            $table->index(
                ['tenant_id', 'planned_for', 'status'],
                'tenant_calendar_item_time_status_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_content_calendar_items');
        Schema::dropIfExists('social_content_calendar_plans');
    }
};
