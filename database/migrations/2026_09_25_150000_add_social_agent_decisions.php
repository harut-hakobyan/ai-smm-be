<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_agent_decisions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('smm_director_run_id')
                ->nullable()
                ->constrained('smm_director_runs')
                ->nullOnDelete();
            $table->foreignId('social_content_draft_id')
                ->nullable()
                ->constrained('social_content_drafts')
                ->nullOnDelete();
            $table->foreignId('social_publication_id')
                ->nullable()
                ->constrained('social_publications')
                ->nullOnDelete();
            $table->string('agent', 64)->index();
            $table->string('decision_type', 64)->index();
            $table->string('outcome', 64)->index();
            $table->string('confidence', 16)->default('low')->index();
            $table->text('rationale')->nullable();
            $table->json('evidence')->nullable();
            $table->json('context')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'agent', 'decision_type', 'created_at'],
                'tenant_agent_decision_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_agent_decisions');
    }
};
