<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_learning_patterns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 32)->default('instagram');
            $table->string('dimension', 64);
            $table->string('value', 191);
            $table->string('scope_locale', 16)->default('*');
            $table->unsignedInteger('sample_size')->default(0);
            $table->unsignedBigInteger('total_reach')->default(0);
            $table->unsignedBigInteger('total_interactions')->default(0);
            $table->unsignedBigInteger('total_saved')->default(0);
            $table->unsignedBigInteger('total_shares')->default(0);
            $table->unsignedBigInteger('average_reach')->default(0);
            $table->decimal('average_engagement_rate', 10, 4)->nullable();
            $table->decimal('average_save_rate', 10, 4)->nullable();
            $table->decimal('average_share_rate', 10, 4)->nullable();
            $table->decimal('signal_score', 14, 4)->default(0);
            $table->string('confidence', 16)->default('low')->index();
            $table->json('evidence')->nullable();
            $table->timestamp('first_observed_at')->nullable();
            $table->timestamp('last_observed_at')->nullable();
            $table->timestamp('refreshed_at')->nullable()->index();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'platform', 'dimension', 'value', 'scope_locale'],
                'tenant_learning_pattern_unique',
            );
            $table->index(['tenant_id', 'platform', 'confidence'], 'tenant_learning_confidence_index');
        });

        Schema::create('smm_director_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32)->default('openai');
            $table->string('provider_session_id', 191)->nullable()->index();
            $table->string('provider_agent_id', 191)->nullable();
            $table->string('status', 32)->default('active')->index();
            $table->text('last_error')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'id'], 'tenant_director_session_status_index');
        });

        Schema::create('smm_director_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_session_id')
                ->nullable()
                ->constrained('smm_director_sessions')
                ->nullOnDelete();
            $table->string('status', 32)->default('queued')->index();
            $table->json('request')->nullable();
            $table->json('context_snapshot')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable()->index();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'id'], 'tenant_director_run_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smm_director_runs');
        Schema::dropIfExists('smm_director_sessions');
        Schema::dropIfExists('social_learning_patterns');
    }
};
