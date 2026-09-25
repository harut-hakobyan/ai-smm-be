<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_reel_plans', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('calendar_item_id')
                ->constrained('social_content_calendar_items')
                ->cascadeOnDelete();
            $table->foreignId('social_content_draft_id')
                ->constrained('social_content_drafts')
                ->cascadeOnDelete();
            $table->foreignId('source_asset_id')
                ->nullable()
                ->constrained('social_source_assets')
                ->nullOnDelete();
            $table->string('status', 32)->default('planned')->index();
            $table->string('confidence', 16)->default('low')->index();
            $table->json('blueprint')->nullable();
            $table->text('rationale')->nullable();
            $table->string('model', 100)->nullable();
            $table->timestamp('planned_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['calendar_item_id', 'social_content_draft_id'],
                'social_reel_plan_calendar_draft_unique',
            );
            $table->index(
                ['tenant_id', 'status', 'planned_at'],
                'tenant_reel_plan_status_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_reel_plans');
    }
};
