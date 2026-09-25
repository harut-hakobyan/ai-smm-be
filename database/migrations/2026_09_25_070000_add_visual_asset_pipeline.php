<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_visual_generation_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('calendar_plan_id')
                ->constrained('social_content_calendar_plans')
                ->cascadeOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->json('request')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'id'], 'tenant_visual_run_status_index');
        });

        Schema::create('social_visual_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visual_generation_run_id')
                ->constrained('social_visual_generation_runs')
                ->cascadeOnDelete();
            $table->foreignId('calendar_item_id')
                ->constrained('social_content_calendar_items')
                ->cascadeOnDelete();
            $table->foreignId('social_content_draft_id')
                ->constrained('social_content_drafts')
                ->cascadeOnDelete();
            $table->uuid('asset_group_uuid')->index();
            $table->foreignId('supersedes_asset_id')
                ->nullable()
                ->constrained('social_visual_assets')
                ->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 32)->default('generated')->index();
            $table->string('asset_type', 32)->default('image');
            $table->string('purpose', 32);
            $table->string('disk', 32)->default('local');
            $table->string('path', 512);
            $table->string('mime_type', 64);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('model', 100);
            $table->string('prompt_hash', 64);
            $table->json('metadata')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['asset_group_uuid', 'version'], 'visual_asset_group_version_unique');
            $table->index(
                ['tenant_id', 'calendar_item_id', 'status'],
                'tenant_calendar_visual_status_index',
            );
        });

        Schema::create('social_visual_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_visual_asset_id')
                ->constrained('social_visual_assets')
                ->cascadeOnDelete();
            $table->string('status', 32)->index();
            $table->unsignedTinyInteger('score');
            $table->unsignedTinyInteger('brief_alignment_score');
            $table->unsignedTinyInteger('factual_visual_safety_score');
            $table->unsignedTinyInteger('brand_fit_score');
            $table->unsignedTinyInteger('platform_fit_score');
            $table->unsignedTinyInteger('text_safety_score');
            $table->text('rationale');
            $table->json('issues')->nullable();
            $table->json('suggestions')->nullable();
            $table->timestamps();

            $table->unique('social_visual_asset_id', 'visual_review_asset_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'tenant_visual_review_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_visual_reviews');
        Schema::dropIfExists('social_visual_assets');
        Schema::dropIfExists('social_visual_generation_runs');
    }
};
