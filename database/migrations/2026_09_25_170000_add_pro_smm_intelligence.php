<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('content_fatigue_enabled')->default(true);
            $table->unsignedSmallInteger('fatigue_window_days')->default(30);
            $table->unsignedTinyInteger('fatigue_medium_threshold')->default(55);
            $table->unsignedTinyInteger('fatigue_high_threshold')->default(75);
            $table->boolean('audience_intelligence_enabled')->default(true);
            $table->unsignedSmallInteger('audience_learning_window_days')->default(120);
            $table->boolean('agent_health_enabled')->default(true);
        });

        Schema::create('social_content_fingerprints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_content_draft_id')
                ->unique()
                ->constrained('social_content_drafts')
                ->cascadeOnDelete();
            $table->string('language', 16)->nullable();
            $table->string('content_type', 32)->nullable();
            $table->string('theme', 191)->nullable();
            $table->string('angle_family', 191)->nullable();
            $table->string('hook_family', 64)->nullable();
            $table->string('benefit_family', 191)->nullable();
            $table->string('cta_family', 64)->nullable();
            $table->text('semantic_summary')->nullable();
            $table->json('tags')->nullable();
            $table->string('fingerprint_hash', 64)->index();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at'], 'tenant_fingerprint_created_index');
            $table->index(['tenant_id', 'theme'], 'tenant_fingerprint_theme_index');
        });

        Schema::create('social_audience_signals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_media_item_id')
                ->unique()
                ->constrained('social_media_items')
                ->cascadeOnDelete();
            $table->string('locale', 16)->default('other');
            $table->string('content_type', 32)->default('photo');
            $table->string('primary_intent', 64)->index();
            $table->string('funnel_stage', 32)->index();
            $table->string('content_pillar', 191)->nullable()->index();
            $table->string('hook_family', 64)->nullable();
            $table->string('topic', 191)->nullable();
            $table->string('motivation', 64)->nullable();
            $table->json('audience_tags')->nullable();
            $table->text('rationale')->nullable();
            $table->string('classification_source', 32)->default('ai');
            $table->timestamp('analyzed_at')->index();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'primary_intent', 'analyzed_at'],
                'tenant_audience_intent_index',
            );
        });

        Schema::create('social_agent_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->nullable()
                ->constrained('smm_director_runs')
                ->nullOnDelete();
            $table->string('decision_type', 64)->index();
            $table->string('outcome', 64)->index();
            $table->string('confidence', 16)->default('low')->index();
            $table->text('rationale')->nullable();
            $table->json('evidence')->nullable();
            $table->json('context')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'decision_type', 'created_at'],
                'tenant_agent_decision_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_agent_decisions');
        Schema::dropIfExists('social_audience_signals');
        Schema::dropIfExists('social_content_fingerprints');

        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'content_fatigue_enabled',
                'fatigue_window_days',
                'fatigue_medium_threshold',
                'fatigue_high_threshold',
                'audience_intelligence_enabled',
                'audience_learning_window_days',
                'agent_health_enabled',
            ]);
        });
    }
};
