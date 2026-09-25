<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_experiments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32)->default('draft')->index();
            $table->string('dimension', 64)->index();
            $table->string('objective', 191);
            $table->text('hypothesis');
            $table->text('rationale')->nullable();
            $table->string('planner_confidence', 16)->default('low')->index();
            $table->unsignedSmallInteger('min_posts_per_variant')->default(4);
            $table->unsignedInteger('min_reach_per_variant')->default(1000);
            $table->unsignedSmallInteger('max_days')->default(30);
            $table->timestamp('started_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable()->index();
            $table->json('result_summary')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'status', 'dimension'],
                'tenant_experiment_status_dimension_index',
            );
        });

        Schema::create('social_experiment_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_experiment_id')
                ->constrained('social_experiments')
                ->cascadeOnDelete();
            $table->string('key', 32);
            $table->string('label', 191);
            $table->text('instruction');
            $table->timestamps();

            $table->unique(
                ['social_experiment_id', 'key'],
                'social_experiment_variant_key_unique',
            );
        });

        Schema::create('social_experiment_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('social_experiment_id');
            $table->foreignId('social_experiment_variant_id');
            $table->foreignId('social_content_draft_id')->unique();
            $table->foreignId('social_publication_id')->nullable();

            $table->foreign('tenant_id', 'exp_assign_tenant_fk')
                ->references('id')
                ->on('tenants')
                ->cascadeOnDelete();
            $table->foreign('social_experiment_id', 'exp_assign_experiment_fk')
                ->references('id')
                ->on('social_experiments')
                ->cascadeOnDelete();
            $table->foreign('social_experiment_variant_id', 'exp_assign_variant_fk')
                ->references('id')
                ->on('social_experiment_variants')
                ->cascadeOnDelete();
            $table->foreign('social_content_draft_id', 'exp_assign_draft_fk')
                ->references('id')
                ->on('social_content_drafts')
                ->cascadeOnDelete();
            $table->foreign('social_publication_id', 'exp_assign_publication_fk')
                ->references('id')
                ->on('social_publications')
                ->nullOnDelete();
            $table->timestamp('assigned_at')->index();
            $table->json('result_snapshot')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'social_experiment_id', 'social_experiment_variant_id'],
                'tenant_experiment_assignment_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_experiment_assignments');
        Schema::dropIfExists('social_experiment_variants');
        Schema::dropIfExists('social_experiments');
    }
};
