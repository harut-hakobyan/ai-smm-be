<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_content_generation_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->constrained('smm_director_runs')
                ->cascadeOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->json('request')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'id'], 'tenant_generation_run_status_index');
        });

        Schema::create('social_content_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->constrained('smm_director_runs')
                ->cascadeOnDelete();
            $table->foreignId('generation_run_id')
                ->constrained('social_content_generation_runs')
                ->cascadeOnDelete();
            $table->uuid('draft_group_uuid')->index();
            $table->foreignId('supersedes_draft_id')
                ->nullable()
                ->constrained('social_content_drafts')
                ->nullOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 32)->default('draft')->index();
            $table->string('language', 16);
            $table->string('content_type', 32);
            $table->string('funnel_stage', 32)->nullable();
            $table->text('target_audience')->nullable();
            $table->string('content_pillar', 191)->nullable();
            $table->text('angle')->nullable();
            $table->text('hook')->nullable();
            $table->string('headline', 191);
            $table->text('caption');
            $table->text('cta')->nullable();
            $table->json('hashtags')->nullable();
            $table->text('visual_brief')->nullable();
            $table->json('source_snapshot')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['draft_group_uuid', 'version'], 'social_draft_group_version_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'tenant_draft_status_created_index');
        });

        Schema::create('social_content_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_content_draft_id')
                ->constrained('social_content_drafts')
                ->cascadeOnDelete();
            $table->string('status', 32)->index();
            $table->unsignedTinyInteger('score');
            $table->unsignedTinyInteger('factual_safety_score');
            $table->unsignedTinyInteger('brand_fit_score');
            $table->unsignedTinyInteger('language_quality_score');
            $table->unsignedTinyInteger('repetition_safety_score');
            $table->text('rationale');
            $table->json('issues')->nullable();
            $table->json('suggestions')->nullable();
            $table->timestamps();

            $table->unique('social_content_draft_id', 'social_content_review_draft_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'tenant_review_status_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_content_reviews');
        Schema::dropIfExists('social_content_drafts');
        Schema::dropIfExists('social_content_generation_runs');
    }
};
